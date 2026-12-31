<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Idempotency;
use App\Core\InputValidation;
use App\Core\Request;
use App\Core\Response;
use PDO;

/**
 * Stage F: opening cash/bank balance per branch, recorded once at fresh
 * start from the physical register. One row per branch + account type.
 * Informational only: it is shown in the daily branch report as an
 * opening figure and is never part of net cash movement.
 *
 * M-19 lock: ADMIN may set/correct a branch's opening balances (audit
 * logged) only while that branch has NO transactions yet. Once any
 * branch-attributed transaction exists, the upsert (insert or update,
 * CASH or BANK) is locked with 409: rewriting the fresh-start figure
 * after the fact would silently move the daily report and the Zakat
 * bank/cash figures, so a correction must be recorded as a normal
 * adjustment entry instead. "Transactions exist" is defined precisely
 * in firstBranchTransaction() below.
 */
class OpeningBalancesController
{
    /** GET /api/opening-balances */
    public function index(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';
        $pdo = Database::getConnection();
        $sql = "SELECT ob.*, b.name AS branch_name, b.code AS branch_code
                FROM opening_balances ob
                JOIN branches b ON b.id = ob.branch_id";
        $args = [];
        if (!$isAdmin) {
            $sql .= " WHERE ob.branch_id = ?";
            $args[] = (int)$session['branchId'];
        }
        $sql .= " ORDER BY ob.branch_id ASC, ob.account_type ASC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($args);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        // M-19: tell the UI whether each branch's opening balances are
        // already locked, so it can explain before the ADMIN tries.
        $lockedByBranch = [];
        foreach ($rows as &$r) {
            $r['id'] = (int)$r['id'];
            $r['branch_id'] = (int)$r['branch_id'];
            $r['amount'] = (float)$r['amount'];
            if (!array_key_exists($r['branch_id'], $lockedByBranch)) {
                $lockedByBranch[$r['branch_id']] =
                    self::firstBranchTransaction($pdo, $r['branch_id']) !== null;
            }
            $r['locked'] = $lockedByBranch[$r['branch_id']];
            $r['has_transactions'] = $lockedByBranch[$r['branch_id']];
        }
        unset($r);
        Response::success($rows);
    }

    /** POST /api/opening-balances (ADMIN only, upsert per branch+type) */
    public function store(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        // L-09/L-18 strict parsing: branch_id=abc, an array
        // account_type/notes, amount '100abc' or INF (JSON
        // 1e999) used to fall back, become "Array", record
        // Rs. 100, or 500 on the DECIMAL column. All 422 now.
        [$branchOk, $branchId] = InputValidation::branchId($request->body('branch_id'));
        $accountTypeRaw = InputValidation::text($request, 'account_type', 10, 'CASH');
        $accountType = $accountTypeRaw === null ? '' : strtoupper($accountTypeRaw);
        $amountCents = InputValidation::moneyCents($request->body('amount'));
        $amount = $amountCents === null ? null : $amountCents / 100;
        $balanceDate = InputValidation::text($request, 'balance_date', 10);
        if ($balanceDate === '') {
            $balanceDate = date('Y-m-d');
        }
        $notes = InputValidation::text($request, 'notes', 500);

        if (!$branchOk || $branchId === null
            || !in_array($accountType, ['CASH', 'BANK'], true)
            || $amount === null || $balanceDate === null || $notes === null) {
            Response::error('Valid branch, account type (CASH/BANK), amount >= 0 (e.g. 50000 or 50000.50) and notes of at most 500 characters are required.', 422);
            return;
        }
        $notes = $notes ?: null;

        // L-10: honor the frontend Idempotency-Key (generic
        // idempotency_records, scope opening_balance). Optional
        // so older clients still work; when sent, a retry
        // replays the original save instead of upserting and
        // audit-logging a second time. Replay is checked before
        // the M-19 lock below, so a retry after the branch has
        // started trading still returns its original result.
        $idempotencyKey = Idempotency::parseKey($request);
        $idempotencyHash = $idempotencyKey !== null
            ? Idempotency::requestHash(
                ['scope' => 'opening_balance', 'user_id' => (int)$session['userId']],
                $request->body()
            )
            : null;
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $balanceDate);
        if ($parsed === false || $parsed->format('Y-m-d') !== $balanceDate) {
            Response::error('balance_date must be a valid YYYY-MM-DD date.', 422);
            return;
        }
        // F-22: an opening balance is a past fresh-start figure; a
        // future date is a typo that would misplace it in reports.
        if ($balanceDate > date('Y-m-d')) {
            Response::error('balance_date cannot be in the future.', 422);
            return;
        }

