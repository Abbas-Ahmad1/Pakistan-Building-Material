<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Idempotency;
use App\Core\InputValidation;
use App\Core\Quantity;
use App\Core\Request;
use App\Core\Response;
use PDO;

class BranchesController
{
    /**
     * Parse an is_main flag sent as bool, 1/0 or 'true'/'false'.
     * Returns null when the value is none of those (caller rejects 422).
     */
    private static function parseIsMain(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 1 || $value === '1' || $value === 'true') {
            return true;
        }
        if ($value === 0 || $value === '0' || $value === 'false' || $value === '') {
            return false;
        }
        return null;
    }

    /**
     * GET /api/branches
     */
    public function index(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $pdo = Database::getConnection();

        if (($session['role'] ?? '') !== 'ADMIN') {
            $stmt = $pdo->prepare("SELECT id, name, code, status FROM branches WHERE id = ?");
            $stmt->execute([(int)$session['branchId']]);
            Response::success($stmt->fetchAll(PDO::FETCH_ASSOC));
            return;
        }

        $stmt = $pdo->query("
            SELECT
                b.id, b.name, b.code, b.address, b.phone, b.manager_name,
                b.is_main, b.status, b.created_at,
                (SELECT COUNT(*) FROM branch_stocks WHERE branch_id = b.id AND current_stock > 0) as active_sku_count,
                (SELECT COALESCE(SUM(current_stock), 0) FROM branch_stocks WHERE branch_id = b.id) as total_units_in_stock
            FROM branches b
            ORDER BY b.id ASC
        ");
        $branches = $stmt->fetchAll(PDO::FETCH_ASSOC);

        Response::success($branches);
    }

    /**
     * GET /api/branches/{id}
     */
    public function show(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $id = (int)($params['id'] ?? 0);
        if (($session['role'] ?? '') !== 'ADMIN' && $id !== (int)$session['branchId']) {
            Response::error('Branch not found.', 404);
            return;
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("SELECT id, name, code, address, phone, manager_name, is_main, status, created_at FROM branches WHERE id = ?");
        $stmt->execute([$id]);
        $branch = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$branch) {
            Response::error('Branch not found.', 404);
            return;
        }

        Response::success($branch);
    }

    /**
     * POST /api/branches (ADMIN only)
     */
    public function store(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        $name = trim((string)$request->stringBody('name', ''));
        $code = strtoupper(trim((string)$request->stringBody('code', '')));
        $phone = trim((string)$request->stringBody('phone', '')) ?: null;
        $address = trim((string)$request->stringBody('address', '')) ?: null;
        $managerName = trim((string)$request->stringBody('manager_name', '')) ?: null;
        $isMain = self::parseIsMain($request->body('is_main', 0));
        $status = $request->stringBody('status', 'ACTIVE');

        if ($name === '' || $code === '') {
            Response::error('Branch name and code are required.', 422);
            return;
        }
        if (strlen($name) > 150 || strlen($code) > 50
            || ($phone !== null && strlen($phone) > 50)
            || ($address !== null && strlen($address) > 1000)) {
            Response::error('Branch name, code, phone or address is too long.', 422);
            return;
        }
        if ($isMain === null) {
            Response::error('is_main must be true or false.', 422);
            return;
        }
        if ($managerName !== null && strlen($managerName) > 100) {
            Response::error('Manager name must be 100 characters or less.', 422);
            return;
        }
        if (!in_array($status, ['ACTIVE', 'INACTIVE'], true)) {
            Response::error('Status must be ACTIVE or INACTIVE.', 422);
            return;
        }
        if ($isMain && $status !== 'ACTIVE') {
            Response::error('Main branch must be ACTIVE.', 422);
            return;
        }

        $pdo = Database::getConnection();

        // Check code uniqueness
        $check = $pdo->prepare("SELECT id FROM branches WHERE code = ?");
        $check->execute([$code]);
        if ($check->fetch()) {
            Response::error('A branch with this code already exists.', 409);
            return;
        }

        Database::beginTransaction();

        try {
            // Lock every branch row in id order before touching
            // is_main: two concurrent "make main" writes otherwise
            // interleave clear/insert and can leave two mains (or
            // deadlock). Same lock order as update().
            $pdo->query("SELECT id FROM branches ORDER BY id ASC FOR UPDATE")->fetchAll();
            // Re-check code uniqueness under the lock; the UNIQUE
            // index remains the backstop (409 in the catch below).
            $check->execute([$code]);
            if ($check->fetch()) {
                Database::rollBack();
                Response::error('A branch with this code already exists.', 409);
                return;
            }
            // Exactly one main branch: clear any previous main in the
            // same transaction as the insert.
            if ($isMain) {
                $pdo->exec("UPDATE branches SET is_main = 0 WHERE is_main = 1");
            }
            $stmt = $pdo->prepare("
                INSERT INTO branches (name, code, phone, address, manager_name, is_main, status)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$name, $code, $phone, $address, $managerName, $isMain ? 1 : 0, $status]);
            $branchId = (int)$pdo->lastInsertId();

            // Populate branch_stocks for all existing products with 0 stock
            $products = $pdo->query("SELECT id, minimum_stock FROM products")->fetchAll(PDO::FETCH_ASSOC);
            $bsInsert = $pdo->prepare("
                INSERT INTO branch_stocks (branch_id, product_id, current_stock, minimum_stock)
                VALUES (?, ?, 0.00, ?)
            ");
            foreach ($products as $p) {
                // L-13: an explicit product threshold of 0 means
                // "no low-stock alert" and must stay 0; the old
                // `?: 5.00` coerced it back to 5. Only a missing
                // value (should not happen: NOT NULL DEFAULT 5)
                // falls back to the schema default.
                $bsInsert->execute([
                    $branchId, $p['id'],
                    $p['minimum_stock'] === null ? 5.00 : (float)$p['minimum_stock'],
                ]);
            }

            Auth::logAudit($session['userId'], 'CREATE_BRANCH', 'Branches', $branchId, "Created branch: {$name} ({$code})", $request->getClientIp());

            Database::commit();

            Response::success(['id' => $branchId, 'name' => $name, 'code' => $code, 'manager_name' => $managerName, 'is_main' => $isMain ? 1 : 0], 'Branch created successfully', 201);
        } catch (\Throwable $e) {
            Database::rollBack();
            if ($e instanceof \PDOException && (string)$e->getCode() === '23000') {
                Response::error('A branch with this name or code already exists.', 409);
                return;
            }
            error_log("Failed to create branch: " . $e->getMessage());
            Response::error('Unable to create branch. Please check input and try again.', 500);
        }
    }

    /**
     * PUT /api/branches/{id} (ADMIN only)
     */
    public function update(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("SELECT id, name, code, address, phone, manager_name, is_main, status, created_at FROM branches WHERE id = ?");
        $stmt->execute([$id]);
        $branch = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$branch) {
            Response::error('Branch not found.', 404);
            return;
        }

        $name = trim((string)$request->stringBody('name', (string)$branch['name']));
        $code = strtoupper(trim((string)$request->stringBody('code', (string)$branch['code'])));
        $phone = trim((string)$request->stringBody('phone', (string)$branch['phone'])) ?: null;
        $address = trim((string)$request->stringBody('address', (string)$branch['address'])) ?: null;
        $managerName = trim((string)$request->stringBody('manager_name', (string)($branch['manager_name'] ?? ''))) ?: null;
        $isMain = self::parseIsMain($request->body('is_main', (int)($branch['is_main'] ?? 0)));
        $status = $request->stringBody('status', (string)$branch['status']);

        if ($name === '' || $code === '') {
            Response::error('Branch name and code are required.', 422);
            return;
        }
        if (strlen($name) > 150 || strlen($code) > 50
            || ($phone !== null && strlen($phone) > 50)
            || ($address !== null && strlen($address) > 1000)) {
            Response::error('Branch name, code, phone or address is too long.', 422);
            return;
        }
        if ($isMain === null) {
            Response::error('is_main must be true or false.', 422);
            return;
        }
        if ($managerName !== null && strlen($managerName) > 100) {
            Response::error('Manager name must be 100 characters or less.', 422);
            return;
        }
        if (!in_array($status, ['ACTIVE', 'INACTIVE'], true)) {
            Response::error('Status must be ACTIVE or INACTIVE.', 422);
            return;
        }

        // Check code uniqueness
        $check = $pdo->prepare("SELECT id FROM branches WHERE code = ? AND id != ?");
        $check->execute([$code, $id]);
        if ($check->fetch()) {
            Response::error('Another branch with this code already exists.', 409);
            return;
        }

        if ($isMain && $status !== 'ACTIVE') {
            Response::error('Main branch must be ACTIVE.', 422);
            return;
        }

        Database::beginTransaction();
        try {
            // Deactivate guards (major 10), checked on locked rows so
            // a concurrent update cannot slip past: deactivating a
            // branch locks out every user assigned to it (login and
            // session checks require an ACTIVE branch), so the main
            // branch, the last ACTIVE branch, and a branch with
            // active users can never be deactivated.
            // Lock ALL branch rows in id order (same order as
            // store()): clearing another branch's is_main while
            // holding only this row's lock deadlocks against a
            // concurrent swap in the opposite direction.
            $lockStmt = $pdo->query(
                "SELECT id, is_main, status FROM branches ORDER BY id ASC FOR UPDATE"
            );
            $locked = null;
            foreach ($lockStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if ((int)$row['id'] === $id) {
                    $locked = $row;
                }
            }
            if (!$locked) {
                Database::rollBack();
                Response::error('Branch not found.', 404);
                return;
            }
            if ((int)$locked['is_main'] === 1 && !$isMain) {
                $otherMain = $pdo->prepare(
                    "SELECT COUNT(*) FROM branches WHERE is_main = 1 AND id != ?"
                );
                $otherMain->execute([$id]);
                if ((int)$otherMain->fetchColumn() === 0) {
                    Database::rollBack();
                    Response::error('This is the main branch. Make another branch main first, then change this one.', 422);
                    return;
                }
            }
            if ($status === 'INACTIVE' && $locked['status'] === 'ACTIVE') {
                if ((int)$locked['is_main'] === 1) {
                    Database::rollBack();
                    Response::error('The main branch cannot be deactivated. Make another branch main first.', 422);
                    return;
                }
                $activeCount = (int)$pdo->query(
                    "SELECT COUNT(*) FROM branches WHERE status = 'ACTIVE'"
                )->fetchColumn();
                if ($activeCount <= 1) {
                    Database::rollBack();
                    Response::error('This is the last ACTIVE branch and cannot be deactivated; deactivating it would lock out every login.', 422);
                    return;
                }
                $userStmt = $pdo->prepare(
                    "SELECT COUNT(*) FROM users WHERE branch_id = ? AND status = 'active'"
                );
                $userStmt->execute([$id]);
                $activeUsers = (int)$userStmt->fetchColumn();
                // BE-08: an ADMIN who switched into this branch is not
                // counted above (their users.branch_id is elsewhere),
                // yet deactivating kills their own session mid-request
                // (verifySession requires an ACTIVE session branch).
                if ((int)$session['branchId'] === $id) {
                    Database::rollBack();
                    Response::error('You are currently on this branch; switch to another branch before deactivating it, or your own session will be closed.', 422);
                    return;
                }
                // BE-08: an OPEN shift on this branch would be stranded
                // (its cashier can no longer log in to close it).
                $openShiftStmt = $pdo->prepare(
                    "SELECT COUNT(*) FROM cash_drawer_shifts WHERE branch_id = ? AND status = 'OPEN'"
                );
                $openShiftStmt->execute([$id]);
                if ((int)$openShiftStmt->fetchColumn() > 0) {
                    Database::rollBack();
                    Response::error('This branch has an open cash drawer shift; close the shift before deactivating the branch.', 422);
                    return;
                }
                if ($activeUsers > 0) {
                    Database::rollBack();
                    Response::error(
                        "This branch has {$activeUsers} active user(s); deactivating it would lock out their logins. "
                        . 'Move or deactivate those users first.',
                        422
                    );
                    return;
                }
                // L-12: a branch still holding stock cannot be
                // deactivated. Its stock would become unreachable
                // (transfers and sales require an ACTIVE branch,
                // adjustments there can only decrease it) while
                // still counting in global stock and
                // valuation, with no screen able to move it out.
                // Transfer or adjust the stock to zero first.
                $stockStmt = $pdo->prepare(
                    "SELECT COUNT(*) AS sku_count,
                            COALESCE(SUM(ABS(current_stock)), 0) AS units
                     FROM branch_stocks
                     WHERE branch_id = ? AND current_stock <> 0"
                );
                $stockStmt->execute([$id]);
                $stockRow = $stockStmt->fetch(PDO::FETCH_ASSOC);
                $batchStmt = $pdo->prepare(
                    "SELECT COUNT(*) FROM inventory_batches
                     WHERE branch_id = ? AND remaining_quantity > 0"
                );
                $batchStmt->execute([$id]);
                $batchLayers = (int)$batchStmt->fetchColumn();
                if ((int)($stockRow['sku_count'] ?? 0) > 0 || $batchLayers > 0) {
                    Database::rollBack();
                    Response::error(
                        'This branch still holds stock ('
                        . (int)$stockRow['sku_count'] . ' product(s), '
                        . rtrim(rtrim(number_format((float)$stockRow['units'], 2, '.', ''), '0'), '.')
                        . ' unit(s), ' . $batchLayers . ' batch layer(s)) and cannot be deactivated. '
                        . 'Transfer the stock to another branch or adjust it to zero first, then deactivate. '
                        . 'Nothing was changed.',
                        422
                    );
                    return;
                }
            }
            // Exactly one main branch: clear any previous main in the
            // same transaction as this update.
            if ($isMain) {
                $clear = $pdo->prepare("UPDATE branches SET is_main = 0 WHERE is_main = 1 AND id != ?");
                $clear->execute([$id]);
            }
            $upd = $pdo->prepare("
                UPDATE branches SET name = ?, code = ?, phone = ?, address = ?, manager_name = ?, is_main = ?, status = ? WHERE id = ?
            ");
            $upd->execute([$name, $code, $phone, $address, $managerName, $isMain ? 1 : 0, $status, $id]);

            Auth::logAudit($session['userId'], 'UPDATE_BRANCH', 'Branches', $id, "Updated branch: {$name} ({$code})", $request->getClientIp());

            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            if ($e instanceof \PDOException && (string)$e->getCode() === '23000') {
                Response::error('Another branch with this name or code already exists.', 409);
                return;
            }
            error_log("Failed to update branch: " . $e->getMessage());
            Response::error('Unable to update branch. Please check input and try again.', 500);
            return;
        }

        Response::success(null, 'Branch updated successfully');
    }

    /**
     * DELETE /api/branches/{id} (ADMIN only)
     */
    public function destroy(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);

        $pdo = Database::getConnection();

        // Batch 2 audit item 34: the whole delete is one transaction.
        // Before, branch_stocks was deleted first and a later FK failure
        // on branches (transfers, shifts, purchases, opening balances...)
        // left a partial delete: stock rows gone, branch still present.
        Database::beginTransaction();
        try {
            $branchStmt = $pdo->prepare("SELECT id, is_main FROM branches WHERE id = ? FOR UPDATE");
            $branchStmt->execute([$id]);
            $branchRow = $branchStmt->fetch(PDO::FETCH_ASSOC);
            if (!$branchRow) {
                Database::rollBack();
                Response::error('Branch not found.', 404);
                return;
            }
            if ((int)$branchRow['is_main'] === 1) {
                Database::rollBack();
                Response::error('Main branch cannot be deleted. Make another branch main first.', 422);
                return;
            }

            // B2-02: refuse when ANY stock, batch, opening or
            // financial/history record links to this branch. Several
            // of those tables are ON DELETE CASCADE / SET NULL
            // (inventory_batches, opening_balances, expenses,
            // quotations, inventory_transactions, sales_returns,
            // users...), so deleting would silently erase stock
            // value and history or orphan records instead of failing.
            // Only a branch with nothing but empty (zero) branch_stocks
            // rows may be deleted; everything else is INACTIVE-only.
            // The branch row is locked FOR UPDATE above, so a
            // concurrent child insert (FK shared lock on the parent)
            // cannot slip a new link in between check and delete;
            // restrictive FKs remain the backstop (409 below).
            $linkChecks = [
                'stock on hand' => ["SELECT COUNT(*) FROM branch_stocks WHERE branch_id = ? AND current_stock <> 0", [$id]],
                'stock batches' => ["SELECT COUNT(*) FROM inventory_batches WHERE branch_id = ?", [$id]],
                'opening cash/bank balances' => ["SELECT COUNT(*) FROM opening_balances WHERE branch_id = ?", [$id]],
                'sales' => ["SELECT COUNT(*) FROM sales WHERE branch_id = ?", [$id]],
                'sales returns' => ["SELECT COUNT(*) FROM sales_returns WHERE branch_id = ?", [$id]],
                'purchases' => ["SELECT COUNT(*) FROM purchases WHERE branch_id = ?", [$id]],
                'purchase returns' => ["SELECT COUNT(*) FROM purchase_returns WHERE branch_id = ?", [$id]],
                'expenses' => ["SELECT COUNT(*) FROM expenses WHERE branch_id = ?", [$id]],
                'drawer expenses' => ["SELECT COUNT(*) FROM drawer_expenses WHERE branch_id = ?", [$id]],
                'cash drawer shifts' => ["SELECT COUNT(*) FROM cash_drawer_shifts WHERE branch_id = ?", [$id]],
                'customer payments' => ["SELECT COUNT(*) FROM customer_payments WHERE branch_id = ?", [$id]],
                'customer payment allocations' => ["SELECT COUNT(*) FROM customer_payment_allocations WHERE branch_id = ?", [$id]],
                'customer opening receivables' => ["SELECT COUNT(*) FROM customer_opening_receivables WHERE branch_id = ?", [$id]],
                'supplier payments' => ["SELECT COUNT(*) FROM supplier_payments WHERE branch_id = ?", [$id]],
                'supplier payment allocations' => ["SELECT COUNT(*) FROM supplier_payment_allocations WHERE branch_id = ?", [$id]],
                'supplier opening payables' => ["SELECT COUNT(*) FROM supplier_opening_payables WHERE branch_id = ?", [$id]],
                'quotations' => ["SELECT COUNT(*) FROM quotations WHERE branch_id = ?", [$id]],
                'inventory transactions' => ["SELECT COUNT(*) FROM inventory_transactions WHERE branch_id = ?", [$id]],
                'stock transfers' => ["SELECT COUNT(*) FROM stock_transfers WHERE from_branch_id = ? OR to_branch_id = ?", [$id, $id]],
                'price history' => ["SELECT COUNT(*) FROM product_price_history WHERE branch_id = ?", [$id]],
                // BE-08: paint/hawala/loading-fee tables were missing,
                // so those branches hit the generic FK 409 instead of
                // the named-blocker message (and SET NULL on
                // loading-fee adjustments would have orphaned them).
                'paint card returns' => ["SELECT COUNT(*) FROM paint_card_returns WHERE branch_id = ?", [$id]],
                'paint card settlements' => ["SELECT COUNT(*) FROM paint_card_claim_settlements WHERE branch_id = ?", [$id]],
                'hawala payments' => ["SELECT COUNT(*) FROM hawala_payments WHERE branch_id = ?", [$id]],
                'hawala client funds' => ["SELECT COUNT(*) FROM hawala_client_funds WHERE branch_id = ?", [$id]],
                'hawala orders' => ["SELECT COUNT(*) FROM hawala_orders WHERE branch_id = ?", [$id]],
                'hawala order receivers' => ["SELECT COUNT(*) FROM hawala_order_receivers WHERE branch_id = ?", [$id]],
                'loading fee adjustments' => ["SELECT COUNT(*) FROM sale_loading_fee_adjustments WHERE branch_id = ?", [$id]],
                'assigned users' => ["SELECT COUNT(*) FROM users WHERE branch_id = ?", [$id]],
                'active sessions' => ["SELECT COUNT(*) FROM user_sessions WHERE branch_id = ?", [$id]],
            ];
            // L-12: tables added by migrations 036-044 also link
            // to a branch (loading-fee payments 036, hawala form
            // links/requests 037, general udhaar 038, riyal 043).
            // They were missing, so such a branch fell through to
            // the generic FK 409 instead of the named-blocker
            // message. Expense reversal (039) and transfer layers
            // (041) add no branch link of their own: expenses and
            // stock_transfers above already cover them. Each table
            // is probed first (SHOW TABLES pattern used elsewhere)
            // so a database that has not run that migration yet
            // still gets the guard for everything it does have,
            // instead of a 500 on a missing table.
            $optionalLinkChecks = [
                'loading fee payments' => ['loading_fee_payments',
                    "SELECT COUNT(*) FROM loading_fee_payments WHERE branch_id = ?"],
                'hawala form links' => ['hawala_form_links',
                    "SELECT COUNT(*) FROM hawala_form_links WHERE branch_id = ?"],
                'hawala form requests' => ['hawala_requests',
                    "SELECT COUNT(*) FROM hawala_requests WHERE branch_id = ?"],
                'hawala form receivers' => ['hawala_request_receivers',
                    "SELECT COUNT(*) FROM hawala_request_receivers hrr
                     INNER JOIN hawala_requests hr ON hr.id = hrr.request_id
                     WHERE hr.branch_id = ?"],
                'general udhaar loans' => ['general_loans',
                    "SELECT COUNT(*) FROM general_loans WHERE branch_id = ?"],
                'general udhaar repayments' => ['general_loan_repayments',
                    "SELECT COUNT(*) FROM general_loan_repayments WHERE branch_id = ?"],
                'riyal transactions' => ['riyal_transactions',
                    "SELECT COUNT(*) FROM riyal_transactions WHERE branch_id = ?"],
            ];
            foreach ($optionalLinkChecks as $label => [$table, $sql]) {
                // Escape LIKE wildcards in the table name itself.
                $likeTable = str_replace('_', '\\_', $table);
                $exists = (bool)$pdo->query("SHOW TABLES LIKE '{$likeTable}'")->fetchColumn();
                if ($exists) {
                    $linkChecks[$label] = [$sql, [$id]];
                }
            }
            $blockers = [];
            foreach ($linkChecks as $label => [$sql, $bind]) {
                $check = $pdo->prepare($sql);
                $check->execute($bind);
                $linked = (int)$check->fetchColumn();
                if ($linked > 0) {
                    $blockers[] = "{$label} ({$linked})";
                }
            }
            if ($blockers !== []) {
                Database::rollBack();
                Response::error(
                    'This branch cannot be deleted because linked records exist: '
                    . implode(', ', $blockers)
                    . '. Set the branch to INACTIVE instead so its history is preserved. '
                    . 'Nothing was deleted.',
                    409
                );
                return;
            }

            // Only empty zero-stock rows can remain at this point.
            $pdo->prepare("DELETE FROM branch_stocks WHERE branch_id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM branches WHERE id = ?")->execute([$id]);

            // Direct audit insert (not Auth::logAudit, which swallows
            // failures) so the audit row commits/rolls back with the delete.
            $pdo->prepare(
                'INSERT INTO audit_logs (user_id, action, module, record_id, details, ip_address)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([
                (int)$session['userId'],
                'DELETE_BRANCH',
                'Branches',
                $id,
                "Deleted branch ID: {$id}",
                substr($request->getClientIp(), 0, 45),
            ]);

            Database::commit();
            Response::success(null, 'Branch deleted successfully');
        } catch (\Throwable $e) {
            Database::rollBack();
            error_log('Failed to delete branch: ' . $e->getMessage());
            if ($e instanceof \PDOException && (string)$e->getCode() === '23000') {
                Response::error('Cannot delete this branch because linked records exist (transfers, shifts, purchases or balances). Nothing was deleted. You can change its status to INACTIVE instead.', 409);
                return;
            }
            Response::error('Unable to delete branch. Nothing was deleted. Please try again.', 500);
        }
    }

    /**
     * GET /api/branches/matrix/stock (Multi-Branch Inventory Matrix)
     */
    public function stockMatrix(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $pdo = Database::getConnection();

        // OPS-04: paginated (limit/offset, max 1000/page) instead of
        // loading every product and every branch_stock row. The
        // frontend pages through with `total` until it has them all,
        // so the matrix/transfer picker still see the full catalog.
        $limit = max(1, min(1000, (int)($request->query('limit', 1000))));
        $offset = max(0, (int)($request->query('offset', 0)));

        // Fetch all active branches (few by nature)
        $branches = $pdo->query("SELECT id, name, code FROM branches WHERE status = 'ACTIVE' ORDER BY id ASC LIMIT 1000")->fetchAll(PDO::FETCH_ASSOC);

        $total = (int)$pdo->query(
            "SELECT COUNT(*) FROM products WHERE status = 'active'"
        )->fetchColumn();

        $productStmt = $pdo->prepare("
            SELECT p.id, p.sku, p.name, p.unit, p.selling_price, p.current_stock as global_stock, c.name as category_name
            FROM products p
            LEFT JOIN categories c ON p.category_id = c.id
            WHERE p.status = 'active'
            ORDER BY p.name ASC, p.id ASC
            LIMIT :limit OFFSET :offset
        ");
        $productStmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $productStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $productStmt->execute();
        $products = $productStmt->fetchAll(PDO::FETCH_ASSOC);

        // Branch stocks only for this page of products.
        $bsData = [];
        if ($products !== []) {
            $productIds = array_map(static fn($p) => (int)$p['id'], $products);
            $placeholders = implode(',', array_fill(0, count($productIds), '?'));
            $bsStmt = $pdo->prepare(
                "SELECT branch_id, product_id, current_stock, minimum_stock
                 FROM branch_stocks WHERE product_id IN ({$placeholders})"
            );
            $bsStmt->execute($productIds);
            $bsData = $bsStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        $stockMap = [];
        foreach ($bsData as $bs) {
            $stockMap[$bs['product_id']][$bs['branch_id']] = [
                'current_stock' => (float)$bs['current_stock'],
                'minimum_stock' => (float)$bs['minimum_stock'],
            ];
        }

        foreach ($products as &$p) {
            $p['branch_stocks'] = [];
            foreach ($branches as $b) {
                $p['branch_stocks'][$b['id']] = $stockMap[$p['id']][$b['id']]['current_stock'] ?? 0.00;
            }
        }

        Response::success([
            'branches' => $branches,
            'products' => $products,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
        ]);
    }

    /**
     * GET /api/branches/analytics/comparison (Sales & Revenue Comparison)
     */
    public function analyticsComparison(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        $dateFrom = $request->query('date_from', date('Y-m-01'));
        $dateTo = $request->query('date_to', date('Y-m-d'));
        $fromDt = is_string($dateFrom) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $dateFrom) : false;
        $toDt = is_string($dateTo) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $dateTo) : false;
        if ($fromDt === false || $toDt === false
            || $fromDt->format('Y-m-d') !== $dateFrom
            || $toDt->format('Y-m-d') !== $dateTo
            || $fromDt > $toDt) {
            Response::error('date_from and date_to must be valid dates (YYYY-MM-DD) with date_from on or before date_to.', 422);
            return;
        }
        // Half-open range on the raw column so idx_sales_date can be
        // used; DATE(s.sale_date) defeated the index.
        $dateToExclusive = $toDt->modify('+1 day')->format('Y-m-d');

        $pdo = Database::getConnection();

        $stmt = $pdo->prepare("
            SELECT 
                b.id,
                b.name,
                b.code,
                COUNT(s.id) as total_invoices,
                COALESCE(SUM(s.grand_total), 0) as gross_revenue,
                COALESCE(SUM(s.returned_amount), 0) as total_returns,
                COALESCE(SUM(COALESCE(s.net_total, s.grand_total) - COALESCE(s.loading_fee, 0)), 0) as total_revenue,
                COALESCE(SUM(COALESCE(s.net_total, s.grand_total) - COALESCE(s.loading_fee, 0)), 0) as net_revenue,
                COALESCE(SUM(s.gross_profit - COALESCE(s.loading_fee, 0)), 0) as total_gross_profit,
                COALESCE(SUM(CASE WHEN s.payment_method = 'Cash' THEN s.paid_amount ELSE 0 END), 0) as total_cash_collected,
                COALESCE(SUM(s.paid_amount), 0) as total_paid_collected,
                COALESCE(SUM(CASE WHEN s.payment_method = 'Cash' THEN 0 ELSE s.paid_amount END), 0) as total_non_cash_collected,
                COALESCE(SUM(s.due_amount), 0) as total_credit_due
            FROM branches b
            LEFT JOIN sales s ON b.id = s.branch_id AND s.sale_date >= :d_from AND s.sale_date < :d_to AND s.status = 'COMPLETED'
            WHERE b.status = 'ACTIVE'
            GROUP BY b.id, b.name, b.code
            ORDER BY total_revenue DESC
        ");

        $stmt->execute([':d_from' => $dateFrom, ':d_to' => $dateToExclusive]);
        $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
        // L-12: total_cash_collected is CASH only (payment_method
        // 'Cash', the canonical stored value); it used to sum
        // paid_amount for every method, so Bank Transfer/Card/
        // EasyPaisa/JazzCash/Cheque collections were reported as
        // cash. The all-methods total stays available as
        // total_paid_collected (and the non-cash part as
        // total_non_cash_collected) so existing readers keep a
        // compatible field. Note the basis: paid_amount is the
        // checkout payment on the sale row, net of returns; later
        // khata payments against the bill are not in this figure.
        // total_revenue/net_revenue are NET of returns (major 4):
        // net_total already subtracts returned goods, gross_profit
        // and paid_amount are likewise reduced by each return.
        // gross_revenue and total_returns stay visible for context.
        foreach ($data as &$row) {
            foreach (['gross_revenue', 'total_returns', 'total_revenue', 'net_revenue',
                      'total_gross_profit', 'total_cash_collected', 'total_paid_collected',
                      'total_non_cash_collected', 'total_credit_due'] as $field) {
                $row[$field] = round((float)$row[$field], 2);
            }
            $row['total_invoices'] = (int)$row['total_invoices'];
        }

        // BIZ-14: label the basis prominently instead of silently
        // differing from P&L. These figures are SALE-DATE basis at
        // current net values (a later return/void restates the sale
        // period); Profit & Loss is EVENT-PERIOD basis (returns and
        // voids count in the period they were recorded). Aligning
        // the two is an owner decision — not changed here.
        foreach ($data as &$row) {
            $row['basis'] = 'SALE_DATE_CURRENT_NET';
        }
        unset($row);
        Response::success($data, '', 200, [
            'basis' => 'SALE_DATE_CURRENT_NET',
            'basis_note' => 'Branch analytics use sale-date basis at current net values: a later return or void restates the original sale period. Profit & Loss uses event-period basis (returns/voids in the period recorded), so totals can differ for the same dates. total_cash_collected counts Cash checkout payments only; total_paid_collected counts every payment method.',
        ]);
    }

    /**
     * POST /api/branches/transfers (ATOMIC Inter-Branch Stock Transfer)
     * ADMIN only. Source stock is locked and checked per product
     * (duplicate lines aggregated); insufficient stock rejects the whole
     * transfer with 422 and no partial movement. Batches move FIFO at
     * their original cost (target batches created with same batch number,
     * cost and prices); any legacy quantity without batch cover moves at
     * the product purchase price. Global product stock is unchanged.
     */
    public function transfer(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        // B-07/B-13: strict branch ids (bool/array/huge digit
        // strings must not cast/saturate into a real branch).
        $fromBranchId = InputValidation::positiveId($request->body('from_branch_id')) ?? 0;
        $toBranchId = InputValidation::positiveId($request->body('to_branch_id')) ?? 0;
        $items = $request->body('items', []);
        $notes = trim((string)$request->stringBody('notes', ''));
        if (strlen($notes) > 1000) {
            Response::error('Transfer notes must be 1000 characters or less.', 422);
            return;
        }

        if ($fromBranchId <= 0 || $toBranchId <= 0 || $fromBranchId === $toBranchId) {
            Response::error('Valid source and target branches must be specified (cannot be identical).', 422);
            return;
        }
        if (empty($items) || !is_array($items) || count($items) > 500) {
            Response::error('Transfer needs between 1 and 500 items.', 422);
            return;
        }
        $qtyByProduct = [];
        foreach ($items as $it) {
            if (!is_array($it)) {
                Response::error('Each transfer item needs a product and quantity greater than zero.', 422);
                return;
            }
            $pId = InputValidation::positiveId($it['product_id'] ?? null) ?? 0;
            // BIZ-11: shared 2dp quantity validator (also rejects
            // boolean/INF/NAN/absurd values instead of casting
            // them into stock).
            $qty = Quantity::positive($it['quantity'] ?? null);
            if ($pId <= 0 || $qty === null) {
                Response::error('Each transfer item needs a product and a quantity greater than zero with at most 2 decimal places.', 422);
                return;
            }
            $qtyByProduct[$pId] = round(($qtyByProduct[$pId] ?? 0) + $qty, 2);
        }
        // Deterministic product order: every transfer locks stock
        // and batches in the same sequence, whatever order the
        // client sent the lines in.
        ksort($qtyByProduct);

        $pdo = Database::getConnection();
        // Idempotency (major 12): a retried transfer must not move
        // the same stock twice.
        $idempotencyKey = Idempotency::requireKey($request, 'transfer stock between branches');
        $idempotencyHash = Idempotency::requestHash(
            ['scope' => 'branch_transfer', 'user_id' => (int)$session['userId']],
            $request->body()
        );
        if ($idempotencyKey !== null) {
            $record = Idempotency::findRecord($pdo, 'branch_transfer', $idempotencyKey, $idempotencyHash);
            if ($record !== null) {
                Idempotency::replayRecord($record, 'Stock transfer already recorded. Returning the original transfer.');
            }
        }
        Database::beginTransaction();
        try {
            $idempotencyRecordId = $idempotencyKey !== null
                ? Idempotency::claim($pdo, 'branch_transfer', $idempotencyKey, $idempotencyHash, (int)$session['userId'])
                : null;
            $branchLockOrder = [$fromBranchId, $toBranchId];
            sort($branchLockOrder);
            foreach ($branchLockOrder as $bid) {
                $bStmt = $pdo->prepare("SELECT name, status FROM branches WHERE id = ? FOR UPDATE");
                $bStmt->execute([$bid]);
                $branchRow = $bStmt->fetch(PDO::FETCH_ASSOC);
                if (!$branchRow || $branchRow['status'] !== 'ACTIVE') {
                    // L-12: transfers involving an INACTIVE (or
                    // missing) branch are blocked; name the branch
                    // so the admin knows which one to reactivate.
                    throw new \Exception(
                        'TRANSFER_422: Stock cannot be transferred '
                        . ($bid === $fromBranchId ? 'from' : 'to')
                        . ' branch #' . $bid
                        . ($branchRow ? " ({$branchRow['name']})" : '')
                        . ' because it '
                        . ($branchRow ? 'is INACTIVE' : 'does not exist')
                        . '. Both branches must exist and be ACTIVE; reactivate the branch first. '
                        . 'Nothing was transferred.'
                    );
                }
            }

            // Lock and check source branch stock first: no partial transfer.
            $stockStmt = $pdo->prepare(
                "SELECT current_stock FROM branch_stocks
                 WHERE branch_id = ? AND product_id = ? FOR UPDATE"
            );
            $prodStmt = $pdo->prepare("SELECT name, status, purchase_price, selling_price, wholesale_price, minimum_stock FROM products WHERE id = ?");
            $sourceStock = [];
            foreach ($qtyByProduct as $pId => $qty) {
                $prodStmt->execute([$pId]);
                $prod = $prodStmt->fetch(PDO::FETCH_ASSOC);
                if (!$prod) {
                    throw new \Exception('TRANSFER_422: Product not found.');
                }
                // B-12: an inactive/discontinued product must not
                // be transferred (its stock would land in the
                // target branch unsellable and unadjustable-in).
                // The product row is deliberately NOT locked here:
                // locking it after the branch rows would deadlock
                // against stock adjustment (product -> branch),
                // and before them against purchase returns
                // (branch -> product). The remaining race is
                // covered by deactivation-with-stock being
                // blocked, so a product holding transferable
                // stock cannot be deactivated mid-transfer.
                if (($prod['status'] ?? 'active') !== 'active') {
                    throw new \Exception(
                        "TRANSFER_422: '{$prod['name']}' is {$prod['status']} and cannot be transferred. "
                        . 'Reactivate the product first, then transfer. Nothing was transferred.'
                    );
                }
                $stockStmt->execute([$fromBranchId, $pId]);
                $available = $stockStmt->fetchColumn();
                $available = $available === false ? 0.0 : (float)$available;
                if ($available + 0.0001 < $qty) {
                    throw new \Exception(
                        "TRANSFER_422: Insufficient stock in source branch for {$prod['name']}: "
                        . "available {$available}, requested {$qty}."
                    );
                }
                $sourceStock[$pId] = ['available' => $available, 'product' => $prod];
            }

            // B-12: pre-lock every target branch_stock row and
            // every source batch layer (ascending product, FIFO
            // within product — the canonical sale lock order)
            // BEFORE any write. The target row used to be locked
            // inside the move loop, after earlier products'
            // batches, so lock acquisition interleaved with
            // writes and with other paths' batch locks.
            $targetStock = [];
            foreach ($qtyByProduct as $pId => $qty) {
                $stockStmt->execute([$toBranchId, $pId]);
                $targetValue = $stockStmt->fetchColumn();
                $targetStock[$pId] = $targetValue === false ? 0.0 : (float)$targetValue;
            }
            $batchPreLockStmt = $pdo->prepare(
                "SELECT id FROM inventory_batches
                 WHERE product_id = ? AND branch_id = ? AND remaining_quantity > 0
                 ORDER BY received_date ASC, id ASC FOR UPDATE"
            );
            foreach ($qtyByProduct as $pId => $qty) {
                $batchPreLockStmt->execute([$pId, $fromBranchId]);
                $batchPreLockStmt->fetchAll(PDO::FETCH_COLUMN);
            }

            // Deterministic number from the row id: rand() numbers
            // collided on the UNIQUE index under volume and failed
            // whole transfers. Insert with a unique placeholder,
            // then stamp TRF-<date>-<id> in the same transaction.
            $insTrf = $pdo->prepare("
                INSERT INTO stock_transfers (
                    transfer_number, from_branch_id, to_branch_id, transfer_date,
                    status, notes, created_by
                ) VALUES (?, ?, ?, NOW(), 'COMPLETED', ?, ?)
            ");
            $insTrf->execute(['TRF-TMP-' . bin2hex(random_bytes(8)), $fromBranchId, $toBranchId, $notes ?: null, $session['userId']]);
            $transferId = (int)$pdo->lastInsertId();
            $transferNumber = 'TRF-' . date('Ymd') . '-' . sprintf('%06d', $transferId);
            $pdo->prepare("UPDATE stock_transfers SET transfer_number = ? WHERE id = ?")
                ->execute([$transferNumber, $transferId]);

            $insTrfItem = $pdo->prepare("
                INSERT INTO stock_transfer_items (transfer_id, product_id, quantity)
                VALUES (?, ?, ?)
            ");
            $deductFrom = $pdo->prepare("
                UPDATE branch_stocks SET current_stock = current_stock - ?
                WHERE branch_id = ? AND product_id = ?
            ");
            // L-12/L-13: a branch_stock row created by a transfer
            // inherits the product's own low-stock threshold
            // (0 stays 0), not a hard-coded 5.
            $addTo = $pdo->prepare("
                INSERT INTO branch_stocks (branch_id, product_id, current_stock, minimum_stock)
                VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE current_stock = current_stock + VALUES(current_stock)
            ");
            $invTx = $pdo->prepare("
                INSERT INTO inventory_transactions (
                    product_id, transaction_type, reference_type, reference_id,
                    quantity, unit_cost, stock_before, stock_after, notes, created_by, branch_id
                ) VALUES (?, ?, 'TRANSFER', ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $batchStmt = $pdo->prepare("
                SELECT id, supplier_id, purchase_id, purchase_item_id, batch_number, unit_cost,
                       retail_selling_price, wholesale_selling_price,
                       remaining_quantity, received_date
                FROM inventory_batches
                WHERE product_id = ? AND branch_id = ? AND remaining_quantity > 0
                ORDER BY received_date ASC, id ASC
                FOR UPDATE
            ");
            $batchDec = $pdo->prepare(
                "UPDATE inventory_batches SET remaining_quantity = remaining_quantity - ? WHERE id = ?"
            );
            // L-12: purchase_item_id travels with the layer (the
            // schema has the column; transfer() used to drop it,
            // so a transferred batch lost its purchase-line
            // traceability even though the layer ledger kept it).
            $batchIns = $pdo->prepare("
                INSERT INTO inventory_batches (
                    product_id, branch_id, supplier_id, purchase_id, purchase_item_id, batch_number,
                    unit_cost, retail_selling_price, wholesale_selling_price,
                    initial_quantity, remaining_quantity, received_date, notes
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            // L-12: every moved slice also lands in
            // inventory_batch_transactions (source TRANSFER_OUT,
            // destination TRANSFER_IN, reference = transfer id),
            // the same batch audit trail purchases/sales write.
            // Before, only the layer ledger (041) and the
            // branch-level inventory_transactions recorded a
            // transfer, so per-batch history had a gap.
            $batchTxIns = $pdo->prepare("
                INSERT INTO inventory_batch_transactions (
                    batch_id, transaction_type, reference_type, reference_id,
                    quantity, unit_cost, unit_price, remaining_quantity_after
                ) VALUES (?, ?, 'TRANSFER', ?, ?, ?, ?, ?)
            ");
            // M-20 (migration 041): record every moved slice so a
            // later reversal can restore the exact layers/costs
            // instead of re-running FIFO at the destination.
            $layerIns = $pdo->prepare("
                INSERT INTO stock_transfer_batch_layers (
                    transfer_id, product_id, source_batch_id, destination_batch_id,
                    supplier_id, purchase_id, purchase_item_id, batch_number,
                    unit_cost, retail_selling_price, wholesale_selling_price,
                    quantity, received_date
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            foreach ($qtyByProduct as $pId => $qty) {
                $prod = $sourceStock[$pId]['product'];
                $available = $sourceStock[$pId]['available'];
                $insTrfItem->execute([$transferId, $pId, $qty]);
                $deductFrom->execute([$qty, $fromBranchId, $pId]);
                // B-12: target row was pre-locked above.
                $targetBefore = $targetStock[$pId] ?? 0.0;
                $addTo->execute([$toBranchId, $pId, $qty, (float)($prod['minimum_stock'] ?? 5)]);

                // Move batches FIFO preserving cost; legacy uncovered
                // quantity moves at product purchase price.
                $remaining = $qty;
                $weightedCost = 0.0;
                $batchStmt->execute([$pId, $fromBranchId]);
                foreach ($batchStmt->fetchAll(PDO::FETCH_ASSOC) as $batch) {
                    if ($remaining <= 0.0001) {
                        break;
                    }
                    $move = round(min($remaining, (float)$batch['remaining_quantity']), 2);
                    $batchDec->execute([$move, $batch['id']]);
                    $batchTxIns->execute([
                        $batch['id'], 'TRANSFER_OUT', $transferId, -$move,
                        round((float)$batch['unit_cost'], 4),
                        (float)$batch['retail_selling_price'],
                        round((float)$batch['remaining_quantity'] - $move, 2),
                    ]);
                    $batchIns->execute([
                        $pId, $toBranchId, $batch['supplier_id'], $batch['purchase_id'],
                        $batch['purchase_item_id'] ?? null,
                        $batch['batch_number'], $batch['unit_cost'],
                        $batch['retail_selling_price'], $batch['wholesale_selling_price'],
                        $move, $move, $batch['received_date'],
                        "Transferred from Branch #{$fromBranchId} (Transfer #{$transferNumber})",
                    ]);
                    $destBatchId = (int)$pdo->lastInsertId();
                    $batchTxIns->execute([
                        $destBatchId, 'TRANSFER_IN', $transferId, $move,
                        round((float)$batch['unit_cost'], 4),
                        (float)$batch['retail_selling_price'], $move,
                    ]);
                    $layerIns->execute([
                        $transferId, $pId, $batch['id'], $destBatchId,
                        $batch['supplier_id'], $batch['purchase_id'], $batch['purchase_item_id'] ?? null,
                        $batch['batch_number'], $batch['unit_cost'],
                        $batch['retail_selling_price'], $batch['wholesale_selling_price'],
                        $move, $batch['received_date'],
                    ]);
                    $weightedCost += $move * (float)$batch['unit_cost'];
                    $remaining -= $move;
                }
                if ($remaining > 0.0001) {
                    $legacyCost = (float)$prod['purchase_price'];
                    // Legacy uncovered stock moves at product prices
                    // (Stage G: never leave batch selling price 0.00).
                    $legacyRetail = (float)($prod['selling_price'] ?? 0);
                    $legacyWholesale = (float)($prod['wholesale_price'] ?? 0) > 0
                        ? (float)$prod['wholesale_price'] : $legacyRetail;
                    $legacyReceivedDate = date('Y-m-d H:i:s');
                    $batchIns->execute([
                        $pId, $toBranchId, null, null, null,
                        'TRF-' . $transferNumber, $legacyCost, $legacyRetail, $legacyWholesale,
                        $remaining, $remaining, $legacyReceivedDate,
                        "Transferred from Branch #{$fromBranchId} without batch cover (Transfer #{$transferNumber})",
                    ]);
                    $legacyDestBatchId = (int)$pdo->lastInsertId();
                    $batchTxIns->execute([
                        $legacyDestBatchId, 'TRANSFER_IN', $transferId, $remaining,
                        round($legacyCost, 4), $legacyRetail, $remaining,
                    ]);
                    $layerIns->execute([
                        $transferId, $pId, null, $legacyDestBatchId,
                        null, null, null,
                        'TRF-' . $transferNumber, $legacyCost, $legacyRetail, $legacyWholesale,
                        $remaining, $legacyReceivedDate,
                    ]);
                    $weightedCost += $remaining * $legacyCost;
                }
                // BE-13: unit_cost columns are DECIMAL(14,4) since 032;
                // rounding the transfer cost to 2dp reintroduced the
                // landed-cost distortion BIZ-07 removed.
                $unitCost = $qty > 0 ? round($weightedCost / $qty, 4) : 0.0;

                $invTx->execute([
                    $pId, 'ADJUSTMENT_OUT', $transferId, -$qty, $unitCost,
                    $available, $available - $qty,
                    "Transferred to Branch #{$toBranchId} (Transfer #{$transferNumber})",
                    $session['userId'], $fromBranchId
                ]);
                $invTx->execute([
                    $pId, 'ADJUSTMENT_IN', $transferId, $qty, $unitCost,
                    $targetBefore, $targetBefore + $qty,
                    "Received from Branch #{$fromBranchId} (Transfer #{$transferNumber})",
                    $session['userId'], $toBranchId
                ]);
            }

            Auth::logAudit(
                $session['userId'],
                'BRANCH_TRANSFER',
                'Branches',
                $transferId,
                "Transferred stock from Branch #{$fromBranchId} to Branch #{$toBranchId} (Transfer #{$transferNumber})",
                $request->getClientIp()
            );
            $transferPayload = [
                'transfer_id'     => $transferId,
                'transfer_number' => $transferNumber,
            ];
            if ($idempotencyRecordId !== null) {
                Idempotency::complete($pdo, $idempotencyRecordId, 'stock_transfer', $transferId, $transferPayload);
            }
            Database::commit();
            $transferPayload['idempotent_replay'] = false;
            Response::success($transferPayload, "Stock transfer #{$transferNumber} completed successfully!");
        } catch (\Throwable $e) {
            Database::rollBack();
            if ($idempotencyKey !== null && Idempotency::isUniqueViolation($e)) {
                $record = Idempotency::findRecord($pdo, 'branch_transfer', $idempotencyKey, $idempotencyHash);
                if ($record !== null) {
                    Idempotency::replayRecord($record, 'Stock transfer already recorded. Returning the original transfer.');
                }
            }
            $msg = $e->getMessage();
            if (str_starts_with($msg, 'TRANSFER_422: ')) {
                Response::error(substr($msg, strlen('TRANSFER_422: ')), 422);
                return;
            }
            error_log("Failed to complete stock transfer: " . $msg);
            if ($e instanceof \PDOException && isset($e->errorInfo[1])
                && in_array((int)$e->errorInfo[1], [1205, 1213], true)) {
                Response::error('Stock is being updated by another operation. Please retry the transfer.', 409);
                return;
            }
            Response::error('Unable to complete stock transfer. Please verify stock quantities and try again.', 500);
        }
    }

    /**
     * POST /api/branches/transfers/{id}/reverse (M-20, ADMIN only)
     *
     * Reverses a COMPLETED transfer exactly: creates a linked
     * reversal transfer (branches swapped, reversal_of_id -> the
     * original), marks the original REVERSED, deducts the exact
     * batch layers that arrived at the destination and restores
     * them at the source (incrementing the original source batch
     * when it still exists unchanged, otherwise recreating the
     * layer from its snapshot at the same batch number/cost/
     * prices/received date). Global product stock is unchanged.
     *
     * Blocked 409 with NO partial writes (one transaction, row
     * locks) when: already reversed, the row is itself a reversal,
     * not COMPLETED, either branch is not ACTIVE, destination
     * branch stock is below the transferred quantity, or any
     * destination layer is missing/partly consumed/cost-changed.
     * Transfers made before migration 041 have no layer rows; for
     * those the destination batches stamped "(Transfer #<number>)"
     * in their notes must still be fully intact (remaining ==
     * initial, sums matching the items exactly) or reversal blocks.
     */
    public function reverseTransfer(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        // B-13: a malformed transfer id ('abc', 0, -1, 1.5) is a
        // 422 validation error, not a 404; a well-formed id that
        // does not exist stays 404 below.
        $id = InputValidation::positiveId($params['id'] ?? null);
        $reason = trim((string)$request->stringBody('reason', ''));
        if (strlen($reason) > 500) {
            Response::error('Reversal reason must be 500 characters or less.', 422);
            return;
        }
        if ($id === null) {
            Response::error('Transfer ID must be a positive integer.', 422);
            return;
        }

        $pdo = Database::getConnection();
        Database::beginTransaction();
        try {
            $trfStmt = $pdo->prepare("
                SELECT id, transfer_number, from_branch_id, to_branch_id,
                       status, reversal_of_id, reversed_at
                FROM stock_transfers WHERE id = ? FOR UPDATE
            ");
            $trfStmt->execute([$id]);
            $transfer = $trfStmt->fetch(PDO::FETCH_ASSOC);
            if (!$transfer) {
                throw new \Exception('TRANSFER_REV_404: Transfer not found.');
            }
            $transferNumber = (string)$transfer['transfer_number'];
            if ($transfer['reversal_of_id'] !== null) {
                throw new \Exception(
                    "TRANSFER_REV_409: Transfer {$transferNumber} is itself a reversal and cannot be reversed. "
                    . 'Make a new stock transfer instead if the stock must move again.'
                );
            }
            if ($transfer['status'] === 'REVERSED' || $transfer['reversed_at'] !== null) {
                $revStmt = $pdo->prepare(
                    "SELECT transfer_number FROM stock_transfers WHERE reversal_of_id = ?"
                );
                $revStmt->execute([$id]);
                $existing = $revStmt->fetchColumn();
                throw new \Exception(
                    "TRANSFER_REV_409: Transfer {$transferNumber} has already been reversed"
                    . ($existing !== false ? " by reversal {$existing}" : '')
                    . '. It cannot be reversed again.'
                );
            }
            if ($transfer['status'] !== 'COMPLETED') {
                throw new \Exception(
                    "TRANSFER_REV_409: Only a COMPLETED transfer can be reversed; "
                    . "{$transferNumber} is {$transfer['status']}."
                );
            }
            // Belt and braces beside the status check (the UNIQUE
            // index on reversal_of_id is the final backstop).
            $dupStmt = $pdo->prepare(
                "SELECT transfer_number FROM stock_transfers WHERE reversal_of_id = ?"
            );
            $dupStmt->execute([$id]);
            $dup = $dupStmt->fetchColumn();
            if ($dup !== false) {
                throw new \Exception(
                    "TRANSFER_REV_409: Transfer {$transferNumber} has already been reversed by reversal {$dup}. "
                    . 'It cannot be reversed again.'
                );
            }

            $fromBranchId = (int)$transfer['from_branch_id'];
            $toBranchId = (int)$transfer['to_branch_id'];

            // Lock both branches in id order (same order transfer()
            // uses, so transfers and reversals cannot deadlock).
            $branchLockOrder = [$fromBranchId, $toBranchId];
            sort($branchLockOrder);
            foreach ($branchLockOrder as $bid) {
                $bStmt = $pdo->prepare("SELECT name, status FROM branches WHERE id = ? FOR UPDATE");
                $bStmt->execute([$bid]);
                $branchRow = $bStmt->fetch(PDO::FETCH_ASSOC);
                if (!$branchRow || $branchRow['status'] !== 'ACTIVE') {
                    throw new \Exception(
                        'TRANSFER_REV_409: Branch #' . $bid
                        . ($branchRow ? " ({$branchRow['name']})" : '')
                        . ' is '
                        . ($branchRow ? 'INACTIVE' : 'missing')
                        . ', so this transfer cannot be reversed. '
                        . 'Both branches must exist and be ACTIVE; reactivate the branch first, then reverse. '
                        . 'Nothing was changed.'
                    );
                }
            }

            // Items aggregated per product (old rows could repeat a
            // product), in deterministic product order.
            $itemStmt = $pdo->prepare("
                SELECT sti.product_id, SUM(sti.quantity) AS quantity,
                       COALESCE(p.name, CONCAT('Product #', sti.product_id)) AS product_name,
                       COALESCE(p.minimum_stock, 5) AS minimum_stock
                FROM stock_transfer_items sti
                LEFT JOIN products p ON p.id = sti.product_id
                WHERE sti.transfer_id = ?
                GROUP BY sti.product_id, p.name, p.minimum_stock
                ORDER BY sti.product_id ASC
            ");
            $itemStmt->execute([$id]);
            $qtyByProduct = [];
            $nameByProduct = [];
            $minStockByProduct = [];
            foreach ($itemStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $qtyByProduct[(int)$row['product_id']] = round((float)$row['quantity'], 2);
                $nameByProduct[(int)$row['product_id']] = (string)$row['product_name'];
                $minStockByProduct[(int)$row['product_id']] = (float)$row['minimum_stock'];
            }
            if ($qtyByProduct === []) {
                throw new \Exception(
                    "TRANSFER_REV_409: Transfer {$transferNumber} has no items, so there is nothing to reverse."
                );
            }

            // Lock branch stock rows (branch id, then product id)
            // and prove the destination still holds the quantity.
            $stockStmt = $pdo->prepare(
                "SELECT current_stock FROM branch_stocks
                 WHERE branch_id = ? AND product_id = ? FOR UPDATE"
            );
            $stockBefore = [];
            foreach ($branchLockOrder as $bid) {
                foreach ($qtyByProduct as $pId => $qty) {
                    $stockStmt->execute([$bid, $pId]);
                    $current = $stockStmt->fetchColumn();
                    $stockBefore[$bid][$pId] = $current === false ? 0.0 : (float)$current;
                }
            }
            foreach ($qtyByProduct as $pId => $qty) {
                $available = $stockBefore[$toBranchId][$pId];
                if ($available + 0.0001 < $qty) {
                    throw new \Exception(
                        "TRANSFER_REV_409: Cannot reverse {$transferNumber}: destination branch stock of "
                        . "{$nameByProduct[$pId]} is only {$available}, but the transfer moved {$qty}. "
                        . 'Some of this stock has already been sold or moved, so exact reversal is impossible. '
                        . 'Nothing was changed.'
                    );
                }
            }

            // Resolve the exact layers to take back.
            $layerStmt = $pdo->prepare("
                SELECT id, product_id, source_batch_id, destination_batch_id,
                       supplier_id, purchase_id, purchase_item_id, batch_number,
                       unit_cost, retail_selling_price, wholesale_selling_price,
                       quantity, received_date
                FROM stock_transfer_batch_layers
                WHERE transfer_id = ?
                ORDER BY product_id ASC, id ASC
                FOR UPDATE
            ");
            $layerStmt->execute([$id]);
            $layers = $layerStmt->fetchAll(PDO::FETCH_ASSOC);
            if ($layers !== []) {
                $layerQtyByProduct = [];
                foreach ($layers as $layer) {
                    $lp = (int)$layer['product_id'];
                    $layerQtyByProduct[$lp] = round(($layerQtyByProduct[$lp] ?? 0) + (float)$layer['quantity'], 2);
                }
                foreach ($qtyByProduct as $pId => $qty) {
                    if (abs(($layerQtyByProduct[$pId] ?? 0) - $qty) > 0.0001) {
                        throw new \Exception(
                            "TRANSFER_REV_409: Cannot reverse {$transferNumber}: the recorded batch layers for "
                            . "{$nameByProduct[$pId]} do not add up to the transferred quantity {$qty}, "
                            . 'so exact reversal is impossible. Nothing was changed.'
                        );
                    }
                }
            } else {
                // Pre-041 transfer: no layer ledger. The destination
                // batches transfer() created are stamped with this
                // transfer number in their notes; they must still be
                // fully intact and sum exactly to the items.
                $productIds = array_keys($qtyByProduct);
                $placeholders = implode(',', array_fill(0, count($productIds), '?'));
                $legacyStmt = $pdo->prepare("
                    SELECT id, product_id, supplier_id, purchase_id, purchase_item_id,
                           batch_number, unit_cost, retail_selling_price,
                           wholesale_selling_price, initial_quantity,
                           remaining_quantity, received_date
                    FROM inventory_batches
                    WHERE branch_id = ? AND product_id IN ({$placeholders})
                      AND notes LIKE 'Transferred from Branch #%'
                      AND LOCATE(?, notes) > 0
                    ORDER BY id ASC
                    FOR UPDATE
                ");
                $legacyStmt->execute(array_merge(
                    [$toBranchId],
                    $productIds,
                    ['(Transfer #' . $transferNumber . ')']
                ));
                $legacyByProduct = [];
                foreach ($legacyStmt->fetchAll(PDO::FETCH_ASSOC) as $batch) {
                    $legacyByProduct[(int)$batch['product_id']][] = $batch;
                }
                foreach ($qtyByProduct as $pId => $qty) {
                    $batches = $legacyByProduct[$pId] ?? [];
                    $initialSum = 0.0;
                    foreach ($batches as $batch) {
                        $initialSum = round($initialSum + (float)$batch['initial_quantity'], 2);
                    }
                    if (abs($initialSum - $qty) > 0.0001) {
                        throw new \Exception(
                            "TRANSFER_REV_409: Cannot reverse {$transferNumber}: the exact batch layers for "
                            . "{$nameByProduct[$pId]} at the destination branch could not be identified "
                            . "(found {$initialSum} of {$qty}). The stock may already have been sold, moved "
                            . 'or adjusted, so exact reversal is impossible. Nothing was changed.'
                        );
                    }
                    foreach ($batches as $batch) {
                        if (abs((float)$batch['remaining_quantity'] - (float)$batch['initial_quantity']) > 0.0001) {
                            throw new \Exception(
                                "TRANSFER_REV_409: Cannot reverse {$transferNumber}: batch {$batch['batch_number']} "
                                . "of {$nameByProduct[$pId]} at the destination branch has "
                                . "{$batch['remaining_quantity']} left of the {$batch['initial_quantity']} that arrived. "
                                . 'Some of this stock has already been sold or moved, so exact reversal is '
                                . 'impossible. Nothing was changed.'
                            );
                        }
                        $layers[] = [
                            'product_id' => $pId,
                            'source_batch_id' => null,
                            'destination_batch_id' => (int)$batch['id'],
                            'supplier_id' => $batch['supplier_id'],
                            'purchase_id' => $batch['purchase_id'],
                            'purchase_item_id' => $batch['purchase_item_id'],
                            'batch_number' => $batch['batch_number'],
                            'unit_cost' => $batch['unit_cost'],
                            'retail_selling_price' => $batch['retail_selling_price'],
                            'wholesale_selling_price' => $batch['wholesale_selling_price'],
                            'quantity' => $batch['initial_quantity'],
                            'received_date' => $batch['received_date'],
                        ];
                    }
                }
            }

            // Lock every involved batch (destination layers and the
            // original source batches) in id order, then validate
            // the destination layers are still whole.
            $batchIds = [];
            foreach ($layers as $layer) {
                if ($layer['destination_batch_id'] !== null) {
                    $batchIds[(int)$layer['destination_batch_id']] = true;
                }
                if ($layer['source_batch_id'] !== null) {
                    $batchIds[(int)$layer['source_batch_id']] = true;
                }
            }
            $batchById = [];
            if ($batchIds !== []) {
                $ids = array_keys($batchIds);
                sort($ids);
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $batchLockStmt = $pdo->prepare("
                    SELECT id, product_id, branch_id, batch_number, unit_cost, remaining_quantity
                    FROM inventory_batches WHERE id IN ({$placeholders})
                    ORDER BY id ASC FOR UPDATE
                ");
                $batchLockStmt->execute($ids);
                foreach ($batchLockStmt->fetchAll(PDO::FETCH_ASSOC) as $batch) {
                    $batchById[(int)$batch['id']] = $batch;
                }
            }
            $destDeductByBatch = [];
            $weightedCostByProduct = [];
            foreach ($layers as $layer) {
                $pId = (int)$layer['product_id'];
                $layerQty = round((float)$layer['quantity'], 2);
                $destId = $layer['destination_batch_id'] !== null
                    ? (int)$layer['destination_batch_id'] : 0;
                $dest = $batchById[$destId] ?? null;
                if ($dest === null
                    || (int)$dest['product_id'] !== $pId
                    || (int)$dest['branch_id'] !== $toBranchId) {
                    throw new \Exception(
                        "TRANSFER_REV_409: Cannot reverse {$transferNumber}: a batch layer of "
                        . "{$nameByProduct[$pId]} is missing at the destination branch. "
                        . 'The stock may already have been sold, moved or deleted, so exact reversal '
                        . 'is impossible. Nothing was changed.'
                    );
                }
                if ((string)$dest['batch_number'] !== (string)$layer['batch_number']
                    || abs((float)$dest['unit_cost'] - (float)$layer['unit_cost']) > 0.00005) {
                    throw new \Exception(
                        "TRANSFER_REV_409: Cannot reverse {$transferNumber}: batch {$layer['batch_number']} of "
                        . "{$nameByProduct[$pId]} at the destination branch no longer has its original cost, "
                        . 'so exact reversal is impossible. Nothing was changed.'
                    );
                }
                $destDeductByBatch[$destId] = round(($destDeductByBatch[$destId] ?? 0) + $layerQty, 2);
                if ($destDeductByBatch[$destId] > (float)$dest['remaining_quantity'] + 0.0001) {
                    throw new \Exception(
                        "TRANSFER_REV_409: Cannot reverse {$transferNumber}: batch {$dest['batch_number']} of "
                        . "{$nameByProduct[$pId]} at the destination branch has only "
                        . "{$dest['remaining_quantity']} left, but the transfer brought {$layerQty}. "
                        . 'Some of this stock has already been sold or moved, so exact reversal is '
                        . 'impossible. Nothing was changed.'
                    );
                }
                $weightedCostByProduct[$pId] = ($weightedCostByProduct[$pId] ?? 0)
                    + $layerQty * (float)$layer['unit_cost'];
            }

            // All checks passed: write the reversal.
            $reversalNotes = "Reversal of transfer {$transferNumber}"
                . ($reason !== '' ? ". Reason: {$reason}" : '');
            $insRev = $pdo->prepare("
                INSERT INTO stock_transfers (
                    transfer_number, from_branch_id, to_branch_id, transfer_date,
                    status, reversal_of_id, notes, created_by
                ) VALUES (?, ?, ?, NOW(), 'COMPLETED', ?, ?, ?)
            ");
            $insRev->execute([
                'REV-TMP-' . bin2hex(random_bytes(8)),
                $toBranchId, $fromBranchId, $id, $reversalNotes, $session['userId'],
            ]);
            $reversalId = (int)$pdo->lastInsertId();
            $reversalNumber = 'REV-' . date('Ymd') . '-' . sprintf('%06d', $reversalId);
            $pdo->prepare("UPDATE stock_transfers SET transfer_number = ? WHERE id = ?")
                ->execute([$reversalNumber, $reversalId]);

            $insRevItem = $pdo->prepare("
                INSERT INTO stock_transfer_items (transfer_id, product_id, quantity)
                VALUES (?, ?, ?)
            ");
            $deductDest = $pdo->prepare("
                UPDATE branch_stocks SET current_stock = current_stock - ?
                WHERE branch_id = ? AND product_id = ?
            ");
            // L-13: a recreated source row inherits the product
            // threshold (0 stays 0), not a hard-coded 5.
            $addSource = $pdo->prepare("
                INSERT INTO branch_stocks (branch_id, product_id, current_stock, minimum_stock)
                VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE current_stock = current_stock + VALUES(current_stock)
            ");
            foreach ($qtyByProduct as $pId => $qty) {
                $insRevItem->execute([$reversalId, $pId, $qty]);
                $deductDest->execute([$qty, $toBranchId, $pId]);
                $addSource->execute([$fromBranchId, $pId, $qty, $minStockByProduct[$pId] ?? 5.0]);
            }

            $batchDec = $pdo->prepare(
                "UPDATE inventory_batches SET remaining_quantity = remaining_quantity - ? WHERE id = ?"
            );
            $batchInc = $pdo->prepare(
                "UPDATE inventory_batches SET remaining_quantity = remaining_quantity + ? WHERE id = ?"
            );
            $batchIns = $pdo->prepare("
                INSERT INTO inventory_batches (
                    product_id, branch_id, supplier_id, purchase_id, purchase_item_id,
                    batch_number, unit_cost, retail_selling_price, wholesale_selling_price,
                    initial_quantity, remaining_quantity, received_date, notes
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $layerIns = $pdo->prepare("
                INSERT INTO stock_transfer_batch_layers (
                    transfer_id, product_id, source_batch_id, destination_batch_id,
                    supplier_id, purchase_id, purchase_item_id, batch_number,
                    unit_cost, retail_selling_price, wholesale_selling_price,
                    quantity, received_date
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            // L-12: batch audit rows for the reversal too
            // (destination TRANSFER_OUT, restored TRANSFER_IN,
            // reference = reversal transfer id), mirroring
            // transfer(). Running remaining quantities are tracked
            // because several layers can hit the same batch.
            $batchTxIns = $pdo->prepare("
                INSERT INTO inventory_batch_transactions (
                    batch_id, transaction_type, reference_type, reference_id,
                    quantity, unit_cost, unit_price, remaining_quantity_after
                ) VALUES (?, ?, 'TRANSFER', ?, ?, ?, ?, ?)
            ");
            $batchRemainingAfter = [];
            foreach ($batchById as $bid => $bRow) {
                $batchRemainingAfter[$bid] = (float)$bRow['remaining_quantity'];
            }
            // Snapshot references (supplier/purchase) may have been
            // deleted since the transfer; restore them only when
            // they still exist, never fail the reversal on an FK.
            $refCache = [];
            $validRef = function (string $table, mixed $refId) use ($pdo, &$refCache): ?int {
                if ($refId === null || (int)$refId <= 0) {
                    return null;
                }
                $refId = (int)$refId;
                $key = $table . ':' . $refId;
                if (!array_key_exists($key, $refCache)) {
                    $stmt = $pdo->prepare("SELECT id FROM {$table} WHERE id = ?");
                    $stmt->execute([$refId]);
                    $refCache[$key] = $stmt->fetchColumn() !== false;
                }
                return $refCache[$key] ? $refId : null;
            };

            foreach ($layers as $layer) {
                $pId = (int)$layer['product_id'];
                $layerQty = round((float)$layer['quantity'], 2);
                $destId = (int)$layer['destination_batch_id'];
                $batchDec->execute([$layerQty, $destId]);
                $batchRemainingAfter[$destId] = round(
                    ($batchRemainingAfter[$destId] ?? 0) - $layerQty, 2
                );
                $batchTxIns->execute([
                    $destId, 'TRANSFER_OUT', $reversalId, -$layerQty,
                    round((float)$layer['unit_cost'], 4),
                    (float)$layer['retail_selling_price'],
                    $batchRemainingAfter[$destId],
                ]);

                $sourceId = $layer['source_batch_id'] !== null
                    ? (int)$layer['source_batch_id'] : 0;
                $source = $batchById[$sourceId] ?? null;
                if ($source !== null
                    && (int)$source['product_id'] === $pId
                    && (int)$source['branch_id'] === $fromBranchId
                    && (string)$source['batch_number'] === (string)$layer['batch_number']
                    && abs((float)$source['unit_cost'] - (float)$layer['unit_cost']) <= 0.00005) {
                    // The original source batch is still there:
                    // put the quantity back into that exact layer.
                    $batchInc->execute([$layerQty, $sourceId]);
                    $restoredId = $sourceId;
                    $batchRemainingAfter[$restoredId] = round(
                        ($batchRemainingAfter[$restoredId] ?? 0) + $layerQty, 2
                    );
                } else {
                    $batchIns->execute([
                        $pId, $fromBranchId,
                        $validRef('suppliers', $layer['supplier_id']),
                        $validRef('purchases', $layer['purchase_id']),
                        $validRef('purchase_items', $layer['purchase_item_id']),
                        $layer['batch_number'], $layer['unit_cost'],
                        $layer['retail_selling_price'], $layer['wholesale_selling_price'],
                        $layerQty, $layerQty, $layer['received_date'],
                        "Restored by reversal {$reversalNumber} of original transfer "
                        . "{$transferNumber} from Branch #{$toBranchId}",
                    ]);
                    $restoredId = (int)$pdo->lastInsertId();
                    $batchRemainingAfter[$restoredId] = $layerQty;
                }
                $batchTxIns->execute([
                    $restoredId, 'TRANSFER_IN', $reversalId, $layerQty,
                    round((float)$layer['unit_cost'], 4),
                    (float)$layer['retail_selling_price'],
                    $batchRemainingAfter[$restoredId],
                ]);
                $layerIns->execute([
                    $reversalId, $pId, $destId, $restoredId,
                    $layer['supplier_id'], $layer['purchase_id'], $layer['purchase_item_id'],
                    $layer['batch_number'], $layer['unit_cost'],
                    $layer['retail_selling_price'], $layer['wholesale_selling_price'],
                    $layerQty, $layer['received_date'],
                ]);
            }

            $invTx = $pdo->prepare("
                INSERT INTO inventory_transactions (
                    product_id, transaction_type, reference_type, reference_id,
                    quantity, unit_cost, stock_before, stock_after, notes, created_by, branch_id
                ) VALUES (?, ?, 'TRANSFER', ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            foreach ($qtyByProduct as $pId => $qty) {
                $unitCost = $qty > 0
                    ? round(($weightedCostByProduct[$pId] ?? 0) / $qty, 4) : 0.0;
                $destBefore = $stockBefore[$toBranchId][$pId];
                $sourceBefore = $stockBefore[$fromBranchId][$pId];
                $invTx->execute([
                    $pId, 'ADJUSTMENT_OUT', $reversalId, -$qty, $unitCost,
                    $destBefore, $destBefore - $qty,
                    "Reversal {$reversalNumber} of transfer {$transferNumber}: "
                    . "returned to Branch #{$fromBranchId}",
                    $session['userId'], $toBranchId,
                ]);
                $invTx->execute([
                    $pId, 'ADJUSTMENT_IN', $reversalId, $qty, $unitCost,
                    $sourceBefore, $sourceBefore + $qty,
                    "Reversal {$reversalNumber} of transfer {$transferNumber}: "
                    . "restored from Branch #{$toBranchId}",
                    $session['userId'], $fromBranchId,
                ]);
            }

            $markReversed = $pdo->prepare("
                UPDATE stock_transfers
                SET status = 'REVERSED', reversed_at = NOW(), reversed_by = ?
                WHERE id = ? AND status = 'COMPLETED' AND reversed_at IS NULL
            ");
            $markReversed->execute([(int)$session['userId'], $id]);
            if ($markReversed->rowCount() !== 1) {
                throw new \Exception(
                    "TRANSFER_REV_409: Transfer {$transferNumber} has already been reversed. "
                    . 'It cannot be reversed again.'
                );
            }
            $reversedAtStmt = $pdo->prepare(
                "SELECT reversed_at FROM stock_transfers WHERE id = ?"
            );
            $reversedAtStmt->execute([$id]);
            $reversedAt = $reversedAtStmt->fetchColumn();

            // Direct audit insert (not Auth::logAudit, which
            // swallows failures) so the audit row commits or rolls
            // back with the reversal itself.
            $pdo->prepare(
                'INSERT INTO audit_logs (user_id, action, module, record_id, details, ip_address)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([
                (int)$session['userId'],
                'BRANCH_TRANSFER_REVERSAL',
                'Branches',
                $id,
                "Reversed transfer {$transferNumber} (Branch #{$fromBranchId} to Branch #{$toBranchId}) "
                . "as reversal {$reversalNumber}"
                . ($reason !== '' ? ". Reason: {$reason}" : ''),
                substr($request->getClientIp(), 0, 45),
            ]);

            Database::commit();
            Response::success([
                'transfer_id' => $id,
                'transfer_number' => $transferNumber,
                'status' => 'REVERSED',
                'reversed_at' => $reversedAt !== false ? $reversedAt : null,
                'reversal_id' => $reversalId,
                'reversal_number' => $reversalNumber,
            ], "Transfer {$transferNumber} reversed successfully as {$reversalNumber}. "
                . 'Stock and batch layers are restored to the source branch.');
        } catch (\Throwable $e) {
            Database::rollBack();
            $msg = $e->getMessage();
            if (str_starts_with($msg, 'TRANSFER_REV_404: ')) {
                Response::error(substr($msg, strlen('TRANSFER_REV_404: ')), 404);
                return;
            }
            if (str_starts_with($msg, 'TRANSFER_REV_409: ')) {
                Response::error(substr($msg, strlen('TRANSFER_REV_409: ')), 409);
                return;
            }
            error_log('Failed to reverse stock transfer: ' . $msg);
            if ($e instanceof \PDOException && (string)$e->getCode() === '23000') {
                Response::error(
                    'This transfer has already been reversed. It cannot be reversed again.',
                    409
                );
                return;
            }
            if ($e instanceof \PDOException && isset($e->errorInfo[1])
                && in_array((int)$e->errorInfo[1], [1205, 1213], true)) {
                Response::error('Stock is being updated by another operation. Please retry the reversal.', 409);
                return;
            }
            Response::error('Unable to reverse this transfer. Nothing was changed. Please try again.', 500);
        }
    }

    /**
     * GET /api/branches/transfers
     */
    public function transfersList(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $pdo = Database::getConnection();

        // BE-13: was a silent LIMIT 100 with an N+1 item query per
        // transfer. Same default page (100, newest first) so the UI
        // is unchanged, but limit/offset + top-level total make the
        // rest reachable, and items load in one query.
        $limit = max(1, min(1000, (int)($request->query('limit', 100))));
        $offset = max(0, (int)($request->query('offset', 0)));
        $total = (int)$pdo->query("SELECT COUNT(*) FROM stock_transfers")->fetchColumn();

        $stmt = $pdo->prepare("
            SELECT
                st.id, st.transfer_number, st.from_branch_id, st.to_branch_id,
                st.transfer_date, st.status, st.reversal_of_id, st.reversed_at,
                st.reversed_by, st.notes, st.created_by, st.created_at,
                b1.name as from_branch_name,
                b2.name as to_branch_name,
                u.name as created_by_name,
                ru.name as reversed_by_name,
                rev.id as reversal_id,
                rev.transfer_number as reversal_number,
                orig.transfer_number as original_transfer_number,
                (SELECT COUNT(*) FROM stock_transfer_items WHERE transfer_id = st.id) as items_count,
                (SELECT COALESCE(SUM(quantity), 0) FROM stock_transfer_items WHERE transfer_id = st.id) as total_units
            FROM stock_transfers st
            LEFT JOIN branches b1 ON st.from_branch_id = b1.id
            LEFT JOIN branches b2 ON st.to_branch_id = b2.id
            LEFT JOIN users u ON st.created_by = u.id
            LEFT JOIN users ru ON st.reversed_by = ru.id
            LEFT JOIN stock_transfers rev ON rev.reversal_of_id = st.id
            LEFT JOIN stock_transfers orig ON orig.id = st.reversal_of_id
            ORDER BY st.transfer_date DESC, st.id DESC
            LIMIT :limit OFFSET :offset
        ");
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $transfers = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // OPS-04: one IN query for all transfer items (was N+1).
        $itemsByTransfer = [];
        if ($transfers !== []) {
            $transferIds = array_map(static fn($t) => (int)$t['id'], $transfers);
            $placeholders = implode(',', array_fill(0, count($transferIds), '?'));
            $itemStmt = $pdo->prepare("
                SELECT
                    sti.id, sti.transfer_id, sti.product_id, sti.quantity, sti.created_at,
                    p.name as product_name,
                    p.sku,
                    p.unit
                FROM stock_transfer_items sti
                LEFT JOIN products p ON sti.product_id = p.id
                WHERE sti.transfer_id IN ({$placeholders})
                ORDER BY sti.transfer_id ASC, sti.id ASC
            ");
            $itemStmt->execute($transferIds);
            foreach ($itemStmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
                $itemsByTransfer[(int)$item['transfer_id']][] = $item;
            }
        }
        foreach ($transfers as &$t) {
            $t['items'] = $itemsByTransfer[(int)$t['id']] ?? [];
        }
        unset($t);

        Response::success($transfers, '', 200, [
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
        ]);
    }
}
