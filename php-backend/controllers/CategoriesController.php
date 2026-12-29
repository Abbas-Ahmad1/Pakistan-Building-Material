<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use PDO;

class CategoriesController
{
    /**
     * GET /api/categories
     */
    public function index(Request $request, array $params = []): void
    {
        // Public storefront: no token at all => read-only category list.
        // A present-but-invalid token still gets 401 (see ProductsController).
        $isPublic = !$request->getBearerToken();
        if ($isPublic) {
            Auth::throttlePublic($request, 'categories');
        } else {
            Auth::requireAuth($request);
        }
        $pdo = Database::getConnection();

        // SEC-06: public counts must match the public product list
        // (active + show_on_storefront=1) so hidden POS-only products
        // do not leak the size of the internal catalogue. Signed-in
        // staff still see the full count.
        $publicOnly = $isPublic ? " AND status = 'active' AND show_on_storefront = 1" : '';
        $stmt = $pdo->query("
            SELECT
                c.*,
                (SELECT COUNT(*) FROM products WHERE category_id = c.id{$publicOnly}) as products_count
            FROM categories c
            ORDER BY c.name ASC
            LIMIT 1000
        ");
        $categories = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Fetch subcategories
        $subStmt = $pdo->query("
            SELECT
                sc.*,
                (SELECT COUNT(*) FROM products WHERE subcategory_id = sc.id{$publicOnly}) as products_count
            FROM subcategories sc
            ORDER BY sc.name ASC
            LIMIT 1000
        ");
        $subcategories = $subStmt->fetchAll(PDO::FETCH_ASSOC);

        $subMap = [];
        foreach ($subcategories as $sc) {
            $subMap[$sc['category_id']][] = [
                'id'             => (int)$sc['id'],
                'name'           => $sc['name'],
                'description'    => $sc['description'] ?? null,
                'products_count' => (int)$sc['products_count'],
            ];
        }

        foreach ($categories as &$c) {
            $c['id'] = (int)$c['id'];
            $c['products_count'] = (int)$c['products_count'];
            $c['subcategories'] = $subMap[$c['id']] ?? [];
        }

        if ($isPublic) {
            // Minimal public shape: no timestamps/internal columns.
            $categories = array_map(static fn(array $c): array => [
                'id'             => $c['id'],
                'name'           => $c['name'],
                'code'           => $c['code'] ?? null,
                'description'    => $c['description'] ?? null,
                'products_count' => $c['products_count'],
                'subcategories'  => $c['subcategories'],
            ], $categories);
        }

        Response::success($categories);
    }

    /**
     * POST /api/categories
     */
    public function store(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        $name = trim((string)$request->body('name', ''));
        $code = strtoupper(trim((string)$request->body('code', '')));
        $description = trim((string)$request->body('description', '')) ?: null;

        if ($name === '') {
            Response::error('Category name is required.', 422);
            return;
        }
        if ($code === '') {
            $code = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $name), 0, 10)) ?: 'CAT';
        }

        $pdo = Database::getConnection();
        Database::beginTransaction();
        try {
            $stmt = $pdo->prepare("INSERT INTO categories (name, code, description) VALUES (?, ?, ?)");
            $stmt->execute([$name, $code, $description]);
            $id = (int)$pdo->lastInsertId();
            Auth::logAudit($session['userId'], 'CREATE_CATEGORY', 'Categories', $id, "Created category: {$name}", $request->getClientIp());
            Database::commit();
        } catch (\PDOException $e) {
            Database::rollBack();
            Response::error('Category name or code already exists.', 409);
            return;
        } catch (\Throwable $e) {
            Database::rollBack();
            error_log('Failed to create category: ' . $e->getMessage());
            Response::error('Unable to create category. Please try again.', 500);
            return;
        }

