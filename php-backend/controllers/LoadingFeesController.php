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
 * Loading / Unloading mazdoor fee (migration 036).
 *
 * The customer pays the loading fee on the bill (sales.loading_fee,
 * inside grand_total), but the money belongs to the mazdoor: it is
 * an amanat, not shop income, and profit reads exclude it. This
 * controller tracks the other side: cash paid out to the mazdoor
 * from the signed-in user's OPEN drawer shift (DrawerCashHelper
 * counts ACTIVE rows as drawer cash-out). Balance payable =
 * collected fees (non-void sales) - ACTIVE mazdoor payments.
 * Voiding a payment is ADMIN-only and refused once its shift is
 * closed, mirroring Paint Cards / Hawala.
 */
class LoadingFeesController
{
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

    private static function findByIdempotencyKey(PDO $pdo, string $key): ?array
    {
        $stmt = $pdo->prepare(
            "SELECT * FROM loading_fee_payments
             WHERE idempotency_key = ? COLLATE utf8mb4_unicode_ci LIMIT 1"
        );
        $stmt->execute([$key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private static function paymentPayload(array $row, bool $replay = false): array
    {
        return [
            'id' => (int)$row['id'],
            'branch_id' => (int)$row['branch_id'],
            'mazdoor_name' => $row['mazdoor_name'],
            'amount' => (float)$row['amount'],
            'payment_date' => $row['payment_date'],
            'shift_id' => $row['shift_id'] !== null ? (int)$row['shift_id'] : null,
            'paid_by' => (int)$row['paid_by'],
            'notes' => $row['notes'],
            'status' => $row['status'],
            'idempotent_replay' => $replay,
        ];
    }

    /** Collected fees / paid totals for a branch scope (null = all). */
    private static function totals(PDO $pdo, ?int $branchScope): array
    {
        $today = date('Y-m-d');
        $monthStart = date('Y-m-01');
        $branchSql = $branchScope !== null ? ' AND branch_id = ?' : '';
        $bindings = $branchScope !== null ? [$branchScope] : [];

        // M-02: these are BILLED fees (non-void bills, billed
        // basis per owner decision), not cash collected — a bill
        // the customer has not paid yet still counts. The month
        // figure is capped at today so future-dated bills never
        // inflate it.
        $collected = $pdo->prepare(
            "SELECT
                COALESCE(SUM(CASE WHEN DATE(sale_date) = ? THEN loading_fee ELSE 0 END), 0) AS today,
                COALESCE(SUM(CASE WHEN DATE(sale_date) >= ? AND DATE(sale_date) <= ? THEN loading_fee ELSE 0 END), 0) AS month,
                COALESCE(SUM(loading_fee), 0) AS total
             FROM sales
             WHERE status <> 'VOID' AND COALESCE(loading_fee, 0) > 0" . $branchSql
        );
        $collected->execute(array_merge([$today, $monthStart, $today], $bindings));
        $c = $collected->fetch(PDO::FETCH_ASSOC);

        $paid = ['today' => 0.0, 'month' => 0.0, 'total' => 0.0];
        $tableExists = (bool)$pdo->query(
            "SHOW TABLES LIKE 'loading_fee_payments'"
        )->fetchColumn();
        if ($tableExists) {
            $paidStmt = $pdo->prepare(
                "SELECT
                    COALESCE(SUM(CASE WHEN payment_date = ? THEN amount ELSE 0 END), 0) AS today,
                    COALESCE(SUM(CASE WHEN payment_date >= ? AND payment_date <= ? THEN amount ELSE 0 END), 0) AS month,
                    COALESCE(SUM(amount), 0) AS total
                 FROM loading_fee_payments
                 WHERE status = 'ACTIVE'" . $branchSql
            );
            $paidStmt->execute(array_merge([$today, $monthStart, $today], $bindings));
            $p = $paidStmt->fetch(PDO::FETCH_ASSOC);
            $paid = [
                'today' => (float)$p['today'],
                'month' => (float)$p['month'],
                'total' => (float)$p['total'],
            ];
        }

        return [
            'billed_today' => round((float)$c['today'], 2),
            'billed_month' => round((float)$c['month'], 2),
            'billed_total' => round((float)$c['total'], 2),
            // Legacy aliases (same billed figures).
            'collected_today' => round((float)$c['today'], 2),
            'collected_month' => round((float)$c['month'], 2),
            'collected_total' => round((float)$c['total'], 2),
            'paid_today' => round($paid['today'], 2),
            'paid_month' => round($paid['month'], 2),
            'paid_total' => round($paid['total'], 2),
            'balance_payable' => round((float)$c['total'] - $paid['total'], 2),
        ];
    }

    /**
     * GET /api/loading-fees
     * Cashier pinned to session branch; ADMIN all branches unless
     * branch_id given. Returns summary + recent fee entries (from
     * sales) + recent mazdoor payments.
     */
    public function index(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';
        $pdo = Database::getConnection();

        // L-18: branch_id=abc used to become branch 0 (empty
        // lists, no error) for ADMIN and was silently ignored
        // for a cashier. Invalid is a 422; a cashier naming
        // another branch is 403, like the cash drawer reads.
        [$branchOk, $requestedBranch] = InputValidation::branchId($request->query('branch_id'), true);
        if (!$branchOk) {
            Response::error('branch_id must be a valid branch number or all.', 422);
            return;
        }
        $branchScope = null;
        if (!$isAdmin) {
            if ($requestedBranch !== null && $requestedBranch !== (int)$session['branchId']) {
                Response::error('Forbidden: You can only view loading fees for your branch.', 403);
                return;
            }
            $branchScope = (int)$session['branchId'];
        } else {
            $branchScope = $requestedBranch;
        }
        $branchSql = $branchScope !== null ? ' AND s.branch_id = ?' : '';
        $bindings = $branchScope !== null ? [$branchScope] : [];

        // M-09: explicit pagination for both lists (defaults keep
        // the old first page); totals below say when more exist,
        // so neither list is ever silently truncated.
        $entriesLimit = InputValidation::pagination($request->query('entries_limit'), 100, 1, 500);
        $entriesOffset = InputValidation::pagination($request->query('entries_offset'), 0, 0, PHP_INT_MAX);
        $paymentsLimit = InputValidation::pagination($request->query('payments_limit'), 100, 1, 500);
        $paymentsOffset = InputValidation::pagination($request->query('payments_offset'), 0, 0, PHP_INT_MAX);
        if ($entriesLimit === null || $entriesOffset === null
            || $paymentsLimit === null || $paymentsOffset === null) {
            Response::error('Pagination limits and offsets must be whole numbers (limits at least 1, offsets at least 0).', 422);
            return;
        }

        $entriesCountStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM sales s
             WHERE s.status <> 'VOID' AND COALESCE(s.loading_fee, 0) > 0" . $branchSql
        );
        $entriesCountStmt->execute($bindings);
        $entriesTotal = (int)$entriesCountStmt->fetchColumn();

        $entriesStmt = $pdo->prepare(
            "SELECT s.id, s.invoice_number, s.sale_date, s.loading_fee,
                    s.branch_id, b.name AS branch_name,
                    c.name AS customer_name
             FROM sales s
             LEFT JOIN branches b ON b.id = s.branch_id
             LEFT JOIN customers c ON c.id = s.customer_id
             WHERE s.status <> 'VOID' AND COALESCE(s.loading_fee, 0) > 0" . $branchSql . "
             ORDER BY s.sale_date DESC, s.id DESC LIMIT ? OFFSET ?"
        );
        $pos = 1;
        foreach ($bindings as $binding) {
            $entriesStmt->bindValue($pos++, $binding, PDO::PARAM_INT);
        }
        $entriesStmt->bindValue($pos++, $entriesLimit, PDO::PARAM_INT);
        $entriesStmt->bindValue($pos, $entriesOffset, PDO::PARAM_INT);
        $entriesStmt->execute();
        $entries = $entriesStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($entries as &$e) {
            $e['id'] = (int)$e['id'];
            $e['loading_fee'] = (float)$e['loading_fee'];
            $e['branch_id'] = $e['branch_id'] !== null ? (int)$e['branch_id'] : null;
        }
        unset($e);

        $payments = [];
        $paymentsTotal = 0;
        $tableExists = (bool)$pdo->query(
            "SHOW TABLES LIKE 'loading_fee_payments'"
        )->fetchColumn();
        if ($tableExists) {
            $payBranchSql = $branchScope !== null ? ' AND p.branch_id = ?' : '';
            $payCountStmt = $pdo->prepare(
                "SELECT COUNT(*) FROM loading_fee_payments p WHERE 1 = 1" . $payBranchSql
            );
            $payCountStmt->execute($bindings);
            $paymentsTotal = (int)$payCountStmt->fetchColumn();
            $payStmt = $pdo->prepare(
                "SELECT p.*, b.name AS branch_name, u.name AS paid_by_name
                 FROM loading_fee_payments p
                 LEFT JOIN branches b ON b.id = p.branch_id
                 LEFT JOIN users u ON u.id = p.paid_by
                 WHERE 1 = 1" . $payBranchSql . "
                 ORDER BY p.payment_date DESC, p.id DESC LIMIT ? OFFSET ?"
            );
            $pos = 1;
            foreach ($bindings as $binding) {
                $payStmt->bindValue($pos++, $binding, PDO::PARAM_INT);
            }
            $payStmt->bindValue($pos++, $paymentsLimit, PDO::PARAM_INT);
            $payStmt->bindValue($pos, $paymentsOffset, PDO::PARAM_INT);
            $payStmt->execute();
            $payments = $payStmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($payments as &$p) {
                $p['id'] = (int)$p['id'];
                $p['branch_id'] = (int)$p['branch_id'];
                $p['amount'] = (float)$p['amount'];
                $p['paid_by'] = (int)$p['paid_by'];
                unset($p['idempotency_key'], $p['idempotency_request_hash']);
            }
            unset($p);
        }

        Response::success([
            'summary' => self::totals($pdo, $branchScope),
            'fee_entries' => $entries,
            'entries_total' => $entriesTotal,
            'entries_limit' => $entriesLimit,
            'entries_offset' => $entriesOffset,
            'payments' => $payments,
            'payments_total' => $paymentsTotal,
            'payments_limit' => $paymentsLimit,
            'payments_offset' => $paymentsOffset,
        ]);
    }

    /**
     * POST /api/loading-fees/payments — pay the mazdoor cash from
     * the signed-in user's OPEN shift today. Amount cannot exceed
     * the branch balance payable (collected - already paid); the
     * branch row lock serializes concurrent payments.
     */
    public function storePayment(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';
        $idempotencyKey = Idempotency::requireKey($request, 'pay the mazdoor loading fee');
        $idempotencyHash = Idempotency::requestHash(
            ['scope' => 'loading_fee_payment', 'user_id' => (int)$session['userId']],
            $request->body()
        );
        $pdo = Database::getConnection();

        $existing = self::findByIdempotencyKey($pdo, $idempotencyKey);
        if ($existing) {
            Idempotency::assertHashMatches($existing['idempotency_request_hash'] ?? null, $idempotencyHash);
            Response::success(self::paymentPayload($existing, true), 'Mazdoor payment already recorded. Returning the original entry.', 200);
            return;
        }

        // L-09: strict text/money/date/branch. '100abc' used to
        // pay Rs. 100, an array name became "Array", INF and
        // over-length values 500'd, branch_id=abc silently used
        // the session branch.
        $mazdoorName = InputValidation::text($request, 'mazdoor_name', 150);
        $amountCents = InputValidation::moneyCents($request->body('amount'));
        $amount = $amountCents === null ? null : $amountCents / 100;
        $notes = InputValidation::text($request, 'notes', 255);
        $today = date('Y-m-d');
        $paymentDate = InputValidation::text($request, 'payment_date', 10, $today);

        [$branchOk, $requestedBranch] = InputValidation::branchId($request->body('branch_id'));
        if (!$branchOk) {
            Response::error('branch_id must be a valid branch number.', 422);
            return;
        }
        $branchId = (int)$session['branchId'];
        if ($requestedBranch !== null && $requestedBranch !== $branchId) {
            if (!$isAdmin) {
                Response::error('Mazdoor payment branch must be your session branch. Switch branch first.', 422);
                return;
            }
            $branchId = $requestedBranch;
        }

        if ($mazdoorName === null) {
            Response::error('Mazdoor name must be text of at most 150 characters.', 422);
            return;
        }
        if ($mazdoorName === '') {
            Response::error('Enter the mazdoor name.', 422);
            return;
        }
        if ($amount === null || $amountCents <= 0) {
            Response::error('Enter a valid amount greater than zero, e.g. 500 or 500.50.', 422);
            return;
        }
        if ($notes === null) {
            Response::error('Notes must be text of at most 255 characters.', 422);
            return;
        }
        $notes = $notes ?: null;
        if ($paymentDate === null) {
            Response::error('Payment date must be today (YYYY-MM-DD).', 422);
            return;
        }
        if ($paymentDate !== $today) {
            Response::error('Mazdoor payment is cash from today\'s drawer, so the date must be today.', 422);
            return;
        }

        Database::beginTransaction();
        try {
            // Serialize payments per branch so the balance check
            // below cannot be raced by a second payment.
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
                Response::error('No open cash drawer shift found for your branch. Please open a shift before paying the mazdoor.', 409);
                return;
            }

            $balance = self::totals($pdo, $branchId)['balance_payable'];
            // Cents-exact compare (L-18): no float epsilon that
            // could let a paisa over the payable balance through.
            if ($amountCents > (int)round($balance * 100)) {
                Database::rollBack();
                Response::error(
                    'Amount is more than the loading fee balance payable (Rs. '
                    . number_format(max(0, $balance), 2)
                    . '). Collect more loading fee first or pay a smaller amount.',
                    422
                );
                return;
            }

            $stmt = $pdo->prepare(
                "INSERT INTO loading_fee_payments
                    (branch_id, mazdoor_name, amount, payment_date, shift_id,
                     paid_by, notes, idempotency_key, idempotency_request_hash)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                $branchId, $mazdoorName, $amount, $paymentDate, $shiftId,
                (int)$session['userId'], $notes, $idempotencyKey, $idempotencyHash,
            ]);
            $id = (int)$pdo->lastInsertId();

            Auth::logAudit(
                (int)$session['userId'],
                'CREATE_LOADING_FEE_PAYMENT',
                'LoadingFees',
                $id,
                "Paid mazdoor {$mazdoorName} Rs. " . number_format($amount, 2)
                    . " loading fee, drawer shift #{$shiftId}",
                $request->getClientIp()
            );

            Database::commit();
        } catch (\PDOException $e) {
            Database::rollBack();
            if ((string)$e->getCode() === '23000' || str_contains($e->getMessage(), '1062')) {
                $existing = self::findByIdempotencyKey($pdo, $idempotencyKey);
                if ($existing) {
                    Idempotency::assertHashMatches($existing['idempotency_request_hash'] ?? null, $idempotencyHash);
                    Response::success(self::paymentPayload($existing, true), 'Mazdoor payment already recorded. Returning the original entry.', 200);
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
            'mazdoor_name' => $mazdoorName,
            'amount' => $amount,
            'payment_date' => $paymentDate,
            'shift_id' => $shiftId,
            'paid_by' => (int)$session['userId'],
            'notes' => $notes,
            'status' => 'ACTIVE',
            'balance_payable' => ((int)round($balance * 100) - $amountCents) / 100,
        ], 'Mazdoor payment recorded. Drawer cash is reduced by this amount.', 201);
    }

    /**
     * POST /api/loading-fees/payments/{id}/void (ADMIN only).
     * Refused once the payment shift is closed.
     */
    public function voidPayment(Request $request, array $params = []): void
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

        Database::beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT * FROM loading_fee_payments WHERE id = ? FOR UPDATE");
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                Database::rollBack();
                Response::error('Mazdoor payment entry not found.', 404);
                return;
            }
            if ($row['status'] === 'VOID') {
                Database::rollBack();
                Response::error('This mazdoor payment is already void.', 409);
                return;
            }
            if (!empty($row['shift_id'])) {
                $shiftStmt = $pdo->prepare(
                    "SELECT status FROM cash_drawer_shifts WHERE id = ? FOR UPDATE"
                );
                $shiftStmt->execute([(int)$row['shift_id']]);
                if ($shiftStmt->fetchColumn() !== 'OPEN') {
                    Database::rollBack();
                    Response::error('This mazdoor payment was paid from a closed drawer shift; its Z-report cannot be rewritten. Record a correcting entry instead of voiding.', 409);
                    return;
                }
            }

            $pdo->prepare(
                "UPDATE loading_fee_payments
                 SET status = 'VOID', void_reason = ?, voided_by = ?, voided_at = NOW()
                 WHERE id = ?"
            )->execute([$reason, (int)$session['userId'], $id]);

            Auth::logAudit(
                (int)$session['userId'],
                'VOID_LOADING_FEE_PAYMENT',
                'LoadingFees',
                $id,
                "Voided mazdoor payment #{$id} (Rs. " . number_format((float)$row['amount'], 2) . ")"
                    . ($reason !== null ? ": {$reason}" : ''),
                $request->getClientIp()
            );

            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        Response::success(['id' => $id, 'status' => 'VOID'], 'Mazdoor payment voided. Drawer cash and balance payable are restored.');
    }
}