        $pdo = Database::getConnection();

        if ($idempotencyKey !== null) {
            $record = Idempotency::findRecord($pdo, 'opening_balance', $idempotencyKey, $idempotencyHash);
            if ($record !== null) {
                Idempotency::replayRecord($record, 'Opening balance already saved. Returning the original entry.');
            }
        }

        $pdo->beginTransaction();
        try {
            // Lock the branch row so two opening-balance saves for the
            // same branch serialize and the M-19 check below reads a
            // stable branch. (Transaction-creating endpoints do not
            // take this lock, so a first transaction committing in the
            // same instant as this save can still slip past the check;
            // that narrow setup-time race is accepted rather than
            // adding a branch lock to every money endpoint.)
            $branchStmt = $pdo->prepare(
                "SELECT id FROM branches WHERE id = ? AND status = 'ACTIVE' FOR UPDATE"
            );
            $branchStmt->execute([$branchId]);
            if (!$branchStmt->fetchColumn()) {
                $pdo->rollBack();
                Response::error('Branch must exist and be ACTIVE.', 422);
                return;
            }

            // Concurrent retry: the original may have committed
            // while we waited for the branch lock. Replay it
            // instead of hitting the M-19 lock it created.
            if ($idempotencyKey !== null) {
                $record = Idempotency::findRecord($pdo, 'opening_balance', $idempotencyKey, $idempotencyHash);
                if ($record !== null) {
                    $pdo->rollBack();
                    Idempotency::replayRecord($record, 'Opening balance already saved. Returning the original entry.');
                }
            }
            $idempotencyRecordId = $idempotencyKey !== null
                ? Idempotency::claim($pdo, 'opening_balance', $idempotencyKey, $idempotencyHash, (int)$session['userId'])
                : null;

            // M-19: locked once the branch has transacted. This covers
            // a late first insert as well as correcting an existing
            // row, for CASH and BANK alike: either would rewrite the
            // fresh-start figure underneath reports that already ran.
            $existing = self::firstBranchTransaction($pdo, $branchId);
            if ($existing !== null) {
                $pdo->rollBack();
                Response::error(
                    "Opening balances for this branch are locked because transactions already exist for this branch ({$existing}). "
                    . "The opening {$accountType} balance cannot be set or changed now. "
                    . 'Record any correction as a normal ADMIN adjustment entry (for example an expense, a payment, or a drawer entry, as applicable) so the history stays correct.',
                    409
                );
                return;
            }
            $pdo->prepare(
                "INSERT INTO opening_balances
                    (branch_id, account_type, amount, balance_date, notes, created_by)
                 VALUES (?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    amount = VALUES(amount), balance_date = VALUES(balance_date),
                    notes = VALUES(notes), created_by = VALUES(created_by)"
            )->execute([$branchId, $accountType, $amount, $balanceDate, $notes, (int)$session['userId']]);
            $idStmt = $pdo->prepare(
                "SELECT id FROM opening_balances WHERE branch_id = ? AND account_type = ?"
            );
            $idStmt->execute([$branchId, $accountType]);
            $id = (int)$idStmt->fetchColumn();
            // Audit inside the same transaction; failure rolls back.
            $pdo->prepare(
                "INSERT INTO audit_logs (user_id, action, module, record_id, details, ip_address)
                 VALUES (?, 'SET_OPENING_BALANCE', 'OpeningBalances', ?, ?, ?)"
            )->execute([
                (int)$session['userId'], $id,
                "Opening {$accountType} balance branch {$branchId}: {$amount} on {$balanceDate}"
                    . ($notes ? " ({$notes})" : ''),
                $request->getClientIp(),
            ]);
            $payload = [
                'id' => $id, 'branch_id' => $branchId, 'account_type' => $accountType,
                'amount' => $amount, 'balance_date' => $balanceDate, 'notes' => $notes,
            ];
            if ($idempotencyRecordId !== null) {
                Idempotency::complete($pdo, $idempotencyRecordId, 'opening_balance', $id, $payload);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($idempotencyKey !== null && Idempotency::isUniqueViolation($e)) {
                $record = Idempotency::findRecord($pdo, 'opening_balance', $idempotencyKey, $idempotencyHash);
                if ($record !== null) {
                    Idempotency::replayRecord($record, 'Opening balance already saved. Returning the original entry.');
                }
            }
            error_log('Opening balance failed: ' . $e->getMessage());
            Response::error('Unable to save opening balance. Please try again.', 500);
            return;
        }

        $payload['idempotent_replay'] = false;
        Response::success($payload, 'Opening balance saved.', 201);
    }

    /**
     * M-19 definition of "transactions exist" for a branch: any row
     * attributed to the branch in a money/stock-movement table, in ANY
     * status (a voided/reversed row is still history the daily and
     * Zakat figures already signed). Returns a short English label of
     * the first kind found, or null on a fresh branch.
     *
     * Deliberately NOT counted, because they are fresh-start setup
     * data an ADMIN legitimately enters before/with the opening
     * balances: opening_balances themselves, customer opening
     * receivables / supplier opening payables (separate entities with
     * their own unsettled-only void guard), catalog/stock setup
     * (products, branch_stocks, inventory_batches,
     * inventory_transactions opening adjustments), and quotations
     * (no money or stock has moved). Rows with branch_id NULL are
     * legacy unattributed history: they lock no specific branch, so a
     * newly added branch can still be set up while other branches
     * trade. Checkout customer_payments carry branch_id NULL, but
     * their sale row carries the branch and is counted here.
     *
     * Tables from later migrations are probed in try/catch so a
     * pre-migration database simply skips that kind.
     */
    private static function firstBranchTransaction(PDO $pdo, int $branchId): ?string
    {
        // [table, label] with a plain branch_id column. Table names
        // are fixed internal identifiers, never input.
        $probes = [
            ['sales', 'a sale'],
            ['purchases', 'a purchase'],
            ['customer_payments', 'a customer payment'],
            ['supplier_payments', 'a supplier payment'],
            ['expenses', 'an expense'],
            ['cash_drawer_shifts', 'a cash drawer shift'],
            ['drawer_expenses', 'a drawer expense'],
            ['sales_returns', 'a sales return'],
            ['purchase_returns', 'a purchase return'],
            ['paint_card_returns', 'a paint card return'],
            ['paint_card_claim_settlements', 'a paint card claim settlement'],
            ['hawala_payments', 'a hawala payment'],
            ['hawala_client_funds', 'hawala client funds'],
            ['hawala_orders', 'a hawala order'],
            ['loading_fee_payments', 'a loading fee payment'],
            ['general_loans', 'a general udhaar loan'],
            ['general_loan_repayments', 'a general udhaar repayment'],
        ];
        foreach ($probes as [$table, $label]) {
            try {
                $stmt = $pdo->prepare(
                    "SELECT 1 FROM {$table} WHERE branch_id = ? LIMIT 1"
                );
                $stmt->execute([$branchId]);
                if ($stmt->fetchColumn()) {
                    return $label;
                }
            } catch (\Throwable $e) {
                // Pre-migration database: this kind cannot exist yet.
            }
        }
        try {
            $stmt = $pdo->prepare(
                "SELECT 1 FROM stock_transfers
                 WHERE from_branch_id = ? OR to_branch_id = ? LIMIT 1"
            );
            $stmt->execute([$branchId, $branchId]);
            if ($stmt->fetchColumn()) {
                return 'a stock transfer';
            }
        } catch (\Throwable $e) {
            // Pre-transfer database: nothing to count.
        }
        return null;
    }
}
