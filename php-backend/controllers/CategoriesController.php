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
        if (!$isPublic) {
            Auth::requireAuth($request);
        }
        $pdo = Database::getConnection();

        $stmt = $pdo->query("
            SELECT 
                c.*,
                (SELECT COUNT(*) FROM products WHERE category_id = c.id) as products_count
            FROM categories c
            ORDER BY c.name ASC
        ");
        $categories = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Fetch subcategories
        $subStmt = $pdo->query("
            SELECT 
                sc.*,
                (SELECT COUNT(*) FROM products WHERE subcategory_id = sc.id) as products_count
            FROM subcategories sc
            ORDER BY sc.name ASC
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
            Response::error('Category name is required.', 400);
            return;
        }
        if ($code === '') {
            $code = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $name), 0, 10)) ?: 'CAT';
        }

        $pdo = Database::getConnection();
        try {
            $stmt = $pdo->prepare("INSERT INTO categories (name, code, description) VALUES (?, ?, ?)");
            $stmt->execute([$name, $code, $description]);
        } catch (\PDOException $e) {
            Response::error('Category name or code already exists.', 409);
            return;
        }
        $id = (int)$pdo->lastInsertId();

        Auth::logAudit($session['userId'], 'CREATE_CATEGORY', 'Categories', $id, "Created category: {$name}", $request->getClientIp());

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
            Response::error('Category name is required.', 400);
            return;
        }

        $pdo = Database::getConnection();
        try {
            if ($code !== '') {
                $stmt = $pdo->prepare("UPDATE categories SET name = ?, code = ?, description = ? WHERE id = ?");
                $stmt->execute([$name, $code, $description, $id]);
            } else {
                $stmt = $pdo->prepare("UPDATE categories SET name = ?, description = ? WHERE id = ?");
                $stmt->execute([$name, $description, $id]);
            }
        } catch (\PDOException $e) {
            Response::error('Category name or code already exists.', 409);
            return;
        }

        Auth::logAudit($session['userId'], 'UPDATE_CATEGORY', 'Categories', $id, "Updated category: {$name}", $request->getClientIp());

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

        $check = $pdo->prepare("SELECT COUNT(*) FROM products WHERE category_id = ?");
        $check->execute([$id]);
        if ((int)$check->fetchColumn() > 0) {
            Response::error('Cannot delete category containing products. Reassign or delete products first.', 400);
            return;
        }

        $pdo->prepare("DELETE FROM subcategories WHERE category_id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM categories WHERE id = ?")->execute([$id]);

        Auth::logAudit($session['userId'], 'DELETE_CATEGORY', 'Categories', $id, "Deleted category ID: {$id}", $request->getClientIp());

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
            Response::error('Subcategory name is required.', 400);
            return;
        }

        $pdo = Database::getConnection();
        // subcategories has no description column in database.sql or any
        // migration 001-016 (only id, category_id, name, created_at);
        // inserting one made every subcategory add fail with a 500.
        // A description sent by the client is accepted and ignored.
        $categoryCheck = $pdo->prepare("SELECT id FROM categories WHERE id = ?");
        $categoryCheck->execute([$categoryId]);
        if (!$categoryCheck->fetch(PDO::FETCH_ASSOC)) {
            Response::error('Category not found.', 404);
            return;
        }
        $stmt = $pdo->prepare("INSERT INTO subcategories (category_id, name) VALUES (?, ?)");
        $stmt->execute([$categoryId, $name]);
        $id = (int)$pdo->lastInsertId();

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
        $pdo->prepare("UPDATE products SET subcategory_id = NULL WHERE subcategory_id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM subcategories WHERE id = ?")->execute([$id]);

        Response::success(null, 'Subcategory deleted successfully');
    }
}
