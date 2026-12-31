<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\DrawerCashHelper;
use App\Core\Idempotency;
use App\Core\Policy;
use App\Core\Request;
use App\Core\Response;
use PDO;

class CashDrawerController
{
    // Stage 1 cashier branch security: a non-admin's effective branch is
    // always the session branch. A client-supplied branch_id that differs
    // is 403 on reads and 422 on writes; another cashier's / another
    // branch's shift is 404 (existence is not revealed). ADMIN keeps
    // all-branch oversight reads, but expense/close act only on the
    // admin's own OPEN shift, same as a cashier.

    private static function isAdmin(array $session): bool
    {
        return (($session['role'] ?? '') === 'ADMIN');
    }

    /** F-21: exact expense<->drawer link column (migration 024). */
    private static function hasDrawerLinkColumn(PDO $pdo): bool
    {
        static $exists = null;
        if ($exists === null) {
            try {
                $exists = (bool)$pdo->query(
                    "SHOW COLUMNS FROM expenses LIKE 'drawer_expense_id'"
                )->fetchColumn();
            } catch (\Throwable $e) {
                $exists = false;
            }
        }
        return $exists;
    }

    /** Real branch identity for shift slips (never a hard-coded code). */
    private static function branchMeta(PDO $pdo, int $branchId): array
    {
        $stmt = $pdo->prepare("SELECT name, code FROM branches WHERE id = ?");
        $stmt->execute([$branchId]);
        $b = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        return [
            'branch_id' => $branchId,
            'branch_name' => $b['name'] ?? null,
            'branch_code' => $b['code'] ?? null,
        ];
    }

