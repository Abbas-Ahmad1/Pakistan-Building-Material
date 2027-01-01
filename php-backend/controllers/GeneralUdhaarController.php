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
 * General Udhaar (migration 038): general cash loans to relatives /
 * acquaintances. Not goods khata, not a sale, not an expense, not
 * profit — a receivable. Cash leaves the ADMIN's OPEN drawer shift
 * when the loan is given and returns to an OPEN shift on repayment
 * (DrawerCashHelper terms). ADMIN only on every endpoint: the
 * owner's money goes out on personal trust.
 *
 * A loan auto-clears when ACTIVE repayments cover the amount;
 * voiding a repayment reopens it. Voiding a loan is refused while
 * ACTIVE repayments exist (void those first) and once its shift is
 * closed, mirroring Paint Cards / Hawala / Loading.
 */
class GeneralUdhaarController
{
    private static function tablesExist(PDO $pdo): bool
    {
        return (bool)$pdo->query("SHOW TABLES LIKE 'general_loans'")->fetchColumn();
    }

    /** Own OPEN shift in the branch, locked; null when none. */
    private static function lockOpenShift(PDO $pdo, int $userId, int $branchId): ?int
    {
        $stmt = $pdo->prepare(
            "SELECT id FROM cash_drawer_shifts
             WHERE status = 'OPEN' AND cashier_id = ? AND branch_id = ?
             ORDER BY id DESC LIMIT 1 FOR UPDATE"
        );
        $stmt->execute([$userId, $branchId]);
        $id = $stmt->fetchColumn();
        return $id ? (int)$id : null;
    }

