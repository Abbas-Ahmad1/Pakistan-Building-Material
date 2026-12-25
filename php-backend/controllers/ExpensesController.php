<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Idempotency;
use App\Core\Policy;
use App\Core\Request;
use App\Core\Response;
use App\Core\SearchHelper;
use PDO;

class ExpensesController
{
    /**
     * F-21: exact expense<->drawer link. The mirror heuristic
     * (branch+cashier+amount+category+note within 10s) can match
     * the wrong identical expense. When the
     * expenses.drawer_expense_id column exists (migration pending,
     * coordinator note) store() records the exact drawer row and
     * destroy() uses it; the heuristic remains only for legacy
     * rows / petty-cash mirrors created before the column.
     */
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

    /** Replay response for an already-recorded expense key. */
    private static function replayExpense(PDO $pdo, string $key, array $session, ?string $requestHash = null): bool
    {
        $stmt = $pdo->prepare(
            'SELECT id, title, amount, branch_id, recorded_by, idempotency_request_hash
             FROM expenses WHERE idempotency_key = ? LIMIT 1'
        );
        $stmt->execute([$key]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$existing) {
            return false;
        }
        // Replay exits below; never leave a transaction (or the user
        // row lock) open behind it. No-op outside a transaction.
        Database::rollBack();
        if ($requestHash !== null) {
            Idempotency::assertHashMatches($existing['idempotency_request_hash'] ?? null, $requestHash);
        }
        if ((int)($existing['recorded_by'] ?? 0) !== (int)$session['userId']) {
            Response::error('Idempotency-Key was already used for another expense.', 409);
        }
        Response::success([
            'id' => (int)$existing['id'],
            'title' => $existing['title'],
            'amount' => (float)$existing['amount'],
            'branch_id' => $existing['branch_id'] !== null ? (int)$existing['branch_id'] : null,
            'idempotent_replay' => true,
        ], 'Expense already recorded. Returning the original expense.', 200);
        return true; // unreachable: Response::success exits
    }

    /**
     * GET /api/expenses
     */
    public function index(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';

        $search = trim((string)$request->query('search', ''));
        $category = $request->query('category');
        $dateFrom = $request->query('date_from');
        $dateTo = $request->query('date_to');
        $limit = max(1, min(1000, (int)($request->query('limit', 100))));
        $offset = max(0, (int)($request->query('offset', 0)));

        $pdo = Database::getConnection();

        $query = "
            SELECT 
                e.*,
                u.name as recorded_by_name,
                b.name as branch_name,
                b.code as branch_code
            FROM expenses e
            LEFT JOIN users u ON e.recorded_by = u.id
            LEFT JOIN branches b ON e.branch_id = b.id
        ";

        // One WHERE for list AND summary KPI (major 14).
        $where = " WHERE 1=1";
        $bindings = [];

        // Branch scope: cashier only own branch; ADMIN all or ?branch_id=
        // filter (branch_id=unknown shows legacy NULL-branch rows).
        $branchFilter = $request->query('branch_id');
        if (!$isAdmin) {
            $where .= " AND e.branch_id = :branch_scope";
            $bindings[':branch_scope'] = (int)$session['branchId'];
        } elseif ($branchFilter === 'unknown') {
            $where .= " AND e.branch_id IS NULL";
        } elseif ($branchFilter !== null && $branchFilter !== '' && $branchFilter !== 'all') {
            $where .= " AND e.branch_id = :branch_scope";
            $bindings[':branch_scope'] = (int)$branchFilter;
        }

        if ($search !== '') {
            $where .= ' AND (' . SearchHelper::clause('e.title', ':search_1') . ' OR ' . SearchHelper::clause('e.description', ':search_2') . ')';
            $bindings[':search_1'] = SearchHelper::contains($search);
            $bindings[':search_2'] = SearchHelper::contains($search);
        }

        if ($category && $category !== 'all') {
            $where .= " AND e.category = :category";
            $bindings[':category'] = $category;
        }

        if ($dateFrom) {
            $where .= " AND DATE(e.expense_date) >= :d_from";
            $bindings[':d_from'] = $dateFrom;
        }

        if ($dateTo) {
            $where .= " AND DATE(e.expense_date) <= :d_to";
            $bindings[':d_to'] = $dateTo;
        }

        $query .= $where . " ORDER BY e.expense_date DESC, e.id DESC LIMIT :limit OFFSET :offset";

        $stmt = $pdo->prepare($query);
        foreach ($bindings as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $expenses = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($expenses as &$e) {
            $e['id'] = (int)$e['id'];
            $e['amount'] = (float)$e['amount'];
            $e['branch_id'] = $e['branch_id'] !== null ? (int)$e['branch_id'] : null;
        }

        // Summary KPI for the SAME filtered set as the list (major 14):
        // search/category/date/branch filters all apply.
        $sumStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(e.amount), 0) as total_expenses, COUNT(*) as count
             FROM expenses e" . $where
        );
        $sumStmt->execute($bindings);
        $summary = $sumStmt->fetch(PDO::FETCH_ASSOC);
        $summary['total_expenses'] = (float)$summary['total_expenses'];
        $summary['count'] = (int)$summary['count'];