        Response::success(['id' => $id, 'name' => $name], 'Category created successfully', 201);
    }

    /**
     * PUT /api/categories/{id}
     */
    public function update(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);

        $name = trim((string)$request->body('name', ''));
        $code = strtoupper(trim((string)$request->body('code', '')));
        $description = trim((string)$request->body('description', '')) ?: null;

        if ($name === '') {
            Response::error('Category name is required.', 422);
            return;
        }

        $pdo = Database::getConnection();
        Database::beginTransaction();
        try {
            if ($code !== '') {
                $stmt = $pdo->prepare("UPDATE categories SET name = ?, code = ?, description = ? WHERE id = ?");
                $stmt->execute([$name, $code, $description, $id]);
            } else {
                $stmt = $pdo->prepare("UPDATE categories SET name = ?, description = ? WHERE id = ?");
                $stmt->execute([$name, $description, $id]);
            }
            Auth::logAudit($session['userId'], 'UPDATE_CATEGORY', 'Categories', $id, "Updated category: {$name}", $request->getClientIp());
            Database::commit();
        } catch (\PDOException $e) {
            Database::rollBack();
            Response::error('Category name or code already exists.', 409);
            return;
        } catch (\Throwable $e) {
            Database::rollBack();
            error_log('Failed to update category: ' . $e->getMessage());
            Response::error('Unable to update category. Please try again.', 500);
            return;
        }

        Response::success(null, 'Category updated successfully');
    }

    /**
     * DELETE /api/categories/{id}
     */
    public function destroy(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);

        $pdo = Database::getConnection();
        Database::beginTransaction();
        try {
            $catStmt = $pdo->prepare("SELECT name FROM categories WHERE id = ? FOR UPDATE");
            $catStmt->execute([$id]);
            $category = $catStmt->fetch(PDO::FETCH_ASSOC);
            if (!$category) {
                Database::rollBack();
                Response::error('Category not found.', 404);
                return;
            }
            $check = $pdo->prepare("SELECT COUNT(*) FROM products WHERE category_id = ?");
            $check->execute([$id]);
            if ((int)$check->fetchColumn() > 0) {
                Database::rollBack();
                Response::error('Cannot delete category containing products. Reassign or delete products first.', 409);
                return;
            }
            $pdo->prepare("DELETE FROM subcategories WHERE category_id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM categories WHERE id = ?")->execute([$id]);
            $pdo->prepare(
                'INSERT INTO audit_logs (user_id, action, module, record_id, details, ip_address)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([
                (int)$session['userId'], 'DELETE_CATEGORY', 'Categories', $id,
                "Deleted category ID: {$id} ({$category['name']})",
                substr($request->getClientIp(), 0, 45),
            ]);
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            error_log('Failed to delete category: ' . $e->getMessage());
            Response::error('Unable to delete category. Please try again.', 500);
            return;
        }

        Response::success(null, 'Category deleted successfully');
    }

    /**
     * POST /api/categories/{id}/subcategories
     */
    public function storeSubcategory(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $categoryId = (int)($params['id'] ?? 0);

        $name = trim((string)$request->body('name', ''));

        if ($name === '') {
            Response::error('Subcategory name is required.', 422);
            return;
        }

        $pdo = Database::getConnection();
        // subcategories has no description column in database.sql or any
        // migration 001-016 (only id, category_id, name, created_at);
        // inserting one made every subcategory add fail with a 500.
        // A description sent by the client is accepted and ignored.
        // BE-05: subcategory + audit in one transaction.
        Database::beginTransaction();
        try {
            $categoryCheck = $pdo->prepare("SELECT id FROM categories WHERE id = ? FOR UPDATE");
            $categoryCheck->execute([$categoryId]);
            if (!$categoryCheck->fetch(PDO::FETCH_ASSOC)) {
                Database::rollBack();
                Response::error('Category not found.', 404);
                return;
            }
            $stmt = $pdo->prepare("INSERT INTO subcategories (category_id, name) VALUES (?, ?)");
            $stmt->execute([$categoryId, $name]);
            $id = (int)$pdo->lastInsertId();
            Auth::logAudit(
                $session['userId'], 'CREATE_SUBCATEGORY', 'Categories', $id,
                "Created subcategory: {$name} (category {$categoryId})",
                $request->getClientIp()
            );
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            error_log('Failed to create subcategory: ' . $e->getMessage());
            Response::error('Unable to create subcategory. Please try again.', 500);
            return;
        }

        Response::success(['id' => $id, 'name' => $name], 'Subcategory added successfully', 201);
    }

    /**
     * DELETE /api/categories/subcategories/{id}
     */
    public function destroySubcategory(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);

        $pdo = Database::getConnection();
        Database::beginTransaction();
        try {
            $subStmt = $pdo->prepare("SELECT name, category_id FROM subcategories WHERE id = ? FOR UPDATE");
            $subStmt->execute([$id]);
            $subcategory = $subStmt->fetch(PDO::FETCH_ASSOC);
            if (!$subcategory) {
                Database::rollBack();
                Response::error('Subcategory not found.', 404);
                return;
            }
            $pdo->prepare("UPDATE products SET subcategory_id = NULL WHERE subcategory_id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM subcategories WHERE id = ?")->execute([$id]);
            $pdo->prepare(
                'INSERT INTO audit_logs (user_id, action, module, record_id, details, ip_address)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([
                (int)$session['userId'], 'DELETE_SUBCATEGORY', 'Categories', $id,
                "Deleted subcategory ID: {$id} ({$subcategory['name']}, category {$subcategory['category_id']})",
                substr($request->getClientIp(), 0, 45),
            ]);
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            error_log('Failed to delete subcategory: ' . $e->getMessage());
            Response::error('Unable to delete subcategory. Please try again.', 500);
            return;
        }

        Response::success(null, 'Subcategory deleted successfully');
    }
}
