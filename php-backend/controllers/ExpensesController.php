<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use PDO;

class ExpensesController
{
    /**
     * Idempotency-Key header (migration 016: expenses.idempotency_key
     * VARCHAR(128) NULL UNIQUE). A body idempotency_key is also accepted
     * for parity with purchase payments; header/body mismatch is 422.
     * Returns the key or null; invalid keys abort with 422.
     */
    private static function idempotencyKey(Request $request): ?string
    {
        $headerKey = $request->header('idempotency-key');
        $bodyKey = $request->body('idempotency_key');
        if ($headerKey !== null && $bodyKey !== null
            && (!is_string($bodyKey) || trim($headerKey) !== trim($bodyKey))) {
            Response::error('Idempotency-Key header and idempotency_key field do not match.', 422);
        }
        $key = $headerKey ?? $bodyKey;
        if ($key === null) {
            return null;
        }
        if (!is_string($key) || trim($key) === '' || strlen(trim($key)) > 128) {
            Response::error('Idempotency-Key must be text of at most 128 characters.', 422);
        }
        return trim($key);
    }

    /** Replay response for an already-recorded expense key. */
    private static function replayExpense(PDO $pdo, string $key, array $session): bool
    {
        $stmt = $pdo->prepare(
            'SELECT id, title, amount, branch_id, recorded_by
             FROM expenses WHERE idempotency_key = ? LIMIT 1'
        );
        $stmt->execute([$key]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$existing) {
            return false;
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
            WHERE 1=1
        ";

        $bindings = [];

        // Branch scope: cashier only own branch; ADMIN all or ?branch_id=
        // filter (branch_id=unknown shows legacy NULL-branch rows).
        $branchFilter = $request->query('branch_id');
        if (!$isAdmin) {
            $query .= " AND e.branch_id = :branch_scope";
            $bindings[':branch_scope'] = (int)$session['branchId'];
        } elseif ($branchFilter === 'unknown') {
            $query .= " AND e.branch_id IS NULL";
        } elseif ($branchFilter !== null && $branchFilter !== '' && $branchFilter !== 'all') {
            $query .= " AND e.branch_id = :branch_scope";
            $bindings[':branch_scope'] = (int)$branchFilter;
        }

        if ($search !== '') {
            $query .= " AND (e.title LIKE :search_1 OR e.description LIKE :search_2)";
            $bindings[':search_1'] = "%{$search}%";
            $bindings[':search_2'] = "%{$search}%";
        }

        if ($category && $category !== 'all') {
            $query .= " AND e.category = :category";
            $bindings[':category'] = $category;
        }

        if ($dateFrom) {
            $query .= " AND DATE(e.expense_date) >= :d_from";
            $bindings[':d_from'] = $dateFrom;
        }

        if ($dateTo) {
            $query .= " AND DATE(e.expense_date) <= :d_to";
            $bindings[':d_to'] = $dateTo;
        }

        $query .= " ORDER BY e.expense_date DESC, e.id DESC LIMIT 100";

        $stmt = $pdo->prepare($query);
        $stmt->execute($bindings);
        $expenses = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($expenses as &$e) {
            $e['id'] = (int)$e['id'];
            $e['amount'] = (float)$e['amount'];
            $e['branch_id'] = $e['branch_id'] !== null ? (int)$e['branch_id'] : null;
        }

        // Summary calculation, same branch scope as the list.
        $sumQuery = "SELECT COALESCE(SUM(amount), 0) as total_expenses, COUNT(*) as count FROM expenses e WHERE 1=1";
        $sumBindings = [];
        if (!$isAdmin) {
            $sumQuery .= " AND e.branch_id = :branch_scope";
            $sumBindings[':branch_scope'] = (int)$session['branchId'];
        } elseif ($branchFilter === 'unknown') {
            $sumQuery .= " AND e.branch_id IS NULL";
        } elseif ($branchFilter !== null && $branchFilter !== '' && $branchFilter !== 'all') {
            $sumQuery .= " AND e.branch_id = :branch_scope";
            $sumBindings[':branch_scope'] = (int)$branchFilter;
        }
        $sumStmt = $pdo->prepare($sumQuery);
        $sumStmt->execute($sumBindings);
        $summary = $sumStmt->fetch(PDO::FETCH_ASSOC);
        $summary['total_expenses'] = (float)$summary['total_expenses'];
        $summary['count'] = (int)$summary['count'];

        Response::success($expenses, '', 200, ['summary' => $summary]);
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
     * POST /api/expenses
     */
    public function store(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $idempotencyKey = self::idempotencyKey($request);
        $pdo = Database::getConnection();
        if ($idempotencyKey !== null) {
            self::replayExpense($pdo, $idempotencyKey, $session);
        }

        $title = trim((string)$request->body('title', ''));
        $category = trim((string)$request->body('category', 'Miscellaneous'));
        $amount = (float)$request->body('amount', 0);
        $expenseDate = $request->body('expense_date') ?: date('Y-m-d H:i:s');
        $paymentMethod = trim((string)$request->body('payment_method', 'Cash'));
        $description = trim((string)$request->body('description', '')) ?: null;

        if ($title === '' || $amount <= 0) {
            Response::error('Title and a valid positive amount are required.', 400);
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

        try {
            $stmt = $pdo->prepare("
                INSERT INTO expenses (title, category, amount, expense_date, payment_method, description, recorded_by, branch_id, idempotency_key)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$title, $category, $amount, $expenseDate, $paymentMethod, $description, $session['userId'], $branchId, $idempotencyKey]);
        } catch (\PDOException $e) {
            // Lost a concurrent double-submit race on the unique key:
            // return the winner's expense instead of an error/duplicate.
            if ($idempotencyKey !== null
                && ((string)$e->getCode() === '23000' || str_contains($e->getMessage(), '1062'))) {
                self::replayExpense($pdo, $idempotencyKey, $session);
            }
            throw $e;
        }
        $id = (int)$pdo->lastInsertId();

        Auth::logAudit($session['userId'], 'CREATE_EXPENSE', 'Expenses', $id, "Recorded expense: {$title} (Rs. " . number_format($amount, 2) . ")", $request->getClientIp());

        Response::success(['id' => $id, 'title' => $title, 'amount' => $amount, 'branch_id' => $branchId], 'Expense recorded successfully', 201);
    }

    /**
     * DELETE /api/expenses/{id} (ADMIN only)
     */
    public function destroy(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);

        $pdo = Database::getConnection();
        $pdo->prepare("DELETE FROM expenses WHERE id = ?")->execute([$id]);

        Auth::logAudit($session['userId'], 'DELETE_EXPENSE', 'Expenses', $id, "Deleted expense ID: {$id}", $request->getClientIp());

        Response::success(null, 'Expense deleted successfully');
    }
}