        // `total` = filtered count (same WHERE as summary) for the
        // frontend X-of-Y / Load More pagination UI.
        Response::success($expenses, '', 200, [
            'summary' => $summary,
            'total' => $summary['count'],
            'limit' => $limit,
            'offset' => $offset,
        ]);
    }

    /**
     * GET /api/expenses/categories
     */
    public function categories(Request $request, array $params = []): void
    {
        Auth::requireAuth($request);
        $pdo = Database::getConnection();

        $cats = $pdo->query("
            SELECT DISTINCT category FROM expenses WHERE category IS NOT NULL AND category != ''
            UNION
            SELECT DISTINCT category FROM drawer_expenses WHERE category IS NOT NULL AND category != ''
            ORDER BY category ASC
        ")->fetchAll(PDO::FETCH_COLUMN);

        if (empty($cats)) {
            $cats = ['Electricity', 'Shop Rent', 'Salaries', 'Tea & Refreshments', 'Maintenance', 'Transportation', 'Labor/Mazdoori', 'Miscellaneous'];
        }

        Response::success($cats);
    }

    /**
     * Canonical expense payment method, or null when unknown
     * (Batch 2, audit item 27). Same accepted set as the khata
     * payment services; an unknown value like "cashh" is a 422
     * instead of silently bypassing the cash-drawer rules.
     */
    private static function canonicalMethod(mixed $raw): ?string
    {
        if (!is_string($raw) && !is_numeric($raw)) {
            return null;
        }
        $key = strtolower(trim((string)$raw));
        $methods = [
            'cash' => 'Cash',
            'card' => 'Card',
            'bank' => 'Bank Transfer',
            'bank transfer' => 'Bank Transfer',
            'bank_transfer' => 'Bank Transfer',
            'bank-transfer' => 'Bank Transfer',
            'cheque' => 'Cheque',
            'check' => 'Cheque',
            'easypaisa' => 'EasyPaisa/JazzCash',
            'jazzcash' => 'EasyPaisa/JazzCash',
            'easypaisa/jazzcash' => 'EasyPaisa/JazzCash',
            'easypaisa / jazzcash' => 'EasyPaisa/JazzCash',
        ];
        return $methods[$key] ?? null;
    }

    /**
     * POST /api/expenses
     *
     * Batch 2 (audit items 24 + 27):
     * - payment_method must be a known method (422 otherwise), stored
     *   in canonical casing so "cash"/"cashh" cannot dodge the rules.
     * - A cashier cannot backdate (or future-date) an expense: the
     *   expense date must be today. An ADMIN may backdate (rent paid
     *   yesterday recorded today) but not future-date.
     * - A CASH expense is drawer money: a cashier must have their
     *   own OPEN shift in the session branch, and the expense is
     *   mirrored into drawer_expenses + the shift total in the same
     *   transaction (the reverse of the petty-cash mirror), so the
     *   Z-report expected cash drops by the expense. An ADMIN cash
     *   expense dated today links to the admin's own OPEN shift the
     *   same way when one exists; with no open shift (or a backdated
     *   date) the admin expense is recorded without a drawer entry,
     *   as before — it did not come out of a live drawer.
     * - Non-cash expenses never touch the drawer.
     */
    public function store(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';
        $idempotencyKey = Idempotency::parseKey($request);
        $idempotencyHash = $idempotencyKey !== null
            ? Idempotency::requestHash(
                ['scope' => 'expense', 'user_id' => (int)$session['userId'], 'branch_id' => (int)$session['branchId']],
                $request->body()
            )
            : null;
        $pdo = Database::getConnection();
        if ($idempotencyKey !== null) {
            self::replayExpense($pdo, $idempotencyKey, $session, $idempotencyHash);
        }

        $title = trim((string)$request->body('title', ''));
        $category = trim((string)$request->body('category', 'Miscellaneous'));
        $amount = round((float)$request->body('amount', 0), 2);
        $paymentMethod = self::canonicalMethod($request->body('payment_method', 'Cash'));
        $description = trim((string)$request->body('description', '')) ?: null;

        if ($title === '' || $amount <= 0) {
            Response::error('Title and a valid positive amount are required.', 400);
            return;
        }
        if ($paymentMethod === null) {
            Response::error('Payment method must be Cash, Card, Bank Transfer, EasyPaisa/JazzCash, or Cheque.', 422);
            return;
        }
        // Cashier cash expense cap Rs. 5,000 (owner decision, major 1).
        if ($paymentMethod === 'Cash') {
            Policy::assertCashierCashExpense($session, $amount);
        }

        // Expense date: today by default; must be a real date, never
        // in the future, and a cashier may only record today's.
        // "Today" is shop-local: config/config.php sets the PHP
        // timezone (Asia/Karachi) and Database pins the MySQL session
        // to the same offset, so date() here, NOW() defaults and
        // DATE(expense_date) report filters all agree. Parsing is
        // strict (Batch 3): strtotime() silently rolled impossible
        // dates over (2026-02-31 -> March) and accepted relative
        // strings ('tomorrow', 'last monday').
        $rawDateValue = $request->body('expense_date');
        $rawDate = is_scalar($rawDateValue) ? trim((string)$rawDateValue) : '';
        if ($rawDateValue !== null && $rawDateValue !== '' && !is_scalar($rawDateValue)) {
            Response::error('expense_date must be a valid date.', 422);
            return;
        }
        $today = date('Y-m-d');
        if ($rawDate === '') {
            $expenseDate = date('Y-m-d H:i:s');
            $expenseDay = $today;
        } else {
            $parsedDate = null;
            foreach (['!Y-m-d', '!Y-m-d H:i:s', '!Y-m-d\TH:i:s', '!Y-m-d H:i', '!Y-m-d\TH:i'] as $format) {
                $candidate = \DateTimeImmutable::createFromFormat($format, $rawDate);
                if ($candidate !== false && $candidate->format(str_replace('!', '', $format)) === $rawDate) {
                    $parsedDate = $candidate;
                    break;
                }
            }
            if ($parsedDate === null) {
                Response::error('expense_date must be a valid date.', 422);
                return;
            }
            $expenseDay = $parsedDate->format('Y-m-d');
            // Normalize a bare date to that day's start; keep datetimes.
            $expenseDate = $parsedDate->format('Y-m-d H:i:s');
        }
        if ($expenseDay > $today) {
            Response::error('Expense date cannot be in the future.', 422);
            return;
        }
        if (!$isAdmin && $expenseDay !== $today) {
            Response::error('Cashier expense sirf aaj ki date par record ho sakta hai. Backdated expense ke liye ADMIN se kahein. (Cashiers can only record expenses dated today.)', 422);
            return;
        }

        // Branch is always the session branch; a conflicting body
        // branch_id is rejected, never silently honoured.
        $branchId = (int)$session['branchId'];
        $requestedBranch = $request->body('branch_id');
        if ($requestedBranch !== null && $requestedBranch !== '' && (int)$requestedBranch !== $branchId) {
            Response::error('Expense branch must be your session branch. Switch branch first.', 422);
            return;
        }

        $isCash = $paymentMethod === 'Cash';
        $linkDrawer = $isCash && $expenseDay === $today;

        Database::beginTransaction();
        try {
            // Daily cashier cash cap Rs. 10,000 (Task 1): locks the
            // user row first, before the shift lock, so both expense
            // screens serialize on the same lock order.
            if ($isCash && !$isAdmin) {
                Policy::lockCashierUserRow($pdo, $session);
                // Concurrent retry: the original may have committed
                // while we waited for the lock and filled the daily
                // cap. Replay it instead of rejecting with 403.
                if ($idempotencyKey !== null) {
                    self::replayExpense($pdo, $idempotencyKey, $session, $idempotencyHash);
                }
                Policy::assertCashierDailyCashExpense($pdo, $session, $amount);
            }
            $shiftId = null;
            $drawerExpenseId = null;
            if ($linkDrawer) {
                // Own OPEN shift in the session branch, locked so it
                // cannot be closed between check and insert.
                $shiftStmt = $pdo->prepare(
                    "SELECT id FROM cash_drawer_shifts
                     WHERE status = 'OPEN' AND cashier_id = ? AND branch_id = ?
                     ORDER BY id DESC LIMIT 1 FOR UPDATE"
                );
                $shiftStmt->execute([(int)$session['userId'], $branchId]);
                $shiftId = $shiftStmt->fetchColumn();
                $shiftId = $shiftId ? (int)$shiftId : null;
                if ($shiftId === null && !$isAdmin) {
                    Database::rollBack();
                    Response::error('Cash expense ke liye pehle apni cash drawer shift open karein. (Open your cash drawer shift before recording a cash expense.)', 409);
                    return;
                }
            }

            $stmt = $pdo->prepare("
                INSERT INTO expenses (title, category, amount, expense_date, payment_method, description, recorded_by, branch_id, idempotency_key, idempotency_request_hash)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$title, $category, $amount, $expenseDate, $paymentMethod, $description, $session['userId'], $branchId, $idempotencyKey, $idempotencyKey !== null ? $idempotencyHash : null]);
            $id = (int)$pdo->lastInsertId();

            if ($shiftId !== null) {
                // Mirror into the drawer so expected cash / Z-report
                // include this payout (note = expense title, which is
                // also how delete finds the mirror again).
                $pdo->prepare("
                    INSERT INTO drawer_expenses (
                        shift_id, branch_id, cashier_id, cashier_name, category, amount, note, paid_to
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, NULL)
                ")->execute([
                    $shiftId, $branchId, $session['userId'], $session['name'],
                    $category, $amount, $title,
                ]);
                $drawerExpenseId = (int)$pdo->lastInsertId();
                if (self::hasDrawerLinkColumn($pdo)) {
                    $pdo->prepare(
                        "UPDATE expenses SET drawer_expense_id = ? WHERE id = ?"
                    )->execute([$drawerExpenseId, $id]);
                }
                $pdo->prepare("
                    UPDATE cash_drawer_shifts
                    SET drawer_expenses_amount = drawer_expenses_amount + ?
                    WHERE id = ?
                ")->execute([$amount, $shiftId]);
            }

            Auth::logAudit($session['userId'], 'CREATE_EXPENSE', 'Expenses', $id, "Recorded expense: {$title} (Rs. " . number_format($amount, 2) . ", {$paymentMethod}" . ($shiftId !== null ? ", drawer shift #{$shiftId}" : '') . ")", $request->getClientIp());

            Database::commit();
        } catch (\PDOException $e) {
            Database::rollBack();
            // Lost a concurrent double-submit race on the unique key:
            // return the winner's expense instead of an error/duplicate.
            if ($idempotencyKey !== null
                && ((string)$e->getCode() === '23000' || str_contains($e->getMessage(), '1062'))) {
                self::replayExpense($pdo, $idempotencyKey, $session, $idempotencyHash);
            }
            throw $e;
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        Response::success([
            'id' => $id,
            'title' => $title,
            'amount' => $amount,
            'branch_id' => $branchId,
            'payment_method' => $paymentMethod,
            'shift_id' => $shiftId,
            'drawer_expense_id' => $drawerExpenseId,
        ], 'Expense recorded successfully', 201);
    }

    /**
     * DELETE /api/expenses/{id} (ADMIN only)
     *
     * Batch 2 (audit item 24): deleting a cash expense that was
     * mirrored into a drawer removes the drawer entry and restores
     * the shift total in the same transaction, so expected cash
     * stays consistent. There is no link column between the two
     * tables, so the mirror is matched on branch + cashier + amount
     * + category + note/title, created within a few seconds of the
     * expense (both directions of the mirror: expenses-first stores
     * note = title; petty-cash-first stores title = "Petty Cash:
     * {note}"). If that shift is already CLOSED, the delete is
     * refused (409): a closed Z-report is never rewritten — record
     * a correcting entry instead.
     */
    public function destroy(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);

        $pdo = Database::getConnection();
        Database::beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT * FROM expenses WHERE id = ? FOR UPDATE");
            $stmt->execute([$id]);
            $expense = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$expense) {
                Database::rollBack();
                Response::error('Expense not found.', 404);
                return;
            }

            $drawerExpenseId = null;
            $shiftId = null;
            if (strcasecmp((string)$expense['payment_method'], 'Cash') === 0
                && self::hasDrawerLinkColumn($pdo)
                && !empty($expense['drawer_expense_id'])) {
                // Exact link (F-21): no heuristic guessing.
                $linkStmt = $pdo->prepare(
                    "SELECT de.id, de.shift_id, cds.status AS shift_status
                     FROM drawer_expenses de
                     JOIN cash_drawer_shifts cds ON cds.id = de.shift_id
                     WHERE de.id = ?
                     FOR UPDATE"
                );
                $linkStmt->execute([(int)$expense['drawer_expense_id']]);
                $mirror = $linkStmt->fetch(PDO::FETCH_ASSOC);
                if ($mirror) {
                    if ($mirror['shift_status'] !== 'OPEN') {
                        Database::rollBack();
                        Response::error('This cash expense belongs to a closed drawer shift; its Z-report cannot be rewritten. Record a correcting entry instead of deleting.', 409);
                        return;
                    }
                    $drawerExpenseId = (int)$mirror['id'];
                    $shiftId = (int)$mirror['shift_id'];
                    $pdo->prepare("DELETE FROM drawer_expenses WHERE id = ?")
                        ->execute([$drawerExpenseId]);
                    $pdo->prepare(
                        "UPDATE cash_drawer_shifts
                         SET drawer_expenses_amount = GREATEST(0, drawer_expenses_amount - ?)
                         WHERE id = ?"
                    )->execute([$expense['amount'], $shiftId]);
                }
            } elseif (strcasecmp((string)$expense['payment_method'], 'Cash') === 0) {
                $title = (string)$expense['title'];
                $pettyNote = str_starts_with($title, 'Petty Cash: ')
                    ? substr($title, strlen('Petty Cash: ')) : null;
                $match = $pdo->prepare(
                    "SELECT de.id, de.shift_id, cds.status AS shift_status
                     FROM drawer_expenses de
                     JOIN cash_drawer_shifts cds ON cds.id = de.shift_id
                     WHERE de.branch_id <=> ?
                       AND de.cashier_id <=> ?
                       AND de.amount = ?
                       AND de.category = ?
                       AND (de.note = ? OR de.note = ?)
                       AND ABS(TIMESTAMPDIFF(SECOND, de.created_at, ?)) <= 10
                     ORDER BY ABS(TIMESTAMPDIFF(SECOND, de.created_at, ?)) ASC, de.id DESC
                     LIMIT 2
                     FOR UPDATE"
                );
                $match->execute([
                    $expense['branch_id'] !== null ? (int)$expense['branch_id'] : null,
                    $expense['recorded_by'] !== null ? (int)$expense['recorded_by'] : null,
                    $expense['amount'],
                    $expense['category'],
                    $title,
                    $pettyNote ?? $title,
                    $expense['created_at'],
                    $expense['created_at'],
                ]);
                $mirrors = $match->fetchAll(PDO::FETCH_ASSOC);
                // F-21 ambiguity guard: two identical drawer rows
                // match this expense (e.g. same amount/title seconds
                // apart, possibly on different shifts). Deleting a
                // guessed mirror could rewrite the wrong shift, so
                // refuse and let an ADMIN reconcile manually.
                if (count($mirrors) > 1) {
                    Database::rollBack();
                    Response::error('Multiple identical drawer entries match this expense; delete refused to avoid removing the wrong drawer entry. Reconcile the drawer entries manually first.', 409);
                    return;
                }
                $mirror = $mirrors[0] ?? null;
                if ($mirror) {
                    if ($mirror['shift_status'] !== 'OPEN') {
                        Database::rollBack();
                        Response::error('This cash expense belongs to a closed drawer shift; its Z-report cannot be rewritten. Record a correcting entry instead of deleting.', 409);
                        return;
                    }
                    $drawerExpenseId = (int)$mirror['id'];
                    $shiftId = (int)$mirror['shift_id'];
                    $pdo->prepare("DELETE FROM drawer_expenses WHERE id = ?")
                        ->execute([$drawerExpenseId]);
                    $pdo->prepare(
                        "UPDATE cash_drawer_shifts
                         SET drawer_expenses_amount = GREATEST(0, drawer_expenses_amount - ?)
                         WHERE id = ?"
                    )->execute([$expense['amount'], $shiftId]);
                }
            }

            $pdo->prepare("DELETE FROM expenses WHERE id = ?")->execute([$id]);

            Auth::logAudit($session['userId'], 'DELETE_EXPENSE', 'Expenses', $id, "Deleted expense ID: {$id} ({$expense['title']}, Rs. " . number_format((float)$expense['amount'], 2) . ")" . ($drawerExpenseId !== null ? "; drawer entry #{$drawerExpenseId} on shift #{$shiftId} removed" : ''), $request->getClientIp());

            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            error_log('Failed to delete expense: ' . $e->getMessage());
            Response::error('Unable to delete expense. Please try again.', 500);
            return;
        }

        Response::success([
            'id' => $id,
            'drawer_expense_id' => $drawerExpenseId,
            'shift_id' => $shiftId,
        ], 'Expense deleted successfully');
    }
}