    /** Parse a client branch_id: null = absent, -1 = 'all'/invalid. */
    private static function requestedBranchId(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', trim($value)))) {
            return (int)$value;
        }
        return -1;
    }

    /** Read guard: returns the effective branch (null = all, ADMIN only). */
    private static function readBranchScope(array $session, mixed $requested, bool $allowAllForAdmin): ?int
    {
        $branchId = self::requestedBranchId($requested);
        if (!self::isAdmin($session)) {
            if ($branchId !== null && $branchId !== (int)$session['branchId']) {
                Response::error('Forbidden: You can only view cash drawer data for your branch.', 403);
            }
            return (int)$session['branchId'];
        }
        if ($branchId === null || $branchId === -1) {
            return $allowAllForAdmin ? null : (int)$session['branchId'];
        }
        return $branchId;
    }

    /** Write guard: returns the effective branch for the write. */
    private static function writeBranch(array $session, mixed $requested): int
    {
        $branchId = self::requestedBranchId($requested);
        if (!self::isAdmin($session)) {
            if ($branchId !== null && $branchId !== (int)$session['branchId']) {
                Response::error('Branch mismatch: you can only act in your session branch.', 422);
            }
            return (int)$session['branchId'];
        }
        return ($branchId !== null && $branchId > 0) ? $branchId : (int)$session['branchId'];
    }

    /**
     * GET /api/cash-drawer/status
     */
    public function status(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $cashierId = $session['userId'];
        $branchId = self::readBranchScope($session, $request->query('branch_id'), false);

        $pdo = Database::getConnection();

        $stmt = $pdo->prepare("
            SELECT cds.*, b.name AS branch_name, b.code AS branch_code
            FROM cash_drawer_shifts cds
            LEFT JOIN branches b ON b.id = cds.branch_id
            WHERE cds.status = 'OPEN' AND cds.branch_id = ? AND cds.cashier_id = ?
            ORDER BY cds.opened_at DESC, cds.id DESC
            LIMIT 1
        ");
        $stmt->execute([$branchId, $cashierId]);
        $shift = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$shift) {
            // Check if there's any other open shift for this branch (e.g. for admin oversight)
            if ($session['role'] === 'ADMIN') {
                $anyStmt = $pdo->prepare("
                    SELECT cds.*, b.name AS branch_name, b.code AS branch_code
                    FROM cash_drawer_shifts cds
                    LEFT JOIN branches b ON b.id = cds.branch_id
                    WHERE cds.status = 'OPEN' AND cds.branch_id = ?
                    ORDER BY cds.opened_at DESC, cds.id DESC LIMIT 1
                ");
                $anyStmt->execute([$branchId]);
                $shift = $anyStmt->fetch(PDO::FETCH_ASSOC);
            }
        }

        if (!$shift) {
            Response::success([
                'is_open' => false,
                'shift'   => null,
            ]);
            return;
        }

        $shiftId = (int)$shift['id'];

        $metrics = self::drawerCashMetrics($pdo, $shiftId);
        $liveCashSales = $metrics['cash_sales_amount'];
        $liveOtherSales = $metrics['other_sales_amount'];
        $liveExpenses = $metrics['drawer_expenses_amount'];
        $liveRefunds = $metrics['cash_refunds_amount'];

        $openingFloat = (float)$shift['opening_balance'];
        $expectedCash = self::expectedCash($openingFloat, $metrics);

        // Fetch recent drawer expenses
        $recExpStmt = $pdo->prepare("
            SELECT * FROM drawer_expenses WHERE shift_id = ? ORDER BY id DESC LIMIT 10
        ");
        $recExpStmt->execute([$shiftId]);
        $expenses = $recExpStmt->fetchAll(PDO::FETCH_ASSOC);

        Response::success([
            'is_open' => true,
            'shift'   => [
                'id'                     => $shiftId,
                'shift_code'             => $shift['shift_code'],
                'branch_id'              => (int)$shift['branch_id'],
                'branch_name'            => $shift['branch_name'] ?? null,
                'branch_code'            => $shift['branch_code'] ?? null,
                'cashier_name'           => $shift['cashier_name'],
                'opened_at'              => $shift['opened_at'],
                'opening_balance'        => $openingFloat,
                'opening_notes'          => $shift['opening_notes'] ?? null,
                'cash_sales_amount'      => $liveCashSales,
                'other_sales_amount'     => $liveOtherSales,
                'total_sales_amount'     => $liveCashSales + $liveOtherSales,
                'cash_refunds_amount'    => $liveRefunds,
                'drawer_expenses_amount' => $liveExpenses,
                'customer_cash_payments_amount' => $metrics['customer_cash_payments_amount'],
                'reversal_cash_out_amount' => $metrics['reversal_cash_out_amount'],
                'supplier_cash_payments_amount' => $metrics['supplier_cash_payments_amount'],
                'supplier_reversal_cash_in_amount' => $metrics['supplier_reversal_cash_in_amount'],
                'settlement_allocations_on_cash_sales_amount' => $metrics['settlement_allocations_on_cash_sales_amount'],
                'paint_card_cash_out_amount' => $metrics['paint_card_cash_out_amount'],
                'paint_card_claim_cash_in_amount' => $metrics['paint_card_claim_cash_in_amount'],
                'paint_card_reversal_cash_out_amount' => $metrics['paint_card_reversal_cash_out_amount'],
                'hawala_cash_out_amount' => $metrics['hawala_cash_out_amount'],
                'hawala_client_cash_in_amount' => $metrics['hawala_client_cash_in_amount'],
                'hawala_reversal_cash_out_amount' => $metrics['hawala_reversal_cash_out_amount'],
                'loading_fee_cash_out_amount' => $metrics['loading_fee_cash_out_amount'],
                'general_udhaar_cash_out_amount' => $metrics['general_udhaar_cash_out_amount'],
                'general_udhaar_cash_in_amount' => $metrics['general_udhaar_cash_in_amount'],
                'expected_closing_cash'  => $expectedCash,
                'expenses_list'          => $expenses,
            ],
        ]);
    }

    /**
     * POST /api/cash-drawer/open
     */
    public function open(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $cashierId = $session['userId'];
        $branchId = self::writeBranch($session, $request->body('branch_id'));
        $openingFloat = (float)$request->body('opening_balance', 0);
        $openingNotesRaw = $request->body('opening_notes', '');
        if (!is_scalar($openingNotesRaw)) {
            Response::error('opening_notes must be text.', 422);
            return;
        }
        $openingNotes = trim((string)$openingNotesRaw) ?: null;

        if ($openingFloat < 0) {
            Response::error('Opening balance cannot be negative.', 422);
            return;
        }

        $pdo = Database::getConnection();

        // One OPEN shift per cashier, race-safe (Batch 2, audit item
        // 29): the check-then-insert used to run unlocked, so two
        // simultaneous opens (double-click / two tabs) both passed
        // the check and created two OPEN shifts. The cashier's user
        // row is now locked FOR UPDATE inside a transaction, which
        // serializes opens for that cashier without any migration
        // (migration 017 will add the database-level guarantee).
        // The rule is per cashier across ALL branches: an old shift
        // left open in another branch must be closed first, so cash
        // responsibility is never split between two drawers.
        Database::beginTransaction();
        try {
            $userLock = $pdo->prepare("SELECT id FROM users WHERE id = ? FOR UPDATE");
            $userLock->execute([$cashierId]);
            if (!$userLock->fetchColumn()) {
                Database::rollBack();
                Response::error('User not found.', 404);
                return;
            }

            $exist = $pdo->prepare(
                "SELECT id, shift_code, branch_id FROM cash_drawer_shifts
                 WHERE status = 'OPEN' AND cashier_id = ?
                 ORDER BY id DESC LIMIT 1 FOR UPDATE"
            );
            $exist->execute([$cashierId]);
            $existingShift = $exist->fetch(PDO::FETCH_ASSOC);

            if ($existingShift) {
                Database::rollBack();
                Response::error("You already have an open shift ({$existingShift['shift_code']}). Please close it first.", 409);
                return;
            }

            // Shift code allocation is serialized across cashiers with
            // a named lock (held to request end, like InvoiceHelper),
            // so concurrent opens cannot collide on the UNIQUE
            // shift_code either.
            $datePrefix = date('Ymd');
            $lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 30)');
            $lockStmt->execute(['shift_code_' . $datePrefix]);
            if ((int)$lockStmt->fetchColumn() !== 1) {
                throw new \RuntimeException('Shift opening is busy, please try again.');
            }
            $seqStmt = $pdo->prepare(
                "SELECT COALESCE(MAX(CAST(SUBSTRING(shift_code, ?) AS UNSIGNED)), 0)
                 FROM cash_drawer_shifts WHERE shift_code LIKE ?"
            );
            $codePrefix = "SHIFT-{$datePrefix}-";
            $seqStmt->execute([strlen($codePrefix) + 1, $codePrefix . '%']);
            $shiftCode = sprintf('%s%03d', $codePrefix, (int)$seqStmt->fetchColumn() + 1);

            $stmt = $pdo->prepare("
                INSERT INTO cash_drawer_shifts (
                    shift_code, branch_id, cashier_id, cashier_name, opened_at, status, opening_balance, opening_notes
                ) VALUES (?, ?, ?, ?, NOW(), 'OPEN', ?, ?)
            ");
            $stmt->execute([$shiftCode, $branchId, $cashierId, $session['name'], $openingFloat, $openingNotes]);
            $shiftId = (int)$pdo->lastInsertId();

            Auth::logAudit(
                $cashierId,
                'OPEN_DRAWER_SHIFT',
                'CashDrawer',
                $shiftId,
                "Opened cash drawer {$shiftCode} with float Rs. " . number_format($openingFloat, 2),
                $request->getClientIp()
            );

            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            // Migration 023's one-OPEN-shift-per-cashier unique index
            // is the backstop if two opens race past the row lock:
            // that is a friendly conflict, not a server error.
            if (Idempotency::isUniqueViolation($e)) {
                Response::error('You already have an open shift. Please close it first.', 409);
                return;
            }
            error_log('Failed to open cash drawer shift: ' . $e->getMessage());
            Response::error('Unable to open shift. Please try again.', 500);
            return;
        }

        Response::success(array_merge(self::branchMeta($pdo, $branchId), [
            'shift_id'        => $shiftId,
            'shift_code'      => $shiftCode,
            'opening_balance' => $openingFloat,
            'opening_notes'   => $openingNotes,
        ]), "Shift {$shiftCode} opened successfully!");
    }

    /**
     * POST /api/cash-drawer/expense (Petty Cash Payout)
     */
    public function expense(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        self::writeBranch($session, $request->body('branch_id'));
        $amount = (float)$request->body('amount', 0);
        $category = trim((string)$request->body('category', 'Miscellaneous'));
        $note = trim((string)($request->body('note') ?? $request->body('notes') ?? $request->body('title') ?? $request->body('description') ?? ''));
        $paidTo = trim((string)$request->body('paid_to', '')) ?: null;
        $shiftId = (int)$request->body('shift_id', 0);

        if ($amount <= 0) {
            Response::error('Expense amount must be greater than zero.', 422);
            return;
        }

        if ($note === '') {
            Response::error('A reason or description for the petty cash expense is required.', 422);
            return;
        }
        // Drawer petty cash is a cash expense: cashier cap Rs. 5,000
        // (owner decision, major 1), same as the expenses screen.
        $amount = round($amount, 2);
        Policy::assertCashierCashExpense($session, $amount);

        $pdo = Database::getConnection();

        // Idempotency (major 12): retried petty cash must not pay out twice.
        // FE09: the key is REQUIRED (frontend always sends one) so a
        // keyless retry can never pay out a second time.
        $idempotencyKey = Idempotency::parseKey($request);
        if ($idempotencyKey === null) {
            Response::error('Idempotency-Key header is required for a drawer expense.', 422);
            return;
        }
        $idempotencyHash = $idempotencyKey !== null
            ? Idempotency::requestHash(
                ['scope' => 'drawer_expense', 'user_id' => (int)$session['userId']],
                $request->body()
            )
            : null;
        if ($idempotencyKey !== null) {
            $record = Idempotency::findRecord($pdo, 'drawer_expense', $idempotencyKey, $idempotencyHash);
            if ($record !== null) {
                Idempotency::replayRecord($record, 'Petty cash expense already recorded. Returning the original expense.');
            }
        }

        if ($shiftId <= 0) {
            // Own OPEN shift only. The old fallback also matched any other
            // cashier's open shift in the branch, letting a cashier spend
            // from a colleague's drawer.
            if (self::isAdmin($session)) {
                $shiftQuery = $pdo->prepare("
                    SELECT id FROM cash_drawer_shifts
                    WHERE status = 'OPEN' AND cashier_id = ?
                    ORDER BY id DESC LIMIT 1
                ");
                $shiftQuery->execute([$session['userId']]);
            } else {
                $shiftQuery = $pdo->prepare("
                    SELECT id FROM cash_drawer_shifts
                    WHERE status = 'OPEN' AND cashier_id = ? AND branch_id = ?
                    ORDER BY id DESC LIMIT 1
                ");
                $shiftQuery->execute([$session['userId'], $session['branchId']]);
            }
            $shiftId = (int)$shiftQuery->fetchColumn();
        }

        if ($shiftId <= 0) {
            Response::error('No active cash drawer shift found. Please open a shift first.', 409);
            return;
        }

        Database::beginTransaction();

        try {
            // Daily cashier cash cap Rs. 10,000 (Task 1): locks the
            // user row first, before the shift lock, so both expense
            // screens serialize on the same lock order.
            Policy::lockCashierUserRow($pdo, $session);
            // Concurrent retry: the original may have committed while
            // we waited for the lock and filled the daily cap. Replay
            // it instead of rejecting with 403. (Hash mismatch exits
            // 409; transaction rolls back on connection close.)
            if ($idempotencyKey !== null) {
                $record = Idempotency::findRecord($pdo, 'drawer_expense', $idempotencyKey, $idempotencyHash);
                if ($record !== null) {
                    Database::rollBack();
                    Idempotency::replayRecord($record, 'Petty cash expense already recorded. Returning the original expense.');
                }
            }
            Policy::assertCashierDailyCashExpense($pdo, $session, $amount);
            $idempotencyRecordId = $idempotencyKey !== null
                ? Idempotency::claim($pdo, 'drawer_expense', $idempotencyKey, $idempotencyHash, (int)$session['userId'])
                : null;
            // Lock and verify ownership inside the transaction so the
            // shift cannot be closed/swapped between check and insert.
            // Another cashier's shift, another branch's shift (non-admin)
            // and a closed shift are all the same 404.
            $shiftStmt = $pdo->prepare(
                'SELECT id, branch_id, cashier_id, status FROM cash_drawer_shifts WHERE id = ? FOR UPDATE'
            );
            $shiftStmt->execute([$shiftId]);
            $shift = $shiftStmt->fetch(PDO::FETCH_ASSOC);
            if (!$shift || $shift['status'] !== 'OPEN'
                || (int)$shift['cashier_id'] !== (int)$session['userId']
                || (!self::isAdmin($session) && (int)$shift['branch_id'] !== (int)$session['branchId'])) {
                Database::rollBack();
                Response::error('Active shift not found.', 404);
                return;
            }
            $shiftBranchId = (int)$shift['branch_id'];

            $ins = $pdo->prepare("
                INSERT INTO drawer_expenses (
                    shift_id, branch_id, cashier_id, cashier_name, category, amount, note, paid_to
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $ins->execute([
                $shiftId, $shiftBranchId, $session['userId'], $session['name'],
                $category, $amount, $note, $paidTo
            ]);
            $expenseId = (int)$pdo->lastInsertId();

            // Update drawer shift running total
            $pdo->prepare("
                UPDATE cash_drawer_shifts SET drawer_expenses_amount = drawer_expenses_amount + ? WHERE id = ?
            ")->execute([$amount, $shiftId]);

            // Also mirror into main expenses table so financial reports
            // capture it. F-21: record the exact drawer row id when
            // migration 024's column exists, so deleting this expense
            // removes exactly this drawer entry.
            if (self::hasDrawerLinkColumn($pdo)) {
                $pdo->prepare("
                    INSERT INTO expenses (title, category, amount, expense_date, payment_method, description, recorded_by, branch_id, drawer_expense_id)
                    VALUES (?, ?, ?, NOW(), 'Cash', ?, ?, ?, ?)
                ")->execute([
                    "Petty Cash: {$note}", $category, $amount, "From Drawer Shift #{$shiftId} (Paid to: " . ($paidTo ?: 'N/A') . ")", $session['userId'], $shiftBranchId, $expenseId
                ]);
            } else {
                $pdo->prepare("
                    INSERT INTO expenses (title, category, amount, expense_date, payment_method, description, recorded_by, branch_id)
                    VALUES (?, ?, ?, NOW(), 'Cash', ?, ?, ?)
                ")->execute([
                    "Petty Cash: {$note}", $category, $amount, "From Drawer Shift #{$shiftId} (Paid to: " . ($paidTo ?: 'N/A') . ")", $session['userId'], $shiftBranchId
                ]);
            }

            Auth::logAudit(
                $session['userId'],
                'DRAWER_EXPENSE',
                'CashDrawer',
                $expenseId,
                "Paid out Rs. " . number_format($amount, 2) . " from drawer ({$category}: {$note})",
                $request->getClientIp()
            );

            $expensePayload = [
                'expense_id' => $expenseId,
                'shift_id'   => $shiftId,
                'amount'     => $amount,
            ];
            if ($idempotencyRecordId !== null) {
                Idempotency::complete($pdo, $idempotencyRecordId, 'drawer_expense', $expenseId, $expensePayload);
            }
            Database::commit();

            $expensePayload['idempotent_replay'] = false;
            Response::success($expensePayload, 'Petty cash expense recorded successfully', 201);
        } catch (\Throwable $e) {
            Database::rollBack();
            if ($idempotencyKey !== null && Idempotency::isUniqueViolation($e)) {
                $record = Idempotency::findRecord($pdo, 'drawer_expense', $idempotencyKey, $idempotencyHash);
                if ($record !== null) {
                    Idempotency::replayRecord($record, 'Petty cash expense already recorded. Returning the original expense.');
                }
            }
            error_log("Failed to record drawer expense: " . $e->getMessage());
            Response::error('Unable to record drawer expense. Please try again.', 500);
        }
    }

    /**
     * POST /api/cash-drawer/close (Close Shift & Generate Z-Report)
     */
    public function close(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        self::writeBranch($session, $request->body('branch_id'));
        $shiftId = (int)$request->body('shift_id', 0);
        $actualClosingCashRaw = $request->body('actual_closing_cash');
        if ($actualClosingCashRaw === null
            || (is_string($actualClosingCashRaw) && trim($actualClosingCashRaw) === '')
            || !is_numeric($actualClosingCashRaw)
            || (float)$actualClosingCashRaw < 0) {
            Response::error('Actual closing cash is required and must be zero or more.', 422);
            return;
        }
        $actualClosingCash = (float)$actualClosingCashRaw;
        $closingNotes = trim((string)$request->body('closing_notes', ''));

        $pdo = Database::getConnection();

        if ($shiftId <= 0) {
            // Own OPEN shift; a non-admin's must also be in the session
            // branch (an ADMIN may close their own shift in any branch).
            if (self::isAdmin($session)) {
                $shiftQuery = $pdo->prepare("
                    SELECT id FROM cash_drawer_shifts
                    WHERE status = 'OPEN' AND cashier_id = ?
                    ORDER BY id DESC LIMIT 1
                ");
                $shiftQuery->execute([$session['userId']]);
            } else {
                $shiftQuery = $pdo->prepare("
                    SELECT id FROM cash_drawer_shifts
                    WHERE status = 'OPEN' AND cashier_id = ? AND branch_id = ?
                    ORDER BY id DESC LIMIT 1
                ");
                $shiftQuery->execute([$session['userId'], $session['branchId']]);
            }
            $shiftId = (int)$shiftQuery->fetchColumn();
        }

        Database::beginTransaction();

        try {
            // Lock the shift row before aggregating. A cash khata payment
            // locks the same row, so payment and close cannot interleave:
            // either the payment commits first and is included below, or
            // close commits first and the payment then sees CLOSED.
            $stmt = $pdo->prepare("SELECT * FROM cash_drawer_shifts WHERE id = ? FOR UPDATE");
            $stmt->execute([$shiftId]);
            $shift = $stmt->fetch(PDO::FETCH_ASSOC);

            // Only the shift's own cashier may close it (ADMIN included);
            // another cashier's / another branch's shift is a plain 404.
            if (!$shift || $shift['status'] !== 'OPEN'
                || (int)$shift['cashier_id'] !== (int)$session['userId']
                || (!self::isAdmin($session) && (int)$shift['branch_id'] !== (int)$session['branchId'])) {
                Database::rollBack();
                Response::error('Active shift not found or already closed.', 404);
                return;
            }

            $metrics = self::drawerCashMetrics($pdo, $shiftId);
            $finalCashSales = $metrics['cash_sales_amount'];
            $finalOtherSales = $metrics['other_sales_amount'];
            $finalRefunds = $metrics['cash_refunds_amount'];
            $finalExpenses = $metrics['drawer_expenses_amount'];

            $opening = (float)$shift['opening_balance'];
            $expectedCash = self::expectedCash($opening, $metrics);
            $difference = round($actualClosingCash - $expectedCash, 2);

            $update = $pdo->prepare("
                UPDATE cash_drawer_shifts SET
                    closed_at = NOW(),
                    status = 'CLOSED',
                    cash_sales_amount = ?,
                    other_sales_amount = ?,
                    total_sales_amount = ?,
                    cash_refunds_amount = ?,
                    drawer_expenses_amount = ?,
                    expected_closing_cash = ?,
                    actual_closing_cash = ?,
                    cash_difference = ?,
                    closing_notes = ?
                WHERE id = ?
            ");

            $update->execute([
                $finalCashSales, $finalOtherSales, $finalCashSales + $finalOtherSales,
                $finalRefunds, $finalExpenses, $expectedCash, $actualClosingCash,
                $difference, $closingNotes ?: null, $shiftId
            ]);

            Auth::logAudit(
                $session['userId'],
                'CLOSE_DRAWER_SHIFT',
                'CashDrawer',
                $shiftId,
                "Closed shift {$shift['shift_code']} (Expected: Rs. {$expectedCash}, Actual: Rs. {$actualClosingCash}, Diff: Rs. {$difference})",
                $request->getClientIp()
            );

            Database::commit();

            Response::success(array_merge(
                self::branchMeta($pdo, (int)$shift['branch_id']),
                [
                'shift_id'              => $shiftId,
                'shift_code'            => $shift['shift_code'],
                'opening_balance'       => $opening,
                'cash_sales_amount'     => $finalCashSales,
                'other_sales_amount'    => $finalOtherSales,
                'total_sales'           => $finalCashSales + $finalOtherSales,
                'cash_refunds_amount'   => $finalRefunds,
                'drawer_expenses_amount'=> $finalExpenses,
                'customer_cash_payments_amount' => $metrics['customer_cash_payments_amount'],
                'reversal_cash_out_amount' => $metrics['reversal_cash_out_amount'],
                'supplier_cash_payments_amount' => $metrics['supplier_cash_payments_amount'],
                'supplier_reversal_cash_in_amount' => $metrics['supplier_reversal_cash_in_amount'],
                'settlement_allocations_on_cash_sales_amount' => $metrics['settlement_allocations_on_cash_sales_amount'],
                'paint_card_cash_out_amount' => $metrics['paint_card_cash_out_amount'],
                'paint_card_claim_cash_in_amount' => $metrics['paint_card_claim_cash_in_amount'],
                'paint_card_reversal_cash_out_amount' => $metrics['paint_card_reversal_cash_out_amount'],
                'hawala_cash_out_amount' => $metrics['hawala_cash_out_amount'],
                'hawala_client_cash_in_amount' => $metrics['hawala_client_cash_in_amount'],
                'hawala_reversal_cash_out_amount' => $metrics['hawala_reversal_cash_out_amount'],
                'loading_fee_cash_out_amount' => $metrics['loading_fee_cash_out_amount'],
                'general_udhaar_cash_out_amount' => $metrics['general_udhaar_cash_out_amount'],
                'general_udhaar_cash_in_amount' => $metrics['general_udhaar_cash_in_amount'],
                'expected_closing_cash' => $expectedCash,
                'actual_closing_cash'   => $actualClosingCash,
                'cash_difference'       => $difference,
                ]
            ), "Shift {$shift['shift_code']} closed successfully. Z-Report generated!");
        } catch (\Throwable $e) {
            Database::rollBack();
            error_log("Failed to close cash drawer: " . $e->getMessage());
            Response::error('Unable to close cash drawer. Please check values and try again.', 500);
        }
    }

    // BIZ-13: the drawer formula lives in DrawerCashHelper so the
    // Z-report and Zakat cash-in-hand share one canonical metric.
    private static function drawerCashMetrics(PDO $pdo, int $shiftId): array
    {
        return DrawerCashHelper::metrics($pdo, $shiftId);
    }

    private static function expectedCash(float $openingFloat, array $metrics): float
    {
        return DrawerCashHelper::expectedCash($openingFloat, $metrics);
    }

    /**
     * GET /api/cash-drawer/shifts (Past Shifts History)
     */
    public function shifts(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        // Cashier: own shifts in the session branch only (a mismatched or
        // 'all' branch_id is 403). ADMIN: all branches, optional filter.
        $branchScope = self::readBranchScope($session, $request->query('branch_id'), true);
        $dateFrom = $request->query('date_from');
        $dateTo = $request->query('date_to');

        $pdo = Database::getConnection();

        $query = "
            SELECT 
                cds.*,
                b.name as branch_name,
                b.code as branch_code,
                u.name as cashier_name
            FROM cash_drawer_shifts cds
            LEFT JOIN branches b ON cds.branch_id = b.id
            LEFT JOIN users u ON cds.cashier_id = u.id
            WHERE 1=1
        ";

        $bindings = [];

        if ($branchScope !== null) {
            $query .= " AND cds.branch_id = :b_id";
            $bindings[':b_id'] = $branchScope;
        }

        if (!self::isAdmin($session)) {
            $query .= " AND cds.cashier_id = :cashier_id";
            $bindings[':cashier_id'] = (int)$session['userId'];
        }

        if ($dateFrom) {
            $query .= " AND DATE(cds.opened_at) >= :d_from";
            $bindings[':d_from'] = $dateFrom;
        }

        if ($dateTo) {
            $query .= " AND DATE(cds.opened_at) <= :d_to";
            $bindings[':d_to'] = $dateTo;
        }

        $query .= " ORDER BY cds.opened_at DESC, cds.id DESC LIMIT 100";

        $stmt = $pdo->prepare($query);
        $stmt->execute($bindings);
        $shifts = $stmt->fetchAll(PDO::FETCH_ASSOC);

        Response::success($shifts);
    }

    /**
     * GET /api/cash-drawer/shifts/{id} — single shift detail for Z-report reprint.
     * ADMIN or the shift's own cashier only.
     */
    public function shiftDetail(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $id = (int)($params['id'] ?? 0);
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("
            SELECT cds.*, b.name as branch_name, b.code as branch_code, u.name as cashier_name
            FROM cash_drawer_shifts cds
            LEFT JOIN branches b ON cds.branch_id = b.id
            LEFT JOIN users u ON cds.cashier_id = u.id
            WHERE cds.id = ?
        ");
        $stmt->execute([$id]);
        $shift = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$shift) {
            Response::error('Shift not found.', 404);
            return;
        }
        if (!self::isAdmin($session)
            && ((int)$shift['cashier_id'] !== (int)$session['userId']
                || (int)$shift['branch_id'] !== (int)$session['branchId'])) {
            Response::error('Shift not found.', 404);
            return;
        }
        $metrics = self::drawerCashMetrics($pdo, $id);
        // M-12: every expected-cash term is returned so the
        // Z-report slip arithmetic reconciles exactly.
        foreach (['customer_cash_payments_amount', 'reversal_cash_out_amount',
                  'supplier_cash_payments_amount', 'supplier_reversal_cash_in_amount',
                  'settlement_allocations_on_cash_sales_amount',
                  'paint_card_cash_out_amount', 'paint_card_claim_cash_in_amount',
                  'paint_card_reversal_cash_out_amount', 'hawala_cash_out_amount',
                  'hawala_client_cash_in_amount', 'hawala_reversal_cash_out_amount',
                  'loading_fee_cash_out_amount', 'general_udhaar_cash_out_amount',
                  'general_udhaar_cash_in_amount'] as $term) {
            $shift[$term] = $metrics[$term];
        }
        if (($shift['status'] ?? '') === 'CLOSED') {
            // M-13: a closed shift returns its stored snapshot —
            // expected/actual/difference and the stored sales/
            // refund/expense totals as closed, never recomputed
            // from later entries. List and detail agree.
            foreach (['opening_balance', 'cash_sales_amount', 'other_sales_amount',
                      'total_sales_amount', 'cash_refunds_amount',
                      'drawer_expenses_amount', 'expected_closing_cash',
                      'actual_closing_cash', 'cash_difference'] as $field) {
                $shift[$field] = $shift[$field] !== null ? (float)$shift[$field] : null;
            }
        } else {
            $shift['cash_sales_amount'] = $metrics['cash_sales_amount'];
            $shift['other_sales_amount'] = $metrics['other_sales_amount'];
            $shift['total_sales_amount'] = $metrics['cash_sales_amount'] + $metrics['other_sales_amount'];
            $shift['cash_refunds_amount'] = $metrics['cash_refunds_amount'];
            $shift['drawer_expenses_amount'] = $metrics['drawer_expenses_amount'];
            $shift['expected_closing_cash'] = self::expectedCash((float)$shift['opening_balance'], $metrics);
        }
        $expStmt = $pdo->prepare("SELECT * FROM drawer_expenses WHERE shift_id = ? ORDER BY id DESC LIMIT 50");
        $expStmt->execute([$id]);
        $shift['expenses_list'] = $expStmt->fetchAll(PDO::FETCH_ASSOC);
        $settings = [];
        try {
            // Batch 2 (audit item 26): a cashier reprinting a Z-report
            // gets the same masked settings subset as GET /api/settings,
            // never the full settings table.
            $allowed = ['store_name','currency','invoice_prefix','tax_rate','default_discount','invoice_footer','address','phone','phone_primary','phone_secondary','allow_negative_stock'];
            foreach ($pdo->query("SELECT `key`, `value` FROM settings")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!self::isAdmin($session) && !in_array($row['key'], $allowed, true)) {
                    continue;
                }
                $settings[$row['key']] = $row['value'];
            }
        } catch (\Throwable $e) {
            $settings = [];
        }
        Response::success(['shift' => $shift, 'settings' => $settings]);
    }
}