    /** Migration 052 void_shift_id probe. */
    private static function voidShiftColumnExists(PDO $pdo, string $table): bool
    {
        try {
            return (bool)$pdo->query(
                "SHOW COLUMNS FROM {$table} LIKE 'void_shift_id'"
            )->fetchColumn();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * R-24: resolve the shift that takes a void's correcting
     * cash. Original shift still OPEN (or no shift): that shift
     * (same-shift net). Closed: the ADMIN's current OPEN shift
     * in the branch. Returns [ok, voidShiftId, errorMessage].
     */
    private static function resolveVoidShift(
        PDO $pdo, array $session, array $row, string $table, string $what
    ): array {
        $shiftId = !empty($row['shift_id']) ? (int)$row['shift_id'] : null;
        if ($shiftId === null) {
            return [true, null, null];
        }
        if (self::shiftStillOpen($pdo, $shiftId)) {
            return [true, $shiftId, null];
        }
        if (!self::voidShiftColumnExists($pdo, $table)) {
            return [false, null,
                "This {$what} was recorded in a closed drawer shift; its Z-report cannot be rewritten. Run migration 052, then void again: the void will record a correcting entry in your current open shift."];
        }
        $voidShiftId = self::lockOpenShift(
            $pdo, (int)$session['userId'], (int)$row['branch_id']);
        if ($voidShiftId === null) {
            return [false, null,
                "This {$what} was recorded in a closed drawer shift. Open your drawer shift in that branch first: voiding will record the correcting entry there and leave the closed Z-report unchanged."];
        }
        return [true, $voidShiftId, null];
    }

    private static function shiftStillOpen(PDO $pdo, ?int $shiftId): bool
    {
        if (!$shiftId) {
            return true;
        }
        $stmt = $pdo->prepare("SELECT status FROM cash_drawer_shifts WHERE id = ? FOR UPDATE");
        $stmt->execute([$shiftId]);
        return $stmt->fetchColumn() === 'OPEN';
    }

    private static function findLoanByKey(PDO $pdo, string $key): ?array
    {
        $stmt = $pdo->prepare(
            "SELECT * FROM general_loans
             WHERE idempotency_key = ? COLLATE utf8mb4_unicode_ci LIMIT 1"
        );
        $stmt->execute([$key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private static function findRepaymentByKey(PDO $pdo, string $key): ?array
    {
        $stmt = $pdo->prepare(
            "SELECT * FROM general_loan_repayments
             WHERE idempotency_key = ? COLLATE utf8mb4_unicode_ci LIMIT 1"
        );
        $stmt->execute([$key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** ACTIVE repaid total for one loan. */
    private static function repaidFor(PDO $pdo, int $loanId): float
    {
        $stmt = $pdo->prepare(
            "SELECT COALESCE(SUM(amount), 0) FROM general_loan_repayments
             WHERE loan_id = ? AND status = 'ACTIVE'"
        );
        $stmt->execute([$loanId]);
        return round((float)$stmt->fetchColumn(), 2);
    }

    private static function loanPayload(PDO $pdo, array $row, bool $replay = false): array
    {
        $repaid = $row['status'] === 'VOID' ? 0.0 : self::repaidFor($pdo, (int)$row['id']);
        return [
            'id' => (int)$row['id'],
            'branch_id' => (int)$row['branch_id'],
            'borrower_name' => $row['borrower_name'],
            'mobile' => $row['mobile'],
            'amount' => (float)$row['amount'],
            'repaid_amount' => $repaid,
            // M-04: a VOID loan owes nothing; balance is 0, never
            // the full amount.
            'balance' => $row['status'] === 'VOID'
                ? 0.0
                : round((float)$row['amount'] - $repaid, 2),
            'loan_date' => $row['loan_date'],
            'note' => $row['note'],
            'status' => $row['status'],
            'shift_id' => $row['shift_id'] !== null ? (int)$row['shift_id'] : null,
            'created_by' => (int)$row['created_by'],
            'idempotent_replay' => $replay,
        ];
    }

    /**
     * GET /api/general-udhaar (ADMIN only)
     * Summary + loans with repaid/balance + recent repayments.
     * ADMIN sees all branches unless branch_id given.
     */
    public function index(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $pdo = Database::getConnection();

        if (!self::tablesExist($pdo)) {
            Response::error('General Udhaar is not set up on this server yet. Please run migration 038 first.', 409);
            return;
        }

        // L-18: branch_id=abc used to become branch 0 and show
        // empty lists with no error; it is a visible 422 now.
        [$branchOk, $branchScope] = InputValidation::branchId($request->query('branch_id'), true);
        if (!$branchOk) {
            Response::error('branch_id must be a valid branch number or all.', 422);
            return;
        }
        $bindings = $branchScope !== null ? [$branchScope] : [];
        $today = date('Y-m-d');

        // M-04: given_today is event-dated like the dashboard cut
        // (void dated on voided_at); total stays current-state.
        $givenStmt = $pdo->prepare(
            "SELECT
                COALESCE(SUM(CASE WHEN loan_date = ?
                    AND (status <> 'VOID' OR voided_at IS NULL OR DATE(voided_at) > ?)
                    THEN amount ELSE 0 END), 0)
                - COALESCE(SUM(CASE WHEN status = 'VOID' AND voided_at IS NOT NULL
                    AND DATE(voided_at) = ? AND loan_date < ?
                    THEN amount ELSE 0 END), 0) AS today,
                COALESCE(SUM(CASE WHEN status <> 'VOID' THEN amount ELSE 0 END), 0) AS total
             FROM general_loans
             WHERE 1 = 1" . ($branchScope !== null ? ' AND branch_id = ?' : '')
        );
        $givenStmt->execute(array_merge([$today, $today, $today, $today], $bindings));
        $given = $givenStmt->fetch(PDO::FETCH_ASSOC);

        $repaidStmt = $pdo->prepare(
            "SELECT
                COALESCE(SUM(CASE WHEN r.repay_date = ?
                    AND (r.status = 'ACTIVE' OR r.voided_at IS NULL OR DATE(r.voided_at) > ?)
                    THEN r.amount ELSE 0 END), 0)
                - COALESCE(SUM(CASE WHEN r.status = 'VOID' AND r.voided_at IS NOT NULL
                    AND DATE(r.voided_at) = ? AND r.repay_date < ?
                    THEN r.amount ELSE 0 END), 0) AS today,
                COALESCE(SUM(CASE WHEN r.status = 'ACTIVE' AND l.status <> 'VOID'
                    THEN r.amount ELSE 0 END), 0) AS total
             FROM general_loan_repayments r
             INNER JOIN general_loans l ON l.id = r.loan_id
             WHERE 1 = 1"
            . ($branchScope !== null ? ' AND r.branch_id = ?' : '')
        );
        $repaidStmt->execute(array_merge([$today, $today, $today, $today], $bindings));
        $repaid = $repaidStmt->fetch(PDO::FETCH_ASSOC);

        // M-09: explicit pagination for both lists (defaults keep
        // the old first page); totals below say when more exist,
        // so neither list is ever silently truncated.
        $loansLimit = InputValidation::pagination($request->query('loans_limit'), 200, 1, 500);
        $loansOffset = InputValidation::pagination($request->query('loans_offset'), 0, 0, PHP_INT_MAX);
        $repaymentsLimit = InputValidation::pagination($request->query('repayments_limit'), 100, 1, 500);
        $repaymentsOffset = InputValidation::pagination($request->query('repayments_offset'), 0, 0, PHP_INT_MAX);
        if ($loansLimit === null || $loansOffset === null
            || $repaymentsLimit === null || $repaymentsOffset === null) {
            Response::error('Pagination limits and offsets must be whole numbers (limits at least 1, offsets at least 0).', 422);
            return;
        }

        $loansCountStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM general_loans l WHERE 1 = 1"
            . ($branchScope !== null ? ' AND l.branch_id = ?' : '')
        );
        $loansCountStmt->execute($bindings);
        $loansTotal = (int)$loansCountStmt->fetchColumn();

        $loanStmt = $pdo->prepare(
            "SELECT l.*, b.name AS branch_name, u.name AS created_by_name,
                    COALESCE((SELECT SUM(r.amount) FROM general_loan_repayments r
                              WHERE r.loan_id = l.id AND r.status = 'ACTIVE'), 0) AS repaid_amount
             FROM general_loans l
             LEFT JOIN branches b ON b.id = l.branch_id
             LEFT JOIN users u ON u.id = l.created_by
             WHERE 1 = 1" . ($branchScope !== null ? ' AND l.branch_id = ?' : '') . "
             ORDER BY (l.status = 'ACTIVE') DESC, l.loan_date DESC, l.id DESC LIMIT ? OFFSET ?"
        );
        $pos = 1;
        foreach ($bindings as $binding) {
            $loanStmt->bindValue($pos++, $binding, PDO::PARAM_INT);
        }
        $loanStmt->bindValue($pos++, $loansLimit, PDO::PARAM_INT);
        $loanStmt->bindValue($pos, $loansOffset, PDO::PARAM_INT);
        $loanStmt->execute();
        $loans = $loanStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($loans as &$l) {
            $l['id'] = (int)$l['id'];
            $l['branch_id'] = (int)$l['branch_id'];
            $l['amount'] = (float)$l['amount'];
            $l['repaid_amount'] = (float)$l['repaid_amount'];
            $l['balance'] = $l['status'] === 'VOID'
                ? 0.0
                : round($l['amount'] - $l['repaid_amount'], 2);
            unset($l['idempotency_key'], $l['idempotency_request_hash']);
        }
        unset($l);

        $repaymentsCountStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM general_loan_repayments r WHERE 1 = 1"
            . ($branchScope !== null ? ' AND r.branch_id = ?' : '')
        );
        $repaymentsCountStmt->execute($bindings);
        $repaymentsTotal = (int)$repaymentsCountStmt->fetchColumn();

        $repayStmt = $pdo->prepare(
            "SELECT r.*, l.borrower_name, u.name AS received_by_name
             FROM general_loan_repayments r
             LEFT JOIN general_loans l ON l.id = r.loan_id
             LEFT JOIN users u ON u.id = r.received_by
             WHERE 1 = 1" . ($branchScope !== null ? ' AND r.branch_id = ?' : '') . "
             ORDER BY r.repay_date DESC, r.id DESC LIMIT ? OFFSET ?"
        );
        $pos = 1;
        foreach ($bindings as $binding) {
            $repayStmt->bindValue($pos++, $binding, PDO::PARAM_INT);
        }
        $repayStmt->bindValue($pos++, $repaymentsLimit, PDO::PARAM_INT);
        $repayStmt->bindValue($pos, $repaymentsOffset, PDO::PARAM_INT);
        $repayStmt->execute();
        $repayments = $repayStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($repayments as &$r) {
            $r['id'] = (int)$r['id'];
            $r['loan_id'] = (int)$r['loan_id'];
            $r['branch_id'] = (int)$r['branch_id'];
            $r['amount'] = (float)$r['amount'];
            unset($r['idempotency_key'], $r['idempotency_request_hash']);
        }
        unset($r);

        Response::success([
            'summary' => [
                'total_given' => round((float)$given['total'], 2),
                'total_repaid' => round((float)$repaid['total'], 2),
                'balance_receivable' => round((float)$given['total'] - (float)$repaid['total'], 2),
                'given_today' => round((float)$given['today'], 2),
                'repaid_today' => round((float)$repaid['today'], 2),
            ],
            'loans' => $loans,
            'loans_total' => $loansTotal,
            'loans_limit' => $loansLimit,
            'loans_offset' => $loansOffset,
            'repayments' => $repayments,
            'repayments_total' => $repaymentsTotal,
            'repayments_limit' => $repaymentsLimit,
            'repayments_offset' => $repaymentsOffset,
        ]);
    }

    /**
     * POST /api/general-udhaar/loans (ADMIN only) — give cash udhaar
     * from the ADMIN's OPEN shift today.
     */
    public function storeLoan(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $idempotencyKey = Idempotency::requireKey($request, 'give general udhaar');
        $idempotencyHash = Idempotency::requestHash(
            ['scope' => 'general_loan', 'user_id' => (int)$session['userId']],
            $request->body()
        );
        $pdo = Database::getConnection();
        if (!self::tablesExist($pdo)) {
            Response::error('General Udhaar is not set up on this server yet. Please run migration 038 first.', 409);
            return;
        }

        $existing = self::findLoanByKey($pdo, $idempotencyKey);
        if ($existing) {
            Idempotency::assertHashMatches($existing['idempotency_request_hash'] ?? null, $idempotencyHash);
            Response::success(self::loanPayload($pdo, $existing, true), 'Udhaar already recorded. Returning the original entry.', 200);
            return;
        }

        // L-09: strict text/money/date/branch. '100abc' used to
        // lend Rs. 100, an array name became "Array", INF and
        // over-length values 500'd, branch_id=abc silently used
        // the session branch.
        $borrowerName = InputValidation::text($request, 'borrower_name', 150);
        $mobile = InputValidation::text($request, 'mobile', 20);
        $amountCents = InputValidation::moneyCents($request->body('amount'));
        $amount = $amountCents === null ? null : $amountCents / 100;
        $note = InputValidation::text($request, 'note', 255);
        $today = date('Y-m-d');
        $loanDate = InputValidation::text($request, 'loan_date', 10, $today);
        [$branchOk, $requestedBranch] = InputValidation::branchId($request->body('branch_id'));
        if (!$branchOk) {
            Response::error('branch_id must be a valid branch number.', 422);
            return;
        }
        $branchId = $requestedBranch ?? (int)$session['branchId'];

        if ($borrowerName === null) {
            Response::error('Borrower name must be text of at most 150 characters.', 422);
            return;
        }
        if ($borrowerName === '') {
            Response::error('Enter the name of the person taking udhaar.', 422);
            return;
        }
        if ($mobile === null) {
            Response::error('Enter a valid mobile number, e.g. 03001234567, or leave it empty.', 422);
            return;
        }
        $mobile = $mobile ?: null;
        if ($mobile !== null && !preg_match('/^(\+92|0)3\d{9}$/', preg_replace('/[\s-]/', '', $mobile))) {
            Response::error('Enter a valid mobile number, e.g. 03001234567, or leave it empty.', 422);
            return;
        }
        if ($amount === null || $amountCents <= 0) {
            Response::error('Enter a valid amount greater than zero, e.g. 5000 or 5000.50.', 422);
            return;
        }
        if ($note === null) {
            Response::error('Note must be text of at most 255 characters.', 422);
            return;
        }
        $note = $note ?: null;
        if ($loanDate === null) {
            Response::error('Udhaar date must be today (YYYY-MM-DD).', 422);
            return;
        }
        if ($loanDate !== $today) {
            Response::error('Udhaar is cash from today\'s drawer, so the date must be today.', 422);
            return;
        }

        Database::beginTransaction();
        try {
            $branchStmt = $pdo->prepare("SELECT id FROM branches WHERE id = ? FOR UPDATE");
            $branchStmt->execute([$branchId]);
            if (!$branchStmt->fetchColumn()) {
                Database::rollBack();
                Response::error('Branch not found.', 422);
                return;
            }
            $shiftId = self::lockOpenShift($pdo, (int)$session['userId'], $branchId);
            if ($shiftId === null) {
                Database::rollBack();
                Response::error('No open cash drawer shift found for your branch. Please open a shift before giving udhaar.', 409);
                return;
            }

            $stmt = $pdo->prepare(
                "INSERT INTO general_loans
                    (branch_id, borrower_name, mobile, amount, loan_date, note,
                     shift_id, created_by, idempotency_key, idempotency_request_hash)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                $branchId, $borrowerName, $mobile, $amount, $loanDate, $note,
                $shiftId, (int)$session['userId'], $idempotencyKey, $idempotencyHash,
            ]);
            $id = (int)$pdo->lastInsertId();

            Auth::logAudit(
                (int)$session['userId'],
                'CREATE_GENERAL_LOAN',
                'GeneralUdhaar',
                $id,
                "Gave general udhaar Rs. " . number_format($amount, 2)
                    . " to {$borrowerName}, drawer shift #{$shiftId}",
                $request->getClientIp()
            );
            Database::commit();
        } catch (\PDOException $e) {
            Database::rollBack();
            if ((string)$e->getCode() === '23000' || str_contains($e->getMessage(), '1062')) {
                $existing = self::findLoanByKey($pdo, $idempotencyKey);
                if ($existing) {
                    Idempotency::assertHashMatches($existing['idempotency_request_hash'] ?? null, $idempotencyHash);
                    Response::success(self::loanPayload($pdo, $existing, true), 'Udhaar already recorded. Returning the original entry.', 200);
                    return;
                }
            }
            throw $e;
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        Response::success([
            'id' => $id,
            'branch_id' => $branchId,
            'borrower_name' => $borrowerName,
            'mobile' => $mobile,
            'amount' => $amount,
            'repaid_amount' => 0.0,
            'balance' => $amount,
            'loan_date' => $loanDate,
            'note' => $note,
            'status' => 'ACTIVE',
            'shift_id' => $shiftId,
        ], 'Udhaar recorded. Drawer cash is reduced by this amount; it is not a sale or expense.', 201);
    }

    /**
     * POST /api/general-udhaar/loans/{id}/repayments (ADMIN only) —
     * cash back into the ADMIN's OPEN shift today; auto-clears.
     */
    public function storeRepayment(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $loanId = (int)($params['id'] ?? 0);
        $idempotencyKey = Idempotency::requireKey($request, 'record udhaar repayment');
        $idempotencyHash = Idempotency::requestHash(
            ['scope' => 'general_loan_repayment', 'user_id' => (int)$session['userId'], 'loan_id' => $loanId],
            $request->body()
        );
        $pdo = Database::getConnection();
        if (!self::tablesExist($pdo)) {
            Response::error('General Udhaar is not set up on this server yet. Please run migration 038 first.', 409);
            return;
        }

        $existing = self::findRepaymentByKey($pdo, $idempotencyKey);
        if ($existing) {
            Idempotency::assertHashMatches($existing['idempotency_request_hash'] ?? null, $idempotencyHash);
            Response::success([
                'id' => (int)$existing['id'],
                'loan_id' => (int)$existing['loan_id'],
                'amount' => (float)$existing['amount'],
                'status' => $existing['status'],
                'idempotent_replay' => true,
            ], 'Repayment already recorded. Returning the original entry.', 200);
            return;
        }

        // L-09 strict money/text/date, as in storeLoan().
        $amountCents = InputValidation::moneyCents($request->body('amount'));
        $amount = $amountCents === null ? null : $amountCents / 100;
        $note = InputValidation::text($request, 'note', 255);
        $today = date('Y-m-d');
        $repayDate = InputValidation::text($request, 'repay_date', 10, $today);

        if ($amount === null || $amountCents <= 0) {
            Response::error('Enter a valid amount greater than zero, e.g. 5000 or 5000.50.', 422);
            return;
        }
        if ($note === null) {
            Response::error('Note must be text of at most 255 characters.', 422);
            return;
        }
        $note = $note ?: null;
        if ($repayDate === null) {
            Response::error('Repayment date must be today (YYYY-MM-DD).', 422);
            return;
        }
        if ($repayDate !== $today) {
            Response::error('Repayment is cash into today\'s drawer, so the date must be today.', 422);
            return;
        }

        Database::beginTransaction();
        try {
            $loanStmt = $pdo->prepare("SELECT * FROM general_loans WHERE id = ? FOR UPDATE");
            $loanStmt->execute([$loanId]);
            $loan = $loanStmt->fetch(PDO::FETCH_ASSOC);
            if (!$loan) {
                Database::rollBack();
                Response::error('Udhaar entry not found.', 404);
                return;
            }
            if ($loan['status'] === 'VOID') {
                Database::rollBack();
                Response::error('This udhaar entry is void; repayment cannot be recorded on it.', 409);
                return;
            }
            // Cents-exact balance (L-18): integer paisa, no
            // float epsilon around "fully repaid".
            $balanceCents = (int)round((float)$loan['amount'] * 100)
                - (int)round(self::repaidFor($pdo, $loanId) * 100);
            $balance = $balanceCents / 100;
            if ($balanceCents <= 0) {
                Database::rollBack();
                Response::error('This udhaar is already fully repaid (cleared).', 409);
                return;
            }
            if ($amountCents > $balanceCents) {
                Database::rollBack();
                Response::error(
                    'Amount is more than the remaining balance (Rs. '
                    . number_format($balance, 2) . ').',
                    422
                );
                return;
            }

            $branchId = (int)$loan['branch_id'];
            $shiftId = self::lockOpenShift($pdo, (int)$session['userId'], $branchId);
            if ($shiftId === null) {
                Database::rollBack();
                Response::error('No open cash drawer shift found for this branch. Please open a shift before recording repayment.', 409);
                return;
            }

            $stmt = $pdo->prepare(
                "INSERT INTO general_loan_repayments
                    (loan_id, branch_id, amount, repay_date, shift_id,
                     received_by, note, idempotency_key, idempotency_request_hash)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                $loanId, $branchId, $amount, $repayDate, $shiftId,
                (int)$session['userId'], $note, $idempotencyKey, $idempotencyHash,
            ]);
            $id = (int)$pdo->lastInsertId();

            $newBalance = ($balanceCents - $amountCents) / 100;
            $newStatus = $balanceCents - $amountCents <= 0 ? 'CLEARED' : 'ACTIVE';
            if ($newStatus !== $loan['status']) {
                $pdo->prepare("UPDATE general_loans SET status = ? WHERE id = ?")
                    ->execute([$newStatus, $loanId]);
            }

            Auth::logAudit(
                (int)$session['userId'],
                'CREATE_GENERAL_LOAN_REPAYMENT',
                'GeneralUdhaar',
                $id,
                "Received udhaar repayment Rs. " . number_format($amount, 2)
                    . " from {$loan['borrower_name']} (loan #{$loanId}), drawer shift #{$shiftId}"
                    . ($newStatus === 'CLEARED' ? '; loan cleared' : ''),
                $request->getClientIp()
            );
            Database::commit();
        } catch (\PDOException $e) {
            Database::rollBack();
            if ((string)$e->getCode() === '23000' || str_contains($e->getMessage(), '1062')) {
                $existing = self::findRepaymentByKey($pdo, $idempotencyKey);
                if ($existing) {
                    Idempotency::assertHashMatches($existing['idempotency_request_hash'] ?? null, $idempotencyHash);
                    Response::success([
                        'id' => (int)$existing['id'],
                        'loan_id' => (int)$existing['loan_id'],
                        'amount' => (float)$existing['amount'],
                        'status' => $existing['status'],
                        'idempotent_replay' => true,
                    ], 'Repayment already recorded. Returning the original entry.', 200);
                    return;
                }
            }
            throw $e;
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        Response::success([
            'id' => $id,
            'loan_id' => $loanId,
            'amount' => $amount,
            'repay_date' => $repayDate,
            'balance' => $newBalance,
            'loan_status' => $newStatus,
        ], $newStatus === 'CLEARED'
            ? 'Repayment recorded. Udhaar fully repaid and cleared.'
            : 'Repayment recorded. Remaining balance Rs. ' . number_format($newBalance, 2) . '.', 201);
    }

    /**
     * POST /api/general-udhaar/loans/{id}/void (ADMIN only).
     * Refused with ACTIVE repayments or a closed shift.
     */
    public function voidLoan(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);
        // Reason stays optional until the void dialog collects
        // one (it currently sends {}); a non-text/over-length
        // reason is a 422 instead of "Array"/a 500.
        $reason = InputValidation::text($request, 'reason', 255);
        if ($reason === null) {
            Response::error('Void reason must be text of at most 255 characters.', 422);
            return;
        }
        $reason = $reason ?: null;
        $pdo = Database::getConnection();
        if (!self::tablesExist($pdo)) {
            Response::error('General Udhaar is not set up on this server yet. Please run migration 038 first.', 409);
            return;
        }

        Database::beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT * FROM general_loans WHERE id = ? FOR UPDATE");
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                Database::rollBack();
                Response::error('Udhaar entry not found.', 404);
                return;
            }
            if ($row['status'] === 'VOID') {
                Database::rollBack();
                Response::error('This udhaar entry is already void.', 409);
                return;
            }
            if ((int)round(self::repaidFor($pdo, $id) * 100) > 0) {
                Database::rollBack();
                Response::error('Repayments are recorded on this udhaar. Void the repayments first, then void the udhaar.', 409);
                return;
            }
            [$voidOk, $voidShiftId, $voidError] = self::resolveVoidShift(
                $pdo, $session, $row, 'general_loans', 'udhaar');
            if (!$voidOk) {
                Database::rollBack();
                Response::error($voidError, 409);
                return;
            }

            if (self::voidShiftColumnExists($pdo, 'general_loans')) {
                $pdo->prepare(
                    "UPDATE general_loans
                     SET status = 'VOID', void_reason = ?, voided_by = ?,
                         voided_at = NOW(), void_shift_id = ?
                     WHERE id = ?"
                )->execute([$reason, (int)$session['userId'], $voidShiftId, $id]);
            } else {
                $pdo->prepare(
                    "UPDATE general_loans
                     SET status = 'VOID', void_reason = ?, voided_by = ?, voided_at = NOW()
                     WHERE id = ?"
                )->execute([$reason, (int)$session['userId'], $id]);
            }

            Auth::logAudit(
                (int)$session['userId'],
                'VOID_GENERAL_LOAN',
                'GeneralUdhaar',
                $id,
                "Voided general udhaar #{$id} (Rs. " . number_format((float)$row['amount'], 2)
                    . " to {$row['borrower_name']})"
                    . ($reason !== null ? ": {$reason}" : ''),
                $request->getClientIp()
            );
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        Response::success(
            ['id' => $id, 'status' => 'VOID',
             'void_shift_id' => $voidShiftId ?? null,
             'correcting_entry' => ($voidShiftId ?? null) !== null
                 && !empty($row['shift_id'])
                 && $voidShiftId !== (int)$row['shift_id']],
            'Udhaar voided. Drawer cash is restored.'
        );
    }

    /**
     * POST /api/general-udhaar/repayments/{id}/void (ADMIN only).
     * Reopens a cleared loan; refused once its shift is closed.
     */
    public function voidRepayment(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);
        // Reason stays optional until the void dialog collects
        // one (it currently sends {}); a non-text/over-length
        // reason is a 422 instead of "Array"/a 500.
        $reason = InputValidation::text($request, 'reason', 255);
        if ($reason === null) {
            Response::error('Void reason must be text of at most 255 characters.', 422);
            return;
        }
        $reason = $reason ?: null;
        $pdo = Database::getConnection();
        if (!self::tablesExist($pdo)) {
            Response::error('General Udhaar is not set up on this server yet. Please run migration 038 first.', 409);
            return;
        }

        Database::beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT * FROM general_loan_repayments WHERE id = ? FOR UPDATE");
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                Database::rollBack();
                Response::error('Repayment entry not found.', 404);
                return;
            }
            if ($row['status'] === 'VOID') {
                Database::rollBack();
                Response::error('This repayment is already void.', 409);
                return;
            }
            [$voidOk, $voidShiftId, $voidError] = self::resolveVoidShift(
                $pdo, $session, $row, 'general_loan_repayments', 'repayment');
            if (!$voidOk) {
                Database::rollBack();
                Response::error($voidError, 409);
                return;
            }

            $loanStmt = $pdo->prepare("SELECT * FROM general_loans WHERE id = ? FOR UPDATE");
            $loanStmt->execute([(int)$row['loan_id']]);
            $loan = $loanStmt->fetch(PDO::FETCH_ASSOC);

            if (self::voidShiftColumnExists($pdo, 'general_loan_repayments')) {
                $pdo->prepare(
                    "UPDATE general_loan_repayments
                     SET status = 'VOID', void_reason = ?, voided_by = ?,
                         voided_at = NOW(), void_shift_id = ?
                     WHERE id = ?"
                )->execute([$reason, (int)$session['userId'], $voidShiftId, $id]);
            } else {
                $pdo->prepare(
                    "UPDATE general_loan_repayments
                     SET status = 'VOID', void_reason = ?, voided_by = ?, voided_at = NOW()
                     WHERE id = ?"
                )->execute([$reason, (int)$session['userId'], $id]);
            }

            $loanStatus = $loan['status'] ?? 'ACTIVE';
            if ($loan && $loan['status'] === 'CLEARED') {
                $pdo->prepare("UPDATE general_loans SET status = 'ACTIVE' WHERE id = ?")
                    ->execute([(int)$row['loan_id']]);
                $loanStatus = 'ACTIVE';
            }

            Auth::logAudit(
                (int)$session['userId'],
                'VOID_GENERAL_LOAN_REPAYMENT',
                'GeneralUdhaar',
                $id,
                "Voided udhaar repayment #{$id} (Rs. " . number_format((float)$row['amount'], 2)
                    . ", loan #{$row['loan_id']})"
                    . ($reason !== null ? ": {$reason}" : ''),
                $request->getClientIp()
            );
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        Response::success(
            ['id' => $id, 'status' => 'VOID', 'loan_status' => $loanStatus,
             'void_shift_id' => $voidShiftId ?? null,
             'correcting_entry' => ($voidShiftId ?? null) !== null
                 && !empty($row['shift_id'])
                 && $voidShiftId !== (int)$row['shift_id']],
            'Repayment voided. Drawer cash and udhaar balance are restored.'
        );
    }
}
