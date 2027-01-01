<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Idempotency;
use App\Core\InputValidation;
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

    /** BIZ-20: recorded ADMIN drawer-bypass reason column (035). */
    private static function hasDrawerBypassColumn(PDO $pdo): bool
    {
        static $exists = null;
        if ($exists === null) {
            try {
                $exists = (bool)$pdo->query(
                    "SHOW COLUMNS FROM expenses LIKE 'drawer_bypass_reason'"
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
            // BE-12/B-07: '1abc' must not silently mean branch 1,
            // and 0/huge digit strings are 422, not an empty list.
            [$branchOk, $branchFilterId] = InputValidation::branchId($branchFilter);
            if (!$branchOk) {
                Response::error('branch_id must be a valid branch.', 422);
                return;
            }
            $where .= " AND e.branch_id = :branch_scope";
            $bindings[':branch_scope'] = $branchFilterId;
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

        // M-10: payment_method filter in the one shared WHERE,
        // so list, summary KPI and the VOID reversal leg (which
        // reuses $where with voided_at dates) all agree. Known
        // aliases canonicalize like store() ('bank' -> 'Bank
        // Transfer'); an unknown value matches literally
        // (case-insensitive) so legacy stored methods stay
        // filterable instead of erroring or matching everything.
        $paymentMethodRaw = $request->query('payment_method');
        if (is_scalar($paymentMethodRaw) && trim((string)$paymentMethodRaw) !== ''
            && trim((string)$paymentMethodRaw) !== 'all') {
            $where .= " AND e.payment_method = :payment_method COLLATE utf8mb4_unicode_ci";
            $bindings[':payment_method'] = self::canonicalMethod(trim((string)$paymentMethodRaw))
                ?? trim((string)$paymentMethodRaw);
        }

        // R-12: invalid/reversed date filters are a visible 422,
        // never a silently empty list + zero summary.
        foreach (['date_from' => $dateFrom, 'date_to' => $dateTo] as $field => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $parsed = is_string($value)
                ? \DateTimeImmutable::createFromFormat('!Y-m-d', trim($value))
                : false;
            if ($parsed === false || $parsed->format('Y-m-d') !== trim((string)$value)) {
                Response::error("{$field} must be a valid YYYY-MM-DD date.", 422);
                return;
            }
        }
        if (is_string($dateFrom) && is_string($dateTo)
            && $dateFrom !== '' && $dateTo !== '' && trim($dateFrom) > trim($dateTo)) {
            Response::error('date_from cannot be after date_to.', 422);
            return;
        }
        if ($dateFrom) {
            $where .= " AND DATE(e.expense_date) >= :d_from";
            $bindings[':d_from'] = trim((string)$dateFrom);
        }

        if ($dateTo) {
            $where .= " AND DATE(e.expense_date) <= :d_to";
            $bindings[':d_to'] = trim((string)$dateTo);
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
        // search/category/date/branch filters all apply. M-17: a
        // VOID expense counts on its expense_date and reverses on
        // its voided_at date, so the KPI is the signed sum: listed
        // rows in full, minus voids dated inside the same filter
        // window (date filters apply to voided_at for the reversal
        // leg; other filters identical).
        $sumStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(e.amount), 0) as total_expenses, COUNT(*) as count
             FROM expenses e" . $where
        );
        $sumStmt->execute($bindings);
        $summary = $sumStmt->fetch(PDO::FETCH_ASSOC);
        if (Policy::expensesHaveStatus($pdo)) {
            $voidWhere = str_replace(
                ['DATE(e.expense_date) >= :d_from', 'DATE(e.expense_date) <= :d_to'],
                ['DATE(e.voided_at) >= :d_from', 'DATE(e.voided_at) <= :d_to'],
                $where
            );
            $voidStmt = $pdo->prepare(
                "SELECT COALESCE(SUM(e.amount), 0) FROM expenses e"
                . $voidWhere . " AND e.status = 'VOID'"
            );
            $voidStmt->execute($bindings);
            $summary['total_expenses'] = round(
                (float)$summary['total_expenses'] - (float)$voidStmt->fetchColumn(), 2
            );
        }
        $summary['total_expenses'] = (float)$summary['total_expenses'];
        $summary['count'] = (int)$summary['count'];
        // R-12: label the signed basis so the KPI is never read
        // as the plain sum of the listed rows (VOID rows list at
        // full amount but reverse on their voided_at date).
        $summary['basis'] = 'SIGNED_EXPENSE_DATE_WITH_VOID_REVERSAL_ON_VOIDED_DATE';
        $summary['basis_note'] = 'Net recorded expenses for the filters: each expense counts on its expense date; a VOID expense reverses on the date it was voided, so this total can differ from the sum of the rows listed.';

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
        $session = Auth::requireAuth($request);
        $pdo = Database::getConnection();

        // BE-12: category names were DISTINCT across ALL branches, so
        // a cashier saw (and could pick) other branches' categories.
        // Cashier = own branch only; ADMIN = all, or ?branch_id= to
        // scope like the expense list. Legacy NULL-branch rows stay
        // visible to ADMIN-unscoped only.
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';
        $branchFilter = $request->query('branch_id');
        $scopeBranch = null;
        if (!$isAdmin) {
            $scopeBranch = (int)$session['branchId'];
        } elseif ($branchFilter !== null && $branchFilter !== '' && $branchFilter !== 'all') {
            [$branchOk, $scopeBranch] = InputValidation::branchId($branchFilter);
            if (!$branchOk) {
                Response::error('branch_id must be a valid branch.', 422);
                return;
            }
        }
        $scopeSql = $scopeBranch !== null ? ' AND branch_id = ?' : '';
        $stmt = $pdo->prepare("
            SELECT DISTINCT category FROM expenses WHERE category IS NOT NULL AND category != ''{$scopeSql}
            UNION
            SELECT DISTINCT category FROM drawer_expenses WHERE category IS NOT NULL AND category != ''{$scopeSql}
            ORDER BY category ASC
            LIMIT 500
        ");
        $stmt->execute($scopeBranch !== null ? [$scopeBranch, $scopeBranch] : []);
        $cats = $stmt->fetchAll(PDO::FETCH_COLUMN);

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
     *   same way when one exists. BIZ-20: with no open shift (or a
     *   backdated date, which can never touch today's drawer) an
     *   ADMIN cash expense is no longer a silent bypass — it needs
     *   an explicit drawer_bypass_reason, recorded on the expense
     *   (migration 035 column when present, plus description and
     *   audit log), or it is refused with 409. Idempotency-Key is
     *   required above (both expense screens already send one).
     * - Non-cash expenses never touch the drawer.
     */
    public function store(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';
        $idempotencyKey = Idempotency::requireKey($request, 'record an expense');
        $idempotencyHash = Idempotency::requestHash(
            ['scope' => 'expense', 'user_id' => (int)$session['userId'], 'branch_id' => (int)$session['branchId']],
            $request->body()
        );
        $pdo = Database::getConnection();
        if ($idempotencyKey !== null) {
            self::replayExpense($pdo, $idempotencyKey, $session, $idempotencyHash);
        }

        // BE-12 strict input: (float)'100abc' used to record Rs. 100,
        // (string) on an array became the literal "Array", and
        // '100.999' silently rounded. Reject non-scalar text,
        // non-numeric/boolean amounts and >2dp money with 422.
        $titleRaw = $request->stringBody('title', '');
        $categoryRaw = $request->stringBody('category', 'Miscellaneous');
        $descriptionRaw = $request->stringBody('description', '');
        if ($titleRaw === null || $categoryRaw === null || $descriptionRaw === null) {
            Response::error('Title, category and description must be text.', 422);
            return;
        }
        $title = trim($titleRaw);
        $category = trim($categoryRaw) ?: 'Miscellaneous';
        $description = trim($descriptionRaw) ?: null;
        $amountRaw = $request->body('amount', 0);
        $amount = null;
        if (is_int($amountRaw) || is_float($amountRaw)) {
            $amount = is_finite((float)$amountRaw) ? (float)$amountRaw : null;
        } elseif (is_string($amountRaw) && preg_match('/^\d+(\.\d{1,2})?$/', trim($amountRaw))) {
            $amount = (float)trim($amountRaw);
        }
        if ($amount !== null && (!is_finite($amount)
            || abs($amount - round($amount, 2)) > 0.000001
            || $amount > 999999999999.99)) {
            $amount = null; // >2dp, non-finite, or beyond DECIMAL(14,2)
        }
        $paymentMethod = self::canonicalMethod($request->body('payment_method', 'Cash'));
        $rawBypassReason = $request->body('drawer_bypass_reason');
        if ($rawBypassReason !== null && !is_string($rawBypassReason)) {
            Response::error('drawer_bypass_reason must be text.', 422);
            return;
        }
        $drawerBypassReason = trim((string)($rawBypassReason ?? '')) ?: null;
        if ($drawerBypassReason !== null && mb_strlen($drawerBypassReason) > 255) {
            Response::error('drawer_bypass_reason must be at most 255 characters.', 422);
            return;
        }

        if ($title === '' || $amount === null || $amount <= 0) {
            Response::error('Title and a valid positive amount are required.', 422);
            return;
        }
        $amount = round($amount, 2);
        // R-12: character length, not bytes — Urdu titles are
        // 2 bytes/char and were rejected at half the limit.
        if (mb_strlen($title) > 255 || mb_strlen($category) > 100
            || ($description !== null && mb_strlen($description) > 5000)) {
            Response::error('Expense title, category or description is too long.', 422);
            return;
        }
        if ($paymentMethod === null) {
            Response::error('Payment method must be Cash, Card, Bank Transfer, EasyPaisa/JazzCash, or Cheque.', 422);
            return;
        }
        // Cashier expense cap Rs. 5,000/entry, every payment method
        // (owner decision major 1; M-17 extended it beyond Cash).
        Policy::assertCashierCashExpense($session, $amount);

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
        // B-07: strict branch_id (bool/array used to cast to 1).
        [$branchOk, $requestedBranchId] = InputValidation::branchId($request->body('branch_id'));
        if (!$branchOk) {
            Response::error('branch_id must be a valid branch number.', 422);
            return;
        }
        if ($requestedBranchId !== null && $requestedBranchId !== $branchId) {
            Response::error('Expense branch must be your session branch. Switch branch first.', 422);
            return;
        }

        $isCash = $paymentMethod === 'Cash';
        $linkDrawer = $isCash && $expenseDay === $today;
        // BIZ-20: a backdated ADMIN cash expense cannot come out of
        // today's drawer; recording it is an explicit bypass.
        if ($isCash && $isAdmin && $expenseDay !== $today && $drawerBypassReason === null) {
            Response::error('A backdated cash expense does not come out of today\'s drawer. Give a drawer_bypass_reason (why this cash did not come from a drawer shift), or record it as a non-cash payment.', 409);
            return;
        }

        $usedBypassReason = null;
        Database::beginTransaction();
        try {
            // Daily cashier expense cap Rs. 10,000 across all payment
            // methods (Task 1 + M-17): locks the user row first,
            // before the shift lock, so both expense screens
            // serialize on the same lock order.
            if (!$isAdmin) {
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
                // BIZ-20: ADMIN with no open shift must say why this
                // cash is not drawer money; no silent bypass.
                if ($shiftId === null && $isAdmin && $drawerBypassReason === null) {
                    Database::rollBack();
                    Response::error('No open cash drawer shift found. Open a shift so this cash expense comes out of the drawer, or give a drawer_bypass_reason (why this cash did not come from a drawer shift).', 409);
                    return;
                }
            }

            // A bypass is only "used" when no drawer shift took the
            // cash; a reason sent alongside a linked shift is dropped.
            $usedBypassReason = ($isCash && $shiftId === null) ? $drawerBypassReason : null;
            if ($usedBypassReason !== null) {
                $description = trim(($description ?? '') . " [Drawer bypass: {$usedBypassReason}]");
            }
            if ($usedBypassReason !== null && self::hasDrawerBypassColumn($pdo)) {
                $stmt = $pdo->prepare("
                    INSERT INTO expenses (title, category, amount, expense_date, payment_method, description, recorded_by, branch_id, idempotency_key, idempotency_request_hash, drawer_bypass_reason)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([$title, $category, $amount, $expenseDate, $paymentMethod, $description, $session['userId'], $branchId, $idempotencyKey, $idempotencyKey !== null ? $idempotencyHash : null, $usedBypassReason]);
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO expenses (title, category, amount, expense_date, payment_method, description, recorded_by, branch_id, idempotency_key, idempotency_request_hash)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([$title, $category, $amount, $expenseDate, $paymentMethod, $description, $session['userId'], $branchId, $idempotencyKey, $idempotencyKey !== null ? $idempotencyHash : null]);
            }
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

            Auth::logAudit($session['userId'], 'CREATE_EXPENSE', 'Expenses', $id, "Recorded expense: {$title} (Rs. " . number_format($amount, 2) . ", {$paymentMethod}" . ($shiftId !== null ? ", drawer shift #{$shiftId}" : '') . ($usedBypassReason !== null ? ", drawer bypass: {$usedBypassReason}" : '') . ")", $request->getClientIp());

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
            'drawer_bypass' => $usedBypassReason !== null,
            'drawer_bypass_reason' => $usedBypassReason,
        ], 'Expense recorded successfully', 201);
    }

    /**
     * DELETE /api/expenses/{id} (ADMIN only) — M-17 reversal.
     *
     * The expense is VOIDED, never hard-deleted (migration 039:
     * status/voided_at/voided_by): it counts on its expense_date
     * and reverses on the void date in daily/P&L/dashboard, so
     * history is never restated. A cash expense mirrored into an
     * OPEN drawer shift removes the drawer entry and restores the
     * shift total in the same transaction (cash is back today);
     * a closed shift refuses (409), a closed Z-report is never
     * rewritten. The mirror is found by the exact
     * drawer_expense_id link (migration 024); the old heuristic
     * match runs ONLY for rows created before migration 024 was
     * applied, so a post-024 bypass expense (no link by design)
     * can never delete an unrelated identical drawer entry.
     * Pre-039 databases keep the legacy hard delete (deploy order:
     * run migration 039 with this code).
     */
    public function destroy(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);
        $reason = trim((string)$request->body('reason', '')) ?: null;

        $pdo = Database::getConnection();
        $hasStatus = Policy::expensesHaveStatus($pdo);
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
            if ($hasStatus && ($expense['status'] ?? 'ACTIVE') === 'VOID') {
                Database::rollBack();
                Response::error('This expense is already void.', 409);
                return;
            }

            $drawerExpenseId = null;
            $shiftId = null;
            $isCash = strcasecmp((string)$expense['payment_method'], 'Cash') === 0;
            $mirror = null;
            if ($isCash && self::hasDrawerLinkColumn($pdo)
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
                $mirror = $linkStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            } elseif ($isCash && self::createdBeforeDrawerLink($pdo, (string)$expense['created_at'])) {
                // Pre-024 legacy mirror only (M-17).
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
                if (count($mirrors) > 1) {
                    Database::rollBack();
                    Response::error('Multiple identical drawer entries match this expense; void refused to avoid removing the wrong drawer entry. Reconcile the drawer entries manually first.', 409);
                    return;
                }
                $mirror = $mirrors[0] ?? null;
            }
            if ($mirror) {
                if ($mirror['shift_status'] !== 'OPEN') {
                    Database::rollBack();
                    Response::error('This cash expense belongs to a closed drawer shift; its Z-report cannot be rewritten. Record a correcting entry instead of voiding.', 409);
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

            if ($hasStatus) {
                $pdo->prepare(
                    "UPDATE expenses
                     SET status = 'VOID', voided_at = NOW(), voided_by = ?
                     WHERE id = ?"
                )->execute([(int)$session['userId'], $id]);
            } else {
                // Pre-039 fallback only; migration 039 ships with
                // this code and must run on deploy.
                $pdo->prepare("DELETE FROM expenses WHERE id = ?")->execute([$id]);
            }

            Auth::logAudit($session['userId'], 'VOID_EXPENSE', 'Expenses', $id, "Voided expense ID: {$id} ({$expense['title']}, Rs. " . number_format((float)$expense['amount'], 2) . ")" . ($reason !== null ? ": {$reason}" : '') . ($drawerExpenseId !== null ? "; drawer entry #{$drawerExpenseId} on shift #{$shiftId} removed" : ''), $request->getClientIp());

            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            error_log('Failed to void expense: ' . $e->getMessage());
            Response::error('Unable to void expense. Please try again.', 500);
            return;
        }

        Response::success([
            'id' => $id,
            'status' => 'VOID',
            'drawer_expense_id' => $drawerExpenseId,
            'shift_id' => $shiftId,
        ], 'Expense voided. It reverses on today in reports; the original day is unchanged.');
    }

    /**
     * M-17: true only when the expense row predates migration 024
     * (the drawer_expense_id link). Post-024 rows always carry the
     * exact link when mirrored, so the heuristic must never run
     * for them. Unknown applied_at (fresh install seeded with all
     * migrations) = not pre-024.
     */
    private static function createdBeforeDrawerLink(PDO $pdo, string $createdAt): bool
    {
        try {
            $stmt = $pdo->prepare(
                "SELECT applied_at FROM schema_migrations
                 WHERE migration LIKE '024\_%' ORDER BY id ASC LIMIT 1"
            );
            $stmt->execute();
            $appliedAt = $stmt->fetchColumn();
            if (!$appliedAt) {
                return false;
            }
            return strtotime($createdAt) < strtotime((string)$appliedAt);
        } catch (\Throwable $e) {
            return false;
        }
    }
}
