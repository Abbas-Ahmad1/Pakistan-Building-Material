<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Idempotency;
use App\Core\InputValidation;
use App\Core\ImageUrl;
use App\Core\InventoryBatchHelper;
use App\Core\Request;
use App\Core\Response;
use App\Core\SearchHelper;
use PDO;

class ProductsController
{
    /**
     * M-11: the only units a product may be created with or
     * changed to. Mirrors UNITS in
     * src/components/products/ProductFormModal.tsx (and the
     * ProductUnit type). There is no unit conversion: different
     * units are different products, so an unknown unit is
     * rejected instead of being stored and reinterpreted later.
     */
    private const ALLOWED_UNITS = [
        'Piece', 'Box', 'Bag', 'Meter', 'Feet',
        'Kg', 'Ton', 'Liter', 'Set', 'Roll',
    ];

    /** Canonical allowed unit for $unit (case-insensitive), or null. */
    private static function canonicalUnit(string $unit): ?string
    {
        foreach (self::ALLOWED_UNITS as $allowed) {
            if (strcasecmp(trim($unit), $allowed) === 0) {
                return $allowed;
            }
        }
        return null;
    }

    private static function invalidUnitMessage(string $unit): string
    {
        return "Unit '{$unit}' is not allowed. Allowed units are: "
            . implode(', ', self::ALLOWED_UNITS) . '.';
    }

    /**
     * L-13: strict non-negative decimal field. Returns null for
     * bool/array/object, non-numeric text ('100abc'), INF/NAN, a
     * negative value, more than $decimals decimal places, or a
     * value beyond the column maximum, so the caller answers a
     * clear 422 instead of the old (float) cast silently storing
     * 0 / a truncated value, or the database answering 500.
     * Absent/null/'' is the caller's default decision, not here.
     */
    private static function decimalField(mixed $value, int $decimals, float $max): ?float
    {
        if (is_int($value) || is_float($value)) {
            if (!is_finite((float)$value)) {
                return null;
            }
            $number = (float)$value;
            if (abs($number - round($number, $decimals)) > 0.0000001) {
                return null;
            }
        } elseif (is_string($value)
            && preg_match('/^[0-9]{1,12}(?:\.[0-9]{1,' . $decimals . '})?$/', trim($value)) === 1) {
            $number = (float)trim($value);
        } else {
            return null;
        }
        return ($number >= 0 && $number <= $max) ? round($number, $decimals) : null;
    }

    /**
     * Optional foreign-key id: [true, null] for absent/null/''/0
     * (the form sends null or '' for "none"), [true, id] for a
     * positive id, [false, null] for anything else ('abc', -1,
     * 1.5, array) so the caller 422s instead of an FK 500.
     *
     * @return array{0: bool, 1: ?int}
     */
    private static function optionalId(mixed $value): array
    {
        if ($value === null || $value === '' || $value === 0 || $value === '0') {
            return [true, null];
        }
        $id = InputValidation::positiveId($value);
        return $id !== null ? [true, $id] : [false, null];
    }

    /**
     * L-13: category / subcategory / supplier must exist, and a
     * subcategory must belong to the chosen category. Before,
     * a mismatched pair (or a non-existent id) was stored as-is
     * or failed on the FK as a 500. Returns an English error
     * message, or null when the combination is valid.
     */
    private static function catalogRefError(
        PDO $pdo, int $categoryId, ?int $subcategoryId, ?int $supplierId,
        bool $supplierAssignmentIsNew = true
    ): ?string {
        $stmt = $pdo->prepare("SELECT id FROM categories WHERE id = ?");
        $stmt->execute([$categoryId]);
        if (!$stmt->fetchColumn()) {
            return 'Selected category does not exist.';
        }
        if ($subcategoryId !== null) {
            $stmt = $pdo->prepare("SELECT category_id FROM subcategories WHERE id = ?");
            $stmt->execute([$subcategoryId]);
            $subCategoryId = $stmt->fetchColumn();
            if ($subCategoryId === false) {
                return 'Selected subcategory does not exist.';
            }
            if ((int)$subCategoryId !== $categoryId) {
                return 'Selected subcategory does not belong to the selected category. '
                    . 'Choose a subcategory of that category, or change the category.';
            }
        }
        if ($supplierId !== null) {
            $stmt = $pdo->prepare("SELECT status FROM suppliers WHERE id = ?");
            $stmt->execute([$supplierId]);
            $supplierStatus = $stmt->fetchColumn();
            if ($supplierStatus === false) {
                return 'Selected supplier does not exist.';
            }
            // S-25: an INACTIVE supplier cannot be newly assigned
            // to a product. Keeping the supplier a product already
            // had (update with no supplier change) stays allowed,
            // so inactivating a supplier never traps product edits.
            if ($supplierAssignmentIsNew
                && strtoupper((string)$supplierStatus) !== 'ACTIVE') {
                return 'Selected supplier is INACTIVE. Reactivate the supplier first, or choose an active supplier.';
            }
        }
        return null;
    }

    /**
     * L-13: SKU/barcode uniqueness plus the ambiguity guard.
     * POS search matches barcode first, then SKU, so a barcode
     * equal to another product's SKU (or a SKU equal to another
     * product's barcode, or a product whose own SKU equals its
     * barcode) makes a scan resolve to the wrong product.
     * Comparisons use the column collation (case-insensitive),
     * matching search. $enforceAmbiguity is false on update when
     * neither value changed, so a legacy cross-match does not
     * trap unrelated edits; fixing either value re-enables it.
     * Returns [message, httpCode] or null when clean.
     *
     * @return array{0: string, 1: int}|null
     */
    private static function skuBarcodeError(
        PDO $pdo, string $sku, ?string $barcode,
        ?int $excludeId, bool $enforceAmbiguity
    ): ?array {
        if ($enforceAmbiguity && $barcode !== null
            && strcasecmp($sku, $barcode) === 0) {
            return ['SKU and barcode cannot be the same value; a POS scan would be ambiguous. '
                . 'Use a different barcode, or leave the barcode empty.', 422];
        }
        $excludeSql = $excludeId !== null ? ' AND id != ?' : '';
        $excludeBind = $excludeId !== null ? [$excludeId] : [];
        $checks = [
            ["SELECT id FROM products WHERE sku = ?{$excludeSql}",
                array_merge([$sku], $excludeBind),
                'A product with this SKU already exists.'],
        ];
        if ($barcode !== null) {
            $checks[] = ["SELECT id FROM products WHERE barcode = ?{$excludeSql}",
                array_merge([$barcode], $excludeBind),
                'A product with this Barcode already exists.'];
            if ($enforceAmbiguity) {
                $checks[] = ["SELECT id FROM products WHERE sku = ?{$excludeSql}",
                    array_merge([$barcode], $excludeBind),
                    'This barcode is already used as another product\'s SKU; a POS scan would be ambiguous. '
                    . 'Use a different barcode.'];
                $checks[] = ["SELECT id FROM products WHERE barcode = ?{$excludeSql}",
                    array_merge([$sku], $excludeBind),
                    'This SKU is already used as another product\'s barcode; a POS scan would be ambiguous. '
                    . 'Use a different SKU.'];
            }
        }
        foreach ($checks as [$sql, $bind, $message]) {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($bind);
            if ($stmt->fetchColumn()) {
                return [$message, 409];
            }
        }
        return null;
    }


    /** Migration 050 variant columns present? (code-first deploy safe) */
    private static function hasVariantColumns(PDO $pdo): bool
    {
        static $cached = null;
        if ($cached !== null) return $cached;
        try {
            $stmt = $pdo->query("SHOW COLUMNS FROM products LIKE 'variant_group'");
            $cached = $stmt !== false && $stmt->fetch() !== false;
        } catch (Throwable $e) {
            $cached = false;
        }
        return $cached;
    }

    /** Parse variant text fields; returns [values|null, error|null]. */
    private static function variantFields(Request $request, ?array $stored = null): array
    {
        $limits = ['variant_group' => 255, 'color_name' => 100, 'color_code' => 50, 'packing' => 50];
        $values = [];
        foreach ($limits as $field => $max) {
            $raw = $request->body($field);
            if ($raw === null) {
                $values[$field] = $stored[$field] ?? null;
                continue;
            }
            $parsed = InputValidation::textValue($raw, $max);
            if ($parsed === null) {
                return [null, ucfirst(str_replace('_', ' ', $field)) . " must be plain text of {$max} characters or less."];
            }
            $values[$field] = $parsed !== '' ? $parsed : null;
        }
        return [$values, null];
    }

    /**
     * GET /api/products
     */
    public function index(Request $request, array $params = []): void
    {
        // Public storefront: no token at all => safe read-only catalog.
        // A token that is present but invalid/expired still gets 401 so
        // staff screens never silently fall back to the public payload.
        if (!$request->getBearerToken()) {
            Auth::throttlePublic($request, 'products');
            $this->publicIndex($request);
            return;
        }
        $session = Auth::requireAuth($request);
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';

        $search = trim((string)$request->query('search', ''));
        $categoryId = $request->query('category_id');
        $status = $request->query('status');
        $stockStatus = $request->query('stock_status');
        // B-07: strict branch_id ('1abc'/array used to cast to 1).
        [$branchOk, $requestedBranch] = InputValidation::branchId($request->query('branch_id'));
        if (!$branchOk) {
            Response::error('branch_id must be a valid branch number.', 422);
            return;
        }
        if (!$isAdmin && $requestedBranch !== null && $requestedBranch !== (int)$session['branchId']) {
            Response::error('Forbidden: cashiers can only view their own branch.', 403);
            return;
        }
        $branchId = $isAdmin ? ($requestedBranch ?? (int)$session['branchId']) : (int)$session['branchId'];
        // Pagination (integration): limit/offset apply only when the
        // caller sends them. POS/catalog callers that send no limit
        // still receive the whole catalog, as before; paged callers
        // (Inventory/Products) get a top-level `total` either way.
        // L-16: default bound 1000 (existing max) so no caller can
        // pull an unbounded catalog; total still reports full count
        // and paged callers pass limit/offset as before.
        $rawLimit = $request->query('limit');
        $limit = ($rawLimit === null || $rawLimit === '')
            ? 1000
            : max(1, min(1000, (int)$rawLimit));
        $offset = max(0, (int)($request->query('offset', 0)));

        $pdo = Database::getConnection();
        $hasVariants = self::hasVariantColumns($pdo);
        $variantSelect = $hasVariants
            ? 'p.variant_group, p.color_name, p.color_code, p.packing,'
            : 'NULL as variant_group, NULL as color_name, NULL as color_code, NULL as packing,';

        $query = "
            SELECT 
                p.id,
                p.sku,
                p.barcode,
                p.name,
                p.category_id,
                c.name as category_name,
                p.subcategory_id,
                sc.name as subcategory_name,
                p.brand,
                {$variantSelect}
                p.description,
                p.unit,
                " . ($isAdmin ? "p.purchase_price, p.previous_cost, p.weighted_avg_cost," : "0 as purchase_price, 0 as previous_cost, 0 as weighted_avg_cost,") . "
                p.cost_change_percent,
                p.selling_price,
                " . ($isAdmin ? "p.wholesale_price," : "0 as wholesale_price,") . "
                p.pricing_mode,
                p.markup_percentage,
                p.margin_percentage,
                p.auto_price_update,
                p.last_cost_update,
                COALESCE(bs.current_stock, 0) as current_stock,
                " . ($isAdmin ? "p.current_stock as global_stock," : "0 as global_stock,") . "
                COALESCE(bs.minimum_stock, p.minimum_stock) as minimum_stock,
                p.supplier_id,
                s.company as supplier_name,
                p.image_url,
                p.show_on_storefront,
                p.status,
                p.created_at,
                p.updated_at
            FROM products p
            LEFT JOIN categories c ON p.category_id = c.id
            LEFT JOIN subcategories sc ON p.subcategory_id = sc.id
            LEFT JOIN suppliers s ON p.supplier_id = s.id
            LEFT JOIN branch_stocks bs ON p.id = bs.product_id AND bs.branch_id = :branch_id
        ";

        // One WHERE for list AND total count.
        $where = " WHERE 1=1";
        $bindings = [':branch_id' => $branchId];

        if ($search !== '') {
            $searchClause = SearchHelper::clause('p.name', ':search_1') . ' OR ' . SearchHelper::clause('p.sku', ':search_2') . ' OR ' . SearchHelper::clause('p.barcode', ':search_3') . ' OR ' . SearchHelper::clause('p.brand', ':search_4');
            if ($hasVariants) {
                // Colour name/code + packing + group are searchable
                // (e.g. cashier types shade code 211 or "Signal Red").
                $searchClause .= ' OR ' . SearchHelper::clause('p.variant_group', ':search_5')
                    . ' OR ' . SearchHelper::clause('p.color_name', ':search_6')
                    . ' OR ' . SearchHelper::clause('p.color_code', ':search_7')
                    . ' OR ' . SearchHelper::clause('p.packing', ':search_8');
            }
            $where .= ' AND (' . $searchClause . ')';
            $bindings[':search_1'] = SearchHelper::contains($search);
            $bindings[':search_2'] = SearchHelper::contains($search);
            $bindings[':search_3'] = SearchHelper::contains($search);
            $bindings[':search_4'] = SearchHelper::contains($search);
            if ($hasVariants) {
                $bindings[':search_5'] = SearchHelper::contains($search);
                $bindings[':search_6'] = SearchHelper::contains($search);
                $bindings[':search_7'] = SearchHelper::contains($search);
                $bindings[':search_8'] = SearchHelper::contains($search);
            }
        }

        if ($categoryId && $categoryId !== 'all') {
            $where .= " AND p.category_id = :cat_id";
            $bindings[':cat_id'] = (int)$categoryId;
        }

        // FE-02: brand was filtered client-side over the first page
        // only; filter on the server so paging/total stay truthful.
        $brand = trim((string)$request->query('brand', ''));
        if ($brand !== '' && $brand !== 'all') {
            $where .= " AND p.brand = :brand COLLATE utf8mb4_unicode_ci";
            $bindings[':brand'] = $brand;
        }

        if ($status && $status !== 'all') {
            $where .= " AND p.status = :status";
            $bindings[':status'] = $status;
        } else {
            $where .= " AND p.status != 'discontinued'";
        }

        if ($stockStatus === 'in_stock') {
            // Matches the Products screen label "In Stock (> Min)".
            $where .= " AND COALESCE(bs.current_stock, 0) > COALESCE(bs.minimum_stock, p.minimum_stock)";
        } elseif ($stockStatus === 'out_of_stock') {
            $where .= " AND COALESCE(bs.current_stock, 0) <= 0";
        } elseif ($stockStatus === 'low_stock') {
            $where .= " AND COALESCE(bs.current_stock, 0) > 0 AND COALESCE(bs.current_stock, 0) <= COALESCE(bs.minimum_stock, p.minimum_stock)";
        }

        $query .= $where . " ORDER BY p.name ASC";
        if ($limit !== null) {
            $query .= " LIMIT :limit OFFSET :offset";
        } elseif ($offset > 0) {
            // Offset without an explicit limit: page from there with
            // the maximum page size rather than ignoring the offset.
            $limit = 1000;
            $query .= " LIMIT :limit OFFSET :offset";
        }

        $stmt = $pdo->prepare($query);
        foreach ($bindings as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        if ($limit !== null) {
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        }
        $stmt->execute();
        $products = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $countStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM products p
             LEFT JOIN branch_stocks bs ON p.id = bs.product_id AND bs.branch_id = :branch_id"
            . $where
        );
        $countStmt->execute($bindings);
        $total = (int)$countStmt->fetchColumn();

        // Normalize numeric values
        foreach ($products as &$prod) {
            $prod['id'] = (int)$prod['id'];
            $prod['category_id'] = (int)$prod['category_id'];
            $prod['subcategory_id'] = $prod['subcategory_id'] ? (int)$prod['subcategory_id'] : null;
            $prod['supplier_id'] = $prod['supplier_id'] ? (int)$prod['supplier_id'] : null;
            $prod['purchase_price'] = (float)$prod['purchase_price'];
            $prod['previous_cost'] = (float)($prod['previous_cost'] ?? 0);
            $prod['cost_change_percent'] = (float)($prod['cost_change_percent'] ?? 0);
            $prod['weighted_avg_cost'] = (float)($prod['weighted_avg_cost'] ?? 0);
            $prod['selling_price'] = (float)$prod['selling_price'];
            $prod['wholesale_price'] = (float)$prod['wholesale_price'];
            $prod['pricing_mode'] = $prod['pricing_mode'] ?: 'FIXED';
            $prod['markup_percentage'] = (float)($prod['markup_percentage'] ?? 0);
            $prod['margin_percentage'] = (float)($prod['margin_percentage'] ?? 0);
            $prod['auto_price_update'] = (bool)($prod['auto_price_update'] ?? 0);
            $prod['show_on_storefront'] = (int)($prod['show_on_storefront'] ?? 1);
            $prod['current_stock'] = (float)$prod['current_stock'];
            $prod['global_stock'] = $isAdmin ? (float)$prod['global_stock'] : 0.0;
            if (!$isAdmin) {
                $prod['cost_change_percent'] = 0.0;
                $prod['markup_percentage'] = 0.0;
                $prod['margin_percentage'] = 0.0;
                $prod['supplier_id'] = null;
                $prod['supplier_name'] = null;
            }
            $prod['minimum_stock'] = (float)$prod['minimum_stock'];
        }

        // Distinct brands for the filter dropdown, so the Products
        // screen no longer downloads the whole catalog just to list
        // brands (FE-02). Names only; no prices/stock leak.
        $brandRows = $pdo->query(
            "SELECT DISTINCT brand FROM products
             WHERE brand IS NOT NULL AND TRIM(brand) <> ''
               AND status != 'discontinued'
             ORDER BY brand ASC"
        )->fetchAll(PDO::FETCH_COLUMN);
        $brands = array_values(array_unique(array_filter(
            array_map(static fn($b) => trim((string)$b), $brandRows)
        )));
        sort($brands, SORT_STRING | SORT_FLAG_CASE);

        Response::success($products, '', 200, [
            'total' => $total,
            'total_products' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'brands' => $brands,
        ]);
    }

    /**
     * Public catalog for the storefront (no login). L-10: picture +
     * name only, plus id/category the storefront cards and filters
     * need. Never price/cost, stock (exact or boolean), SKU, brand,
     * description, unit, status, supplier or branch detail; the
     * in_stock=1 filter still applies server-side without exposing
     * availability per product, and the inquiry quotation prices
     * lines server-side, so price never leaves the server.
     */
    private function publicIndex(Request $request): void
    {
        $search = trim((string)$request->query('search', ''));
        $categoryId = $request->query('category_id');
        $limit = max(1, min(1000, (int)($request->query('limit', 1000))));
        $offset = max(0, (int)($request->query('offset', 0)));

        $pdo = Database::getConnection();
        $query = "
            SELECT
                p.id,
                p.name,
                p.category_id,
                c.name as category_name,
                p.image_url
            FROM products p
            LEFT JOIN categories c ON p.category_id = c.id
        ";
        // Storefront shows only products flagged for it. Items added for
        // POS/admin/cashier use only must not appear publicly.
        $where = " WHERE p.status = 'active' AND p.show_on_storefront = 1";
        $bindings = [];

        if ($search !== '') {
            $where .= ' AND (' . SearchHelper::clause('p.name', ':search_1') . ' OR ' . SearchHelper::clause('p.sku', ':search_2') . ' OR ' . SearchHelper::clause('p.brand', ':search_3') . ')';
            $bindings[':search_1'] = SearchHelper::contains($search);
            $bindings[':search_2'] = SearchHelper::contains($search);
            $bindings[':search_3'] = SearchHelper::contains($search);
        }
        if ($categoryId && $categoryId !== 'all') {
            $where .= " AND p.category_id = :cat_id";
            $bindings[':cat_id'] = (int)$categoryId;
        }
        // M-10: multi-category storefront filter, server-side so
        // paging/total reflect it. Comma list of category ids
        // (category_ids=3,5,7); ANDs with category_id/search.
        // A list with no valid id matches nothing rather than
        // silently ignoring the filter. Capped at 100 ids.
        $categoryIdsRaw = $request->query('category_ids');
        if (is_scalar($categoryIdsRaw) && trim((string)$categoryIdsRaw) !== ''
            && trim((string)$categoryIdsRaw) !== 'all') {
            $categoryIds = [];
            foreach (explode(',', (string)$categoryIdsRaw) as $part) {
                $part = trim($part);
                if (preg_match('/^\d+$/', $part) && (int)$part > 0) {
                    $categoryIds[(int)$part] = (int)$part;
                }
            }
            $categoryIds = array_slice(array_values($categoryIds), 0, 100);
            if ($categoryIds === []) {
                $where .= " AND 1 = 0";
            } else {
                $placeholders = [];
                foreach ($categoryIds as $i => $cid) {
                    $placeholders[] = ':cat_ids_' . $i;
                    $bindings[':cat_ids_' . $i] = $cid;
                }
                $where .= ' AND p.category_id IN (' . implode(', ', $placeholders) . ')';
            }
        }
        // M-10: in_stock=1 (or true) keeps only products with
        // stock on hand. Any other value = no stock filter, so
        // an unchecked checkbox sending in_stock=0 cannot flip
        // the catalog to out-of-stock only. L-10: the filter is
        // server-side only; no stock field is in the payload.
        $inStockRaw = $request->query('in_stock');
        if (is_scalar($inStockRaw)
            && in_array(strtolower(trim((string)$inStockRaw)), ['1', 'true'], true)) {
            $where .= " AND p.current_stock > 0";
        }

        $query .= $where . " ORDER BY p.name ASC LIMIT :limit OFFSET :offset";

        $stmt = $pdo->prepare($query);
        foreach ($bindings as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $products = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM products p" . $where);
        $countStmt->execute($bindings);
        $total = (int)$countStmt->fetchColumn();

        foreach ($products as &$prod) {
            $prod['id'] = (int)$prod['id'];
            $prod['category_id'] = (int)$prod['category_id'];
        }
        unset($prod);

        Response::success($products, '', 200, [
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
        ]);
    }

    /**
     * GET /api/products/search (Fast POS barcode, SKU, name search with branch stock)
     */
    public function search(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';
        $term = trim((string)$request->query('q', ''));
        // B-07: strict branch_id ('1abc'/array used to cast to 1).
        [$branchOk, $requestedBranch] = InputValidation::branchId($request->query('branch_id'));
        if (!$branchOk) {
            Response::error('branch_id must be a valid branch number.', 422);
            return;
        }
        if (!$isAdmin && $requestedBranch !== null && $requestedBranch !== (int)$session['branchId']) {
            Response::error('Forbidden: cashiers can only view their own branch.', 403);
            return;
        }
        $branchId = $isAdmin ? ($requestedBranch ?? (int)$session['branchId']) : (int)$session['branchId'];

        if ($term === '') {
            Response::success([]);
            return;
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("
            SELECT 
                p.id,
                p.sku,
                p.barcode,
                p.name,
                p.unit,
                " . ($isAdmin ? "p.purchase_price," : "0 as purchase_price,") . "
                p.selling_price,
                " . ($isAdmin ? "p.wholesale_price," : "0 as wholesale_price,") . "
                COALESCE(bs.current_stock, 0) as current_stock,
                COALESCE(bs.minimum_stock, p.minimum_stock) as minimum_stock,
                c.name as category_name,
                p.image_url
            FROM products p
            LEFT JOIN categories c ON p.category_id = c.id
            LEFT JOIN branch_stocks bs ON p.id = bs.product_id AND bs.branch_id = :branch_id
            WHERE p.status = 'active'
              AND (p.barcode = :exact_term_1 OR p.sku = :exact_term_2 OR p.name LIKE :like_term_1 ESCAPE '\\\\' OR p.sku LIKE :like_term_2 ESCAPE '\\\\')
            ORDER BY 
              CASE WHEN p.barcode = :exact_term_3 THEN 0
                   WHEN p.sku = :exact_term_4 THEN 1
                   ELSE 2 END,
              p.name ASC
            LIMIT 25
        ");

        $stmt->execute([
            ':branch_id'    => $branchId,
            ':exact_term_1' => $term,
            ':exact_term_2' => $term,
            ':exact_term_3' => $term,
            ':exact_term_4' => $term,
            ':like_term_1'  => SearchHelper::contains($term),
            ':like_term_2'  => SearchHelper::contains($term)
        ]);
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($results as &$r) {
            $r['id'] = (int)$r['id'];
            $r['purchase_price'] = (float)$r['purchase_price'];
            $r['selling_price'] = (float)$r['selling_price'];
            $r['wholesale_price'] = (float)$r['wholesale_price'];
            $r['current_stock'] = (float)$r['current_stock'];
            $r['minimum_stock'] = (float)$r['minimum_stock'];
        }

        Response::success($results);
    }

    /**
     * GET /api/products/{id}
     */
    public function show(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';
        $id = (int)($params['id'] ?? 0);

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("
            SELECT 
                p.*,
                c.name as category_name,
                sc.name as subcategory_name,
                s.company as supplier_name
            FROM products p
            LEFT JOIN categories c ON p.category_id = c.id
            LEFT JOIN subcategories sc ON p.subcategory_id = sc.id
            LEFT JOIN suppliers s ON p.supplier_id = s.id
            WHERE p.id = ?
        ");
        $stmt->execute([$id]);
        $product = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$product) {
            Response::error('Product not found.', 404);
            return;
        }

        if (!$isAdmin) {
            // FE-04: wholesale tier is ADMIN-only (Policy), so its
            // price is masked for cashiers like cost (0, the existing
            // masking pattern; frontend falls back to selling price).
            $product['wholesale_price'] = 0.00;
            $product['purchase_price'] = 0.00;
            if (isset($product['previous_cost'])) $product['previous_cost'] = 0.00;
            if (isset($product['weighted_avg_cost'])) $product['weighted_avg_cost'] = 0.00;
            $product['cost_change_percent'] = 0.00;
            $product['markup_percentage'] = 0.00;
            $product['margin_percentage'] = 0.00;
            $product['supplier_id'] = null;
            $product['supplier_name'] = null;
        }

        // Fetch branch stocks breakdown
        $bsStmt = $pdo->prepare("
            SELECT bs.branch_id, b.name as branch_name, b.code as branch_code, bs.current_stock, bs.minimum_stock
            FROM branch_stocks bs
            INNER JOIN branches b ON bs.branch_id = b.id
            WHERE bs.product_id = ?" . ($isAdmin ? "" : " AND bs.branch_id = ?") . "
            ORDER BY b.id ASC
        ");
        $bsStmt->execute($isAdmin ? [$id] : [$id, (int)$session['branchId']]);
        $product['branch_stocks'] = $bsStmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$isAdmin) {
            $product['current_stock'] = isset($product['branch_stocks'][0])
                ? (float)$product['branch_stocks'][0]['current_stock'] : 0.0;
            $product['global_stock'] = 0.0;
        }

        Response::success($product);
    }

    /**
     * POST /api/products (ADMIN only)
     */

    /** Parse show_on_storefront: null = not provided, -1 = invalid. */
    private static function parseStorefrontFlag(mixed $raw): ?int
    {
        if ($raw === null) return null;
        if (is_bool($raw)) return $raw ? 1 : 0;
        if (is_int($raw) && ($raw === 0 || $raw === 1)) return $raw;
        if (is_string($raw) && in_array(strtolower(trim($raw)), ['0','1','true','false'], true)) {
            return in_array(strtolower(trim($raw)), ['1','true'], true) ? 1 : 0;
        }
        return -1;
    }

    public function store(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        // BE-02/BE-14: honour (and require) the Idempotency-Key the
        // product form already sends. A retry must replay the
        // original product instead of duplicating it with its
        // opening stock/batches, or failing on the SKU check.
        // Checked before validation/SKU uniqueness, like bulk price.
        $idempotencyKey = Idempotency::requireKey($request, 'create a product');
        $idempotencyHash = Idempotency::requestHash(
            ['scope' => 'product_create', 'user_id' => (int)$session['userId']],
            $request->body()
        );
        $record = Idempotency::findRecord(
            Database::getConnection(), 'product_create', $idempotencyKey, $idempotencyHash
        );
        if ($record !== null) {
            Idempotency::replayRecord($record, 'Product already created. Returning the original product.');
        }

        // L-13: strict field validation (types, lengths,
        // negatives, decimal places, column maxima) with clear
        // English 422s. The old (string)/(int)/(float) casts
        // silently turned arrays into "Array", 'abc' prices into
        // 0 and over-length text into a database 500. Absent,
        // null or '' numeric fields keep their old defaults.
        $name = InputValidation::text($request, 'name', 255);
        $sku = InputValidation::text($request, 'sku', 100);
        $barcode = InputValidation::text($request, 'barcode', 100);
        $brand = InputValidation::text($request, 'brand', 100);
        $description = InputValidation::text($request, 'description', 20000);
        if ($name === null || $sku === null || $barcode === null
            || $brand === null || $description === null) {
            Response::error('Product name (max 255 characters), SKU and barcode (max 100), brand (max 100) and description (max 20000) must be plain text within those lengths.', 422);
            return;
        }
        $barcode = $barcode !== '' ? $barcode : null;
        $brand = $brand !== '' ? $brand : null;
        $description = $description !== '' ? $description : null;
        [$variant, $variantError] = self::variantFields($request);
        if ($variantError !== null) {
            Response::error($variantError, 422);
            return;
        }
        $categoryId = InputValidation::positiveId($request->body('category_id'));
        [$subOk, $subcategoryId] = self::optionalId($request->body('subcategory_id'));
        [$supOk, $supplierId] = self::optionalId($request->body('supplier_id'));
        if ($name === '' || $categoryId === null) {
            Response::error('Product name and a valid category are required.', 422);
            return;
        }
        if (!$subOk || !$supOk) {
            Response::error('Subcategory and supplier must be valid ids, or empty for none.', 422);
            return;
        }
        // M-11: validate the unit server-side (the form's dropdown
        // is not a guarantee). Not supplied defaults to Piece; a
        // supplied unknown/empty/non-text unit is a 422. Accepted
        // units are stored in canonical casing.
        $unitRaw = $request->stringBody('unit', 'Piece');
        $unit = $unitRaw !== null ? self::canonicalUnit($unitRaw) : null;
        if ($unit === null) {
            Response::error(self::invalidUnitMessage(trim((string)$unitRaw)), 422);
            return;
        }
        // purchase_price is DECIMAL(14,4): a 4dp landed cost is
        // legitimate and must not be rounded to the paisa.
        $numericFields = [
            // field => [decimals, max, default, label]
            'purchase_price' => [4, 9999999999.9999, 0.0, 'Purchase price'],
            'selling_price' => [2, 999999999999.99, 0.0, 'Selling price'],
            'wholesale_price' => [2, 999999999999.99, 0.0, 'Wholesale price'],
            'current_stock' => [2, 9999999999.99, 0.0, 'Opening stock'],
            'minimum_stock' => [2, 9999999999.99, 5.0, 'Minimum stock'],
            'markup_percentage' => [2, 999999.99, 0.0, 'Markup percentage'],
            'margin_percentage' => [2, 999999.99, 0.0, 'Margin percentage'],
        ];
        $numbers = [];
        foreach ($numericFields as $field => [$decimals, $max, $default, $label]) {
            $raw = $request->body($field);
            if ($raw === null || $raw === '') {
                $numbers[$field] = $default;
                continue;
            }
            $parsed = self::decimalField($raw, $decimals, $max);
            if ($parsed === null) {
                Response::error("{$label} must be a number of 0 or more with at most {$decimals} decimal places.", 422);
                return;
            }
            $numbers[$field] = $parsed;
        }
        $purchasePrice = $numbers['purchase_price'];
        $sellingPrice = $numbers['selling_price'];
        $wholesalePrice = $numbers['wholesale_price'];
        $initialStock = $numbers['current_stock'];
        // L-13: an explicit minimum_stock of 0 stays 0 (no
        // low-stock alert); only an absent field defaults to 5.
        $minStock = $numbers['minimum_stock'];
        $markupPercentage = $numbers['markup_percentage'];
        $marginPercentage = $numbers['margin_percentage'];

        $imageUrlRaw = $request->body('image_url', '');
        if (!is_string($imageUrlRaw) && $imageUrlRaw !== null) {
            Response::error('image_url must be a valid image URL.', 422);
            return;
        }
        $imageUrl = trim((string)$imageUrlRaw) ?: null;
        if ($imageUrl !== null && !ImageUrl::isValid($imageUrl)) {
            Response::error('image_url must be an https URL or a same-site upload path.', 422);
            return;
        }
        $statusRaw = $request->stringBody('status', 'active');
        $status = $statusRaw !== null ? strtolower(trim($statusRaw)) : '';
        if (!in_array($status, ['active', 'inactive', 'discontinued'], true)) {
            Response::error('Status must be active, inactive or discontinued.', 422);
            return;
        }
        $showOnStorefront = self::parseStorefrontFlag($request->body('show_on_storefront'));
        if ($showOnStorefront === -1) {
            Response::error('show_on_storefront must be true or false.', 422);
            return;
        }
        $showOnStorefront = $showOnStorefront ?? 1;
        $pricingModeRaw = $request->stringBody('pricing_mode', 'FIXED');
        $pricingMode = $pricingModeRaw !== null
            ? strtoupper(trim($pricingModeRaw)) : '';
        if (!in_array($pricingMode, ['FIXED', 'MARKUP', 'MARGIN'], true)) {
            Response::error('Pricing mode must be FIXED, MARKUP or MARGIN.', 422);
            return;
        }
        $autoPriceUpdate = self::parseStorefrontFlag($request->body('auto_price_update'));
        if ($autoPriceUpdate === -1) {
            Response::error('auto_price_update must be true or false.', 422);
            return;
        }
        $autoPriceUpdate = $autoPriceUpdate ?? 0;
        if ($pricingMode === 'MARGIN' && $marginPercentage >= 100) {
            Response::error('Target margin percentage must be strictly less than 100%.', 422);
            return;
        }

        $pdo = Database::getConnection();
        $refError = self::catalogRefError($pdo, $categoryId, $subcategoryId, $supplierId);
        if ($refError !== null) {
            Response::error($refError, 422);
            return;
        }

        // Auto-generate SKU if not provided; regenerate on the
        // rare collision with an existing SKU or barcode instead
        // of failing the create with a 409 the admin cannot fix.
        if ($sku === '') {
            for ($attempt = 0; $attempt < 10; $attempt++) {
                $candidate = 'PRD-' . strtoupper(substr(uniqid(), -6));
                if (self::skuBarcodeError($pdo, $candidate, null, null, true) === null) {
                    $sku = $candidate;
                    break;
                }
            }
            if ($sku === '') {
                Response::error('Unable to generate a unique SKU. Please enter a SKU manually.', 409);
                return;
            }
        }
        $skuBarcodeError = self::skuBarcodeError($pdo, $sku, $barcode, null, true);
        if ($skuBarcodeError !== null) {
            Response::error($skuBarcodeError[0], $skuBarcodeError[1]);
            return;
        }

        // Stage F per-branch opening stock: optional opening_stock array
        // [{branch_id, quantity, unit_cost?}]. Legacy current_stock maps to
        // the session branch (never hard-coded branch 1).
        $openingStockInput = $request->body('opening_stock');
        if ($openingStockInput !== null && !is_array($openingStockInput)) {
            Response::error('Opening stock rows must be a list of objects with branch_id and quantity.', 422);
            return;
        }
        // F-16: opening rows are a LIST, not keyed by branch — two
        // rows for one branch (different costs/prices) each become
        // their own batch instead of the second silently
        // overwriting the first.
        $openingRows = [];
        if (is_array($openingStockInput) && $openingStockInput !== []) {
            foreach ($openingStockInput as $row) {
                if (!is_array($row)) {
                    Response::error('Opening stock rows must be objects with branch_id and quantity.', 422);
                    return;
                }
                $bId = InputValidation::positiveId($row['branch_id'] ?? null);
                $qty = self::decimalField($row['quantity'] ?? null, 2, 9999999999.99);
                $costRaw = $row['unit_cost'] ?? null;
                $cost = ($costRaw === null || $costRaw === '')
                    ? null : self::decimalField($costRaw, 4, 9999999999.9999);
                if ($bId === null || $qty === null
                    || ($costRaw !== null && $costRaw !== '' && $cost === null)) {
                    Response::error('Opening stock needs a valid branch, quantity of 0 or more with at most 2 decimal places and cost of 0 or more with at most 4 decimal places.', 422);
                    return;
                }
                $retailRaw = $row['retail_selling_price'] ?? null;
                $retailPrice = ($retailRaw === null || $retailRaw === '')
                    ? null : self::decimalField($retailRaw, 2, 999999999999.99);
                $wholesaleRaw = $row['wholesale_selling_price'] ?? null;
                $wholesalePriceRow = ($wholesaleRaw === null || $wholesaleRaw === '')
                    ? null : self::decimalField($wholesaleRaw, 2, 999999999999.99);
                if (($retailRaw !== null && $retailRaw !== '' && $retailPrice === null)
                    || ($wholesaleRaw !== null && $wholesaleRaw !== '' && $wholesalePriceRow === null)) {
                    Response::error('Opening stock batch selling prices must be numbers of 0 or more with at most 2 decimal places.', 422);
                    return;
                }
                if ($qty > 0) {
                    $openingRows[] = [
                        'branch_id' => $bId,
                        'quantity' => $qty, 'unit_cost' => $cost,
                        'retail_selling_price' => $retailPrice,
                        'wholesale_selling_price' => $wholesalePriceRow,
                    ];
                }
            }
            $initialStock = round(array_sum(array_column($openingRows, 'quantity')), 2);
        } elseif ($initialStock > 0) {
            $openingRows[] = [
                'branch_id' => (int)$session['branchId'],
                'quantity' => $initialStock, 'unit_cost' => null,
                'retail_selling_price' => null, 'wholesale_selling_price' => null,
            ];
        }
        if ($initialStock > 9999999999.99) {
            Response::error('Opening stock total is too large.', 422);
            return;
        }
        $openingByBranch = [];
        foreach ($openingRows as $openingRow) {
            $openingByBranch[$openingRow['branch_id']] =
                round(($openingByBranch[$openingRow['branch_id']] ?? 0) + $openingRow['quantity'], 2);
        }
        // Opening stock may only land on an ACTIVE branch; check
        // before the transaction so this is a clear 422, not the
        // old in-transaction exception surfacing as a 500.
        if ($openingByBranch !== []) {
            $branchIds = array_keys($openingByBranch);
            $placeholders = implode(',', array_fill(0, count($branchIds), '?'));
            $activeStmt = $pdo->prepare(
                "SELECT id FROM branches WHERE status = 'ACTIVE' AND id IN ({$placeholders})"
            );
            $activeStmt->execute($branchIds);
            $activeIds = array_map('intval', $activeStmt->fetchAll(PDO::FETCH_COLUMN));
            foreach ($branchIds as $bId) {
                if (!in_array($bId, $activeIds, true)) {
                    Response::error("Opening stock branch #{$bId} must exist and be ACTIVE.", 422);
                    return;
                }
            }
        }

        // Auto-compute selling price on creation if markup/margin provided and selling_price <= 0
        if ($sellingPrice <= 0 && $purchasePrice > 0) {
            if ($pricingMode === 'MARKUP' && $markupPercentage > 0) {
                $sellingPrice = round($purchasePrice * (1 + ($markupPercentage / 100)), 2);
            } elseif ($pricingMode === 'MARGIN' && $marginPercentage > 0 && $marginPercentage < 100) {
                $sellingPrice = round($purchasePrice / (1 - ($marginPercentage / 100)), 2);
            }
            if ($sellingPrice > 999999999999.99) {
                Response::error('Calculated selling price is too large. Reduce the purchase price or percentage.', 422);
                return;
            }
        }

        // F-05: opening WAC is the quantity-weighted cost of the
        // opening rows (rows without a cost use purchase_price),
        // not blindly purchase_price when row costs differ.
        // L-13: kept at 4dp (the weighted_avg_cost column width);
        // rounding to 2dp here drifted every later AVCO figure.
        $openingWac = round($purchasePrice, 4);
        if ($initialStock > 0) {
            $openingValue = 0.0;
            foreach ($openingRows as $openingRow) {
                $openingValue += $openingRow['quantity']
                    * ($openingRow['unit_cost'] ?? $purchasePrice);
            }
            $openingWac = round($openingValue / $initialStock, 4);
        }

        Database::beginTransaction();

        try {
            // Claim inside the create transaction: record, product,
            // opening stock and batches commit or roll back together.
            $idempotencyRecordId = Idempotency::claim(
                $pdo, 'product_create', $idempotencyKey, $idempotencyHash, (int)$session['userId']
            );
            $hasVariants = self::hasVariantColumns($pdo);
            if (!$hasVariants && array_filter($variant) !== []) {
                Database::rollBack();
                Response::error('Variant fields (group/colour/packing) need migration 050 on this server first. Run it, then save again — nothing was saved.', 409);
                return;
            }
            $variantCols = $hasVariants ? ', variant_group, color_name, color_code, packing' : '';
            $variantMarks = $hasVariants ? ', ?, ?, ?, ?' : '';
            $insert = $pdo->prepare("
                INSERT INTO products (
                    sku, barcode, name, category_id, subcategory_id, brand, description, unit,
                    purchase_price, previous_cost, cost_change_percent, selling_price, wholesale_price,
                    pricing_mode, markup_percentage, margin_percentage, auto_price_update,
                    last_cost_update, weighted_avg_cost, current_stock, minimum_stock,
                    supplier_id, image_url, show_on_storefront, status{$variantCols}
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0.00, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?, ?, ?, ?{$variantMarks})
            ");

            $insertValues = [
                $sku, $barcode, $name, $categoryId, $subcategoryId, $brand, $description, $unit,
                $purchasePrice, $purchasePrice, $sellingPrice, $wholesalePrice,
                $pricingMode, $markupPercentage, $marginPercentage, $autoPriceUpdate,
                $openingWac, $initialStock, $minStock,
                $supplierId, $imageUrl, $showOnStorefront, $status
            ];
            if ($hasVariants) {
                array_push($insertValues, $variant['variant_group'], $variant['color_name'], $variant['color_code'], $variant['packing']);
            }
            $insert->execute($insertValues);

            $productId = (int)$pdo->lastInsertId();

            // L-13: seed branch_stocks for ALL branches, INACTIVE
            // included. Seeding only ACTIVE branches left a
            // reactivated branch with no stock row for products
            // created while it was inactive, so its threshold
            // silently fell back / was recreated as 5 by the next
            // transfer or adjustment. Opening stock itself was
            // already restricted to ACTIVE branches above.
            $branches = $pdo->query("SELECT id FROM branches")->fetchAll(PDO::FETCH_COLUMN);
            $bsInsert = $pdo->prepare("
                INSERT INTO branch_stocks (branch_id, product_id, current_stock, minimum_stock)
                VALUES (?, ?, ?, ?)
            ");

            foreach ($branches as $bId) {
                $stockForBranch = $openingByBranch[(int)$bId] ?? 0.00;
                $bsInsert->execute([$bId, $productId, $stockForBranch, $minStock]);
            }

            // Initial batch layer + audit per opening row (F-16:
            // duplicate-branch rows each keep their own batch).
            $openingRowIndex = 0;
            $openingBranchRunning = [];
            foreach ($openingRows as $row) {
                $openingRowIndex++;
                $bId = (int)$row['branch_id'];
                $qty = (float)$row['quantity'];
                $cost = $row['unit_cost'] ?? $purchasePrice;
                $batchNum = "BATCH-INIT-{$bId}-{$productId}-{$openingRowIndex}";
                // Stage G: opening batch carries its own selling prices
                // (explicit row prices, else the new product's prices).
                $batchRetail = ($row['retail_selling_price'] ?? null) !== null
                    && $row['retail_selling_price'] > 0
                    ? (float)$row['retail_selling_price'] : $sellingPrice;
                $batchWholesale = ($row['wholesale_selling_price'] ?? null) !== null
                    && $row['wholesale_selling_price'] > 0
                    ? (float)$row['wholesale_selling_price']
                    : ($wholesalePrice > 0 ? $wholesalePrice : $batchRetail);
                $pdo->prepare("
                    INSERT INTO inventory_batches (
                        product_id, branch_id, supplier_id, batch_number,
                        unit_cost, retail_selling_price, wholesale_selling_price,
                        initial_quantity, remaining_quantity, received_date, notes
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), 'Initial opening stock')
                ")->execute([$productId, $bId, $supplierId, $batchNum, $cost, $batchRetail, $batchWholesale, $qty, $qty]);
                $batchId = (int)$pdo->lastInsertId();
                $pdo->prepare("
                    INSERT INTO inventory_batch_transactions (
                        batch_id, transaction_type, reference_type, reference_id,
                        quantity, unit_cost, unit_price, remaining_quantity_after
                    ) VALUES (?, 'PURCHASE', 'OPENING_STOCK', NULL, ?, ?, ?, ?)
                ")->execute([$batchId, $qty, $cost, $batchRetail, $qty]);
                $branchStockBefore = $openingBranchRunning[$bId] ?? 0.0;
                $openingBranchRunning[$bId] = round($branchStockBefore + $qty, 2);
                $pdo->prepare("
                    INSERT INTO inventory_transactions (
                        product_id, transaction_type, reference_type, reference_id,
                        quantity, unit_cost, stock_before, stock_after, notes, created_by, branch_id
                    ) VALUES (?, 'ADJUSTMENT_IN', 'OPENING_STOCK', NULL, ?, ?, ?, ?, 'Opening initial stock', ?, ?)
                ")->execute([$productId, $qty, $cost, $branchStockBefore, $openingBranchRunning[$bId], $session['userId'], $bId]);
            }

            // Initial price history record
            $pdo->prepare("
                INSERT INTO product_price_history (
                    product_id, branch_id, old_cost, new_cost, cost_change_percent,
                    old_selling_price, new_selling_price, price_change_percent,
                    pricing_mode, reason, user_id
                ) VALUES (?, NULL, 0.00, ?, 0.00, 0.00, ?, 0.00, ?, 'Initial product creation', ?)
            ")->execute([$productId, $purchasePrice, $sellingPrice, $pricingMode, $session['userId']]);

            Auth::logAudit($session['userId'], 'CREATE_PRODUCT', 'Products', $productId, "Created product: {$name} ({$sku})", $request->getClientIp());

            $resultPayload = ['id' => $productId, 'sku' => $sku, 'name' => $name];
            Idempotency::complete($pdo, $idempotencyRecordId, 'product', $productId, $resultPayload);
            Database::commit();
            $resultPayload['idempotent_replay'] = false;
            Response::success($resultPayload, 'Product created successfully', 201);
        } catch (\Throwable $e) {
            Database::rollBack();
            if (Idempotency::isUniqueViolation($e)) {
                $record = Idempotency::findRecord($pdo, 'product_create', $idempotencyKey, $idempotencyHash);
                if ($record !== null) {
                    Idempotency::replayRecord($record, 'Product already created. Returning the original product.');
                }
            }
            if ($e instanceof \PDOException && (string)$e->getCode() === '23000') {
                Response::error('A product with this SKU or barcode already exists.', 409);
                return;
            }
            error_log("Failed to create product: " . $e->getMessage());
            Response::error('Unable to create product. Please verify inputs and try again.', 500);
        }
    }

    /**
     * PUT /api/products/{id} (ADMIN only)
     */
    public function update(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);

        $pdo = Database::getConnection();
        $existing = $pdo->prepare("SELECT * FROM products WHERE id = ?");
        $existing->execute([$id]);
        $prod = $existing->fetch(PDO::FETCH_ASSOC);

        if (!$prod) {
            Response::error('Product not found.', 404);
            return;
        }

        // S-04 lost-update guard (mandatory, no migration needed:
        // products.updated_at already exists). Every caller of this
        // full update endpoint must send expected_updated_at exactly
        // as returned by the product list/detail read it opened the
        // product from. Missing/blank is a 422, never a silent
        // overwrite; a stale value is a 409 under the row lock
        // below. Scoped to this endpoint only: bulk-price-update is
        // a separate endpoint and is unaffected. Caveat:
        // updated_at has one-second precision, so two saves in the
        // same second cannot be told apart.
        $expectedRaw = $request->body('expected_updated_at');
        if ($expectedRaw === null || $expectedRaw === '') {
            Response::error(
                'expected_updated_at is required to update a product, so a stale edit cannot '
                . 'overwrite a newer save. Reload the product, check the latest values, then '
                . 'apply your change again.',
                422
            );
            return;
        }
        if (!is_string($expectedRaw)
            || preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}$/', trim($expectedRaw)) !== 1) {
            Response::error('expected_updated_at must be a timestamp like 2026-12-31 21:00:00, exactly as returned by the product read.', 422);
            return;
        }
        $expectedUpdatedAt = str_replace('T', ' ', trim($expectedRaw));

        // L-13: strict field validation with clear English
        // 422s, same rules as store(). Absent/null/'' fields keep
        // the stored value (the edit form always sends the full
        // product; partial API updates stay partial). Before,
        // array/object values, over-length text, negative
        // minimum_stock, a non-existent category/subcategory/
        // supplier and a duplicate barcode all reached the
        // database and surfaced as a 500, and 'abc' prices were
        // silently cast to 0.
        $textFields = [
            // field => [max length, stored value, label]
            'name' => [255, (string)$prod['name'], 'Product name'],
            'sku' => [100, (string)$prod['sku'], 'SKU'],
            'barcode' => [100, (string)($prod['barcode'] ?? ''), 'Barcode'],
            'brand' => [100, (string)($prod['brand'] ?? ''), 'Brand'],
            'description' => [20000, (string)($prod['description'] ?? ''), 'Description'],
        ];
        $texts = [];
        foreach ($textFields as $field => [$maxLength, $stored, $label]) {
            $raw = $request->body($field);
            if ($raw === null) {
                $texts[$field] = $stored;
                continue;
            }
            // Type-check with a generous cap first: a legacy
            // over-length description sent back unchanged must
            // not trap the edit, but a changed value must fit.
            $parsed = InputValidation::textValue($raw, 100000);
            if ($parsed === null) {
                Response::error("{$label} must be plain text.", 422);
                return;
            }
            if ($parsed !== $stored && mb_strlen($parsed) > $maxLength) {
                Response::error("{$label} must be {$maxLength} characters or less.", 422);
                return;
            }
            $texts[$field] = $parsed;
        }
        $name = $texts['name'];
        $sku = $texts['sku'];
        $barcode = $texts['barcode'] !== '' ? $texts['barcode'] : null;
        $brand = $texts['brand'] !== '' ? $texts['brand'] : null;
        $description = $texts['description'] !== '' ? $texts['description'] : null;
        [$variant, $variantError] = self::variantFields($request, [
            'variant_group' => $prod['variant_group'] ?? null,
            'color_name' => $prod['color_name'] ?? null,
            'color_code' => $prod['color_code'] ?? null,
            'packing' => $prod['packing'] ?? null,
        ]);
        if ($variantError !== null) {
            Response::error($variantError, 422);
            return;
        }
        if ($name === '' || $sku === '') {
            Response::error('Product name and SKU are required and cannot be blank.', 422);
            return;
        }
        $categoryRaw = $request->body('category_id');
        $categoryId = ($categoryRaw === null || $categoryRaw === '')
            ? (int)$prod['category_id']
            : InputValidation::positiveId($categoryRaw);
        if ($categoryId === null) {
            Response::error('A valid category is required.', 422);
            return;
        }
        // Subcategory/supplier: absent keeps the stored value;
        // an explicit null/''/0 clears it (form sends null).
        $subcategoryId = $prod['subcategory_id'] !== null
            ? (int)$prod['subcategory_id'] : null;
        if ($request->body('subcategory_id') !== null
            || array_key_exists('subcategory_id', (array)$request->body())) {
            [$subOk, $subcategoryId] = self::optionalId($request->body('subcategory_id'));
            if (!$subOk) {
                Response::error('Subcategory must be a valid id, or empty for none.', 422);
                return;
            }
        }
        $supplierId = $prod['supplier_id'] !== null
            ? (int)$prod['supplier_id'] : null;
        if ($request->body('supplier_id') !== null
            || array_key_exists('supplier_id', (array)$request->body())) {
            [$supOk, $supplierId] = self::optionalId($request->body('supplier_id'));
            if (!$supOk) {
                Response::error('Supplier must be a valid id, or empty for none.', 422);
                return;
            }
        }
        $refError = self::catalogRefError(
            $pdo, $categoryId, $subcategoryId, $supplierId,
            $supplierId !== ($prod['supplier_id'] !== null ? (int)$prod['supplier_id'] : null)
        );
        if ($refError !== null) {
            Response::error($refError, 422);
            return;
        }
        // M-11: validate only a supplied, CHANGED unit. The edit
        // form always sends the unit, so an existing product with
        // a legacy unit outside the allowed list must stay
        // editable when the unit is sent back unchanged; changing
        // to an unknown unit is a 422 naming the allowed units,
        // and changing to an allowed one is stored canonically
        // (the BIZ-10 stock/history lock below still applies).
        $unit = (string)$prod['unit'];
        if ($request->body('unit') !== null) {
            $unitRaw = $request->stringBody('unit');
            if ($unitRaw === null) {
                Response::error(self::invalidUnitMessage(''), 422);
                return;
            }
            if (strcasecmp(trim($unitRaw), trim((string)$prod['unit'])) !== 0) {
                $canonical = self::canonicalUnit($unitRaw);
                if ($canonical === null) {
                    Response::error(self::invalidUnitMessage(trim($unitRaw)), 422);
                    return;
                }
                $unit = $canonical;
            }
        }
        $numericFields = [
            // field => [decimals, max, stored value, label]
            'purchase_price' => [4, 9999999999.9999, (float)$prod['purchase_price'], 'Purchase price'],
            'selling_price' => [2, 999999999999.99, (float)$prod['selling_price'], 'Selling price'],
            'wholesale_price' => [2, 999999999999.99, (float)($prod['wholesale_price'] ?? 0), 'Wholesale price'],
            'minimum_stock' => [2, 9999999999.99, (float)$prod['minimum_stock'], 'Minimum stock'],
            'markup_percentage' => [2, 999999.99, (float)($prod['markup_percentage'] ?? 0), 'Markup percentage'],
            'margin_percentage' => [2, 999999.99, (float)($prod['margin_percentage'] ?? 0), 'Margin percentage'],
        ];
        $numbers = [];
        foreach ($numericFields as $field => [$decimals, $max, $stored, $label]) {
            $raw = $request->body($field);
            if ($raw === null || $raw === '') {
                $numbers[$field] = $stored;
                continue;
            }
            $parsed = self::decimalField($raw, $decimals, $max);
            if ($parsed === null) {
                Response::error("{$label} must be a number of 0 or more with at most {$decimals} decimal places.", 422);
                return;
            }
            $numbers[$field] = $parsed;
        }
        $purchasePrice = $numbers['purchase_price'];
        $sellingPrice = $numbers['selling_price'];
        $wholesalePrice = $numbers['wholesale_price'];
        // L-13: explicit 0 stays 0; absent keeps the stored value.
        $minStock = $numbers['minimum_stock'];
        $markupPercentage = $numbers['markup_percentage'];
        $marginPercentage = $numbers['margin_percentage'];
        $imageUrlRaw = $request->body('image_url', $prod['image_url']);
        if (!is_string($imageUrlRaw) && $imageUrlRaw !== null) {
            Response::error('image_url must be a valid image URL.', 422);
            return;
        }
        $imageUrl = trim((string)$imageUrlRaw) ?: null;
        // Only a CHANGED url is re-validated: a legacy stored value
        // must not block unrelated edits, but nothing new that fails
        // the shared rule may be stored.
        if ($imageUrl !== null && $imageUrl !== $prod['image_url']
            && !ImageUrl::isValid($imageUrl)) {
            Response::error('image_url must be an https URL or a same-site upload path.', 422);
            return;
        }
        $statusRaw = $request->stringBody('status', (string)$prod['status']);
        $status = $statusRaw !== null ? strtolower(trim($statusRaw)) : '';
        if (!in_array($status, ['active', 'inactive', 'discontinued'], true)) {
            Response::error('Status must be active, inactive or discontinued.', 422);
            return;
        }
        $pricingModeRaw = $request->body('pricing_mode') === null
            ? (string)($prod['pricing_mode'] ?: 'FIXED')
            : $request->stringBody('pricing_mode');
        $pricingMode = $pricingModeRaw !== null
            ? strtoupper(trim($pricingModeRaw)) : '';
        if (!in_array($pricingMode, ['FIXED', 'MARKUP', 'MARGIN'], true)) {
            Response::error('Pricing mode must be FIXED, MARKUP or MARGIN.', 422);
            return;
        }
        $autoPriceUpdate = self::parseStorefrontFlag($request->body('auto_price_update'));
        if ($autoPriceUpdate === -1) {
            Response::error('auto_price_update must be true or false.', 422);
            return;
        }
        $autoPriceUpdate = $autoPriceUpdate ?? (int)($prod['auto_price_update'] ?? 0);
        $showOnStorefront = self::parseStorefrontFlag($request->body('show_on_storefront'));
        if ($showOnStorefront === -1) {
            Response::error('show_on_storefront must be true or false.', 422);
            return;
        }
        $showOnStorefront = $showOnStorefront ?? (int)($prod['show_on_storefront'] ?? 1);
        if ($pricingMode === 'MARGIN' && $marginPercentage >= 100) {
            Response::error('Target margin percentage must be strictly less than 100%.', 422);
            return;
        }
        $changeReason = InputValidation::text(
            $request, 'change_reason', 1000, 'Manual product catalog update'
        );
        if ($changeReason === null) {
            Response::error('Change reason must be plain text of 1000 characters or less.', 422);
            return;
        }
        // Dynamic formula calculation if selling price is not explicitly set or when using dynamic pricing
        if ($purchasePrice > 0) {
            if ($pricingMode === 'MARKUP' && $markupPercentage > 0) {
                // If selling price was unchanged or user is applying the markup mode
                $calculatedSelling = round($purchasePrice * (1 + ($markupPercentage / 100)), 2);
                if ($sellingPrice <= 0 || (($request->body('selling_price') === null || $request->body('selling_price') === '') && (float)$prod['purchase_price'] != $purchasePrice)) {
                    $sellingPrice = $calculatedSelling;
                }
            } elseif ($pricingMode === 'MARGIN' && $marginPercentage > 0 && $marginPercentage < 100) {
                $calculatedSelling = round($purchasePrice / (1 - ($marginPercentage / 100)), 2);
                if ($sellingPrice <= 0 || (($request->body('selling_price') === null || $request->body('selling_price') === '') && (float)$prod['purchase_price'] != $purchasePrice)) {
                    $sellingPrice = $calculatedSelling;
                }
            }
        }

        if ($sellingPrice > 999999999999.99) {
            Response::error('Calculated selling price is too large. Reduce the purchase price or percentage.', 422);
            return;
        }

        // SKU/barcode uniqueness + ambiguity guard (L-13). The
        // ambiguity part only bites when SKU or barcode actually
        // changed, so a legacy cross-match does not trap
        // unrelated edits.
        $skuBarcodeChanged = strcasecmp($sku, (string)$prod['sku']) !== 0
            || strcasecmp((string)$barcode, (string)($prod['barcode'] ?? '')) !== 0;
        $skuBarcodeError = self::skuBarcodeError(
            $pdo, $sku, $barcode, $id, $skuBarcodeChanged
        );
        if ($skuBarcodeError !== null) {
            $message = $skuBarcodeError[0];
            if ($skuBarcodeError[1] === 409
                && str_contains($message, 'this SKU already exists')) {
                $message = 'Another product with this SKU already exists.';
            } elseif ($skuBarcodeError[1] === 409
                && str_contains($message, 'this Barcode already exists')) {
                $message = 'Another product with this Barcode already exists.';
            }
            Response::error($message, $skuBarcodeError[1]);
            return;
        }

        $oldCost = (float)$prod['purchase_price'];
        $oldSelling = (float)$prod['selling_price'];
        $oldWholesale = (float)($prod['wholesale_price'] ?? 0);
        // 4dp cost: a 0.0005 change is a real cost change.
        $costChanged = abs($purchasePrice - $oldCost) > 0.00005;
        $priceChanged = abs($sellingPrice - $oldSelling) > 0.001;
        $wholesaleChanged = abs($wholesalePrice - $oldWholesale) > 0.001;

        $costChangePercent = (float)($prod['cost_change_percent'] ?? 0);
        $previousCost = (float)($prod['previous_cost'] ?? $oldCost);

        if ($costChanged) {
            $previousCost = $oldCost;
            $costChangePercent = $oldCost > 0 ? round((($purchasePrice - $oldCost) / $oldCost) * 100, 2) : 0.0;
        }

        // F-06: catalog update + remaining-batch reprice in ONE
        // transaction. POS prices come from the FIFO batches, so a
        // manual selling/wholesale price change that only updated
        // the catalog left existing stock selling at the old price
        // (bulk-price-update already repriced batches; single
        // update did not). Batch unit_cost is NOT rewritten on a
        // manual purchase_price change: that price is the last-cost
        // reference for future inward/legacy valuation, and
        // rewriting historical batch costs is an owner policy
        // decision (flagged in the batch report).
        Database::beginTransaction();
        try {
            $lockStmt = $pdo->prepare("SELECT id, unit, current_stock, updated_at FROM products WHERE id = ? FOR UPDATE");
            $lockStmt->execute([$id]);
            $lockedProd = $lockStmt->fetch(PDO::FETCH_ASSOC);
            if (!$lockedProd) {
                Database::rollBack();
                Response::error('Product not found.', 404);
                return;
            }
            // S-04: compared under the FOR UPDATE row lock, so no
            // concurrent save can slip between check and UPDATE.
            if ((string)$lockedProd['updated_at'] !== $expectedUpdatedAt) {
                Database::rollBack();
                Response::error(
                    'This product was changed by someone else after you opened it '
                    . "(last saved {$lockedProd['updated_at']}). Nothing was saved; "
                    . 'reload the product, check the latest values, then apply your change again.',
                    409
                );
                return;
            }
            // BIZ-10: the unit is locked once stock or any history
            // exists. There is no unit-conversion model (ton<->kg
            // etc. is an owner decision, not built here), so
            // relabelling would silently reinterpret every stored
            // quantity, batch and bill line. A brand-new product
            // with no stock/history may still fix a wrong unit.
            $newUnit = trim((string)$unit);
            $oldUnit = trim((string)$lockedProd['unit']);
            if (strcasecmp($newUnit, $oldUnit) !== 0) {
                $histStmt = $pdo->prepare(
                    "SELECT
                       (SELECT COUNT(*) FROM branch_stocks WHERE product_id = ? AND current_stock <> 0)
                     + (SELECT COUNT(*) FROM inventory_batches WHERE product_id = ?)
                     + (SELECT COUNT(*) FROM sale_items WHERE product_id = ?)
                     + (SELECT COUNT(*) FROM purchase_items WHERE product_id = ?)
                     + (SELECT COUNT(*) FROM inventory_transactions WHERE product_id = ?)"
                );
                $histStmt->execute([$id, $id, $id, $id, $id]);
                if ((float)$lockedProd['current_stock'] != 0.0
                    || (int)$histStmt->fetchColumn() > 0) {
                    Database::rollBack();
                    Response::error(
                        "Unit cannot be changed from '{$oldUnit}' to '{$newUnit}' because this product already has stock or history in {$oldUnit}. "
                        . 'Changing the label would reinterpret all existing quantities. Create a new product in the correct unit instead.',
                        422
                    );
                    return;
                }
                $unit = $newUnit;
            } else {
                $unit = $oldUnit;
            }
            $hasVariants = self::hasVariantColumns($pdo);
            if (!$hasVariants && array_filter($variant) !== []) {
                Database::rollBack();
                Response::error('Variant fields (group/colour/packing) need migration 050 on this server first. Run it, then save again — nothing was saved.', 409);
                return;
            }
            $variantSet = $hasVariants
                ? ', variant_group = ?, color_name = ?, color_code = ?, packing = ?' : '';
            $update = $pdo->prepare("
                UPDATE products SET
                    sku = ?, barcode = ?, name = ?, category_id = ?, subcategory_id = ?,
                    brand = ?, description = ?, unit = ?, purchase_price = ?, previous_cost = ?,
                    cost_change_percent = ?, selling_price = ?, wholesale_price = ?,
                    pricing_mode = ?, markup_percentage = ?, margin_percentage = ?, auto_price_update = ?,
                    last_cost_update = " . ($costChanged ? "NOW()" : "last_cost_update") . ",
                    minimum_stock = ?, supplier_id = ?, image_url = ?, show_on_storefront = ?, status = ?{$variantSet}
                WHERE id = ?
            ");
            $updateValues = [
                $sku, $barcode, $name, $categoryId, $subcategoryId,
                $brand, $description, $unit, $purchasePrice, $previousCost,
                $costChangePercent, $sellingPrice, $wholesalePrice,
                $pricingMode, $markupPercentage, $marginPercentage, $autoPriceUpdate,
                $minStock, $supplierId, $imageUrl, $showOnStorefront, $status,
            ];
            if ($hasVariants) {
                array_push($updateValues, $variant['variant_group'], $variant['color_name'], $variant['color_code'], $variant['packing']);
            }
            $updateValues[] = $id;
            $update->execute($updateValues);

            // L-13 threshold handling. List/detail read
            // COALESCE(branch_stocks.minimum_stock,
            // products.minimum_stock), so branch rows that were
            // following the old catalog threshold must follow the
            // new one or the edit appears to revert. But the old
            // blanket UPDATE overwrote every branch's own
            // customized threshold. Now only rows still equal to
            // the OLD catalog value follow; a branch set to a
            // different value keeps it. The same statement seeds
            // a missing row for every branch (e.g. one that was
            // INACTIVE when the product was created) at zero
            // stock with the new threshold, 0 included.
            $pdo->prepare(
                "INSERT INTO branch_stocks (branch_id, product_id, current_stock, minimum_stock)
                 SELECT id, ?, 0, ? FROM branches
                 ON DUPLICATE KEY UPDATE minimum_stock = IF(
                     ABS(minimum_stock - ?) < 0.005,
                     VALUES(minimum_stock), minimum_stock)"
            )->execute([$id, $minStock, (float)$prod['minimum_stock']]);

            $batchesRepriced = 0;
            if ($priceChanged || $wholesaleChanged) {
                // L-13/S-05 batch-price flattening fix: only batches
                // whose price was MIRRORING the old catalog price
                // (equal, or unset 0.00) follow the new catalog
                // price — for wholesale exactly as for retail. A
                // batch deliberately priced differently (e.g. an
                // opening-stock row with its own price) keeps its
                // price instead of being flattened to the catalog
                // price. Before S-05 an explicit wholesale change
                // rewrote EVERY batch's wholesale price, erasing
                // per-batch wholesale differentials that retail
                // already preserved. Wholesale also mirrors retail
                // when it was only mirroring the old retail price
                // and no explicit wholesale change was made.
                $batchUpd = $pdo->prepare(
                    "UPDATE inventory_batches
                     SET retail_selling_price = CASE
                             WHEN ? AND (retail_selling_price <= 0
                                  OR ABS(retail_selling_price - ?) < 0.005)
                             THEN ? ELSE retail_selling_price END,
                         wholesale_selling_price = CASE
                             WHEN ? AND (wholesale_selling_price <= 0
                                  OR ABS(wholesale_selling_price - ?) < 0.005
                                  OR ABS(wholesale_selling_price - ?) < 0.005)
                             THEN ?
                             WHEN ? AND (wholesale_selling_price <= 0
                                  OR ABS(wholesale_selling_price - ?) < 0.005)
                             THEN ? ELSE wholesale_selling_price END
                     WHERE product_id = ? AND remaining_quantity > 0"
                );
                $batchUpd->execute([
                    $priceChanged ? 1 : 0, $oldSelling, $sellingPrice,
                    $wholesaleChanged ? 1 : 0, $oldWholesale, $oldSelling,
                    $wholesalePrice > 0 ? $wholesalePrice : $sellingPrice,
                    $priceChanged ? 1 : 0, $oldSelling, $sellingPrice,
                    $id,
                ]);
                $batchesRepriced = $batchUpd->rowCount();
            }

            // F-05/M-21: WAC is derived from the positive batch
            // layers (SUM(qty*cost)/SUM(qty), qty > 0), never from
            // net global stock, so a negative branch cannot distort
            // it. With no remaining batches the WAC reference
            // follows the manual cost change instead.
            if ($costChanged) {
                $batchWac = InventoryBatchHelper::batchWeightedAvgCost($pdo, $id);
                $pdo->prepare("UPDATE products SET weighted_avg_cost = ? WHERE id = ?")
                    ->execute([$batchWac ?? $purchasePrice, $id]);
            }

            // Audit price or cost history if modified (strictly record only if changed)
            if ($costChanged || $priceChanged || $wholesaleChanged) {
                $priceChangePercent = ($oldSelling > 0 && $priceChanged) ? round((($sellingPrice - $oldSelling) / $oldSelling) * 100, 2) : 0.0;
                $reason = $changeReason;
                $pdo->prepare("
                    INSERT INTO product_price_history (
                        product_id, branch_id, old_cost, new_cost, cost_change_percent,
                        old_selling_price, new_selling_price, price_change_percent,
                        pricing_mode, reason, user_id
                    ) VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ")->execute([
                    $id, $oldCost, $purchasePrice, $costChangePercent,
                    $oldSelling, $sellingPrice, $priceChangePercent,
                    $pricingMode, $reason, $session['userId']
                ]);
            }

            Auth::logAudit($session['userId'], 'UPDATE_PRODUCT', 'Products', $id, "Updated product: {$name} ({$sku})" . ($batchesRepriced > 0 ? "; {$batchesRepriced} remaining batches repriced" : ''), $request->getClientIp());

            $updatedAtStmt = $pdo->prepare("SELECT updated_at FROM products WHERE id = ?");
            $updatedAtStmt->execute([$id]);
            $newUpdatedAt = $updatedAtStmt->fetchColumn();

            Database::commit();
            Response::success(
                [
                    'batches_repriced' => $batchesRepriced,
                    'updated_at' => $newUpdatedAt !== false ? (string)$newUpdatedAt : null,
                ],
                'Product updated successfully'
                    . ($batchesRepriced > 0 ? " ({$batchesRepriced} stock batches repriced)." : '')
            );
        } catch (\Throwable $e) {
            Database::rollBack();
            if ($e instanceof \PDOException && (string)$e->getCode() === '23000') {
                Response::error('Another product with this SKU or barcode already exists. Nothing was saved.', 409);
                return;
            }
            error_log("Failed to update product: " . $e->getMessage());
            Response::error('Unable to update product. Please verify inputs and try again.', 500);
        }
    }

    /**
     * GET /api/products/{id}/price-history
     */
    public function priceHistory(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare("
            SELECT 
                ph.*,
                u.name as changed_by_name,
                u.name as user_name,
                b.name as branch_name
            FROM product_price_history ph
            LEFT JOIN users u ON ph.user_id = u.id
            LEFT JOIN branches b ON ph.branch_id = b.id
            WHERE ph.product_id = ?
            ORDER BY ph.created_at DESC, ph.id DESC
            LIMIT 200
        ");
        $stmt->execute([$id]);
        $history = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($history as &$h) {
            $h['id'] = (int)$h['id'];
            $h['product_id'] = (int)$h['product_id'];
            $h['old_cost'] = (float)$h['old_cost'];
            $h['new_cost'] = (float)$h['new_cost'];
            $h['cost_change_percent'] = (float)$h['cost_change_percent'];
            $h['old_selling_price'] = (float)$h['old_selling_price'];
            $h['new_selling_price'] = (float)$h['new_selling_price'];
            $h['price_change_percent'] = (float)$h['price_change_percent'];
        }

        Response::success($history);
    }

    /**
     * GET /api/products/{id}/batches
     */
    public function batches(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);
        // B-07: strict branch_id, 'all' keeps the unfiltered list.
        [$branchOk, $branchId] = InputValidation::branchId($request->query('branch_id'), true);
        if (!$branchOk) {
            Response::error('branch_id must be a valid branch number or all.', 422);
            return;
        }
        $pdo = Database::getConnection();

        $query = "
            SELECT 
                ib.*,
                b.name as branch_name,
                s.company as supplier_name,
                p.purchase_number
            FROM inventory_batches ib
            LEFT JOIN branches b ON ib.branch_id = b.id
            LEFT JOIN suppliers s ON ib.supplier_id = s.id
            LEFT JOIN purchases p ON ib.purchase_id = p.id
            WHERE ib.product_id = ?
        ";
        $bindings = [$id];
        if ($branchId !== null) {
            $query .= " AND ib.branch_id = ?";
            $bindings[] = $branchId;
        }
        $query .= " ORDER BY ib.remaining_quantity > 0 DESC, ib.received_date DESC, ib.id DESC LIMIT 500";

        $stmt = $pdo->prepare($query);
        $stmt->execute($bindings);
        $batches = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($batches as &$batch) {
            $batch['id'] = (int)$batch['id'];
            $batch['unit_cost'] = (float)$batch['unit_cost'];
            $batch['initial_quantity'] = (float)$batch['initial_quantity'];
            $batch['remaining_quantity'] = (float)$batch['remaining_quantity'];
        }

        Response::success($batches);
    }

    /**
     * POST /api/products/bulk-price-update (ADMIN only)
     *
     * Contract sent by BulkPriceModal.tsx:
     *   action_type: RECALCULATE_FROM_COST | PERCENTAGE_INCREASE |
     *                PERCENTAGE_DECREASE | FIXED_AMOUNT_ADD
     *   adjustment_value: percent or Rs. amount (signed by the modal,
     *                     magnitude used; unused for
     *                     RECALCULATE_FROM_COST)
     *   round_to: 0 (exact) | 1 | 5 | 10 | 50 (nearest)
     *   category_id / supplier_id: optional scope (absent = all)
     *   reason: audit reason
     * Legacy field names (adjustment_type PERCENT/FIXED_AMOUNT/
     * RECALCULATE_FROM_COST, value, product_ids) keep working with
     * their signed-value semantics. Response carries updated_count both
     * in data and at top level (the modal reads the top level).
     */
    public function bulkPriceUpdate(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        // BE-01: honour the Idempotency-Key the modal already sends.
        // A retried percentage/fixed adjustment must not compound
        // prices catalog-wide: same key + same payload replays the
        // stored result, same key + different payload is a 409
        // (existing Idempotency convention). Checked before payload
        // validation so a changed retry is a 409, not a 422.
        $idempotencyKey = Idempotency::requireKey($request, 'update bulk prices');
        $idempotencyHash = Idempotency::requestHash(
            ['scope' => 'bulk_price_update', 'user_id' => (int)$session['userId']],
            $request->body()
        );
        if ($idempotencyKey !== null) {
            $record = Idempotency::findRecord(
                Database::getConnection(), 'bulk_price_update', $idempotencyKey, $idempotencyHash
            );
            if ($record !== null) {
                Idempotency::replayRecord($record, 'Bulk price update already applied. Returning the original result.');
            }
        }

        $productIds = $request->body('product_ids', []);
        // L-17: a non-array product_ids must never fall through to
        // the category/supplier (potentially all-products) scope.
        if ($productIds !== null && $productIds !== [] && !is_array($productIds)) {
            Response::error('product_ids must be an array of product IDs.', 422);
            return;
        }
        if (is_array($productIds)) {
            foreach ($productIds as $pid) {
                if (!is_numeric($pid) || (int)$pid <= 0) {
                    Response::error('product_ids must contain only positive product IDs.', 422);
                    return;
                }
            }
        }
        $categoryId = $request->body('category_id');
        $supplierId = $request->body('supplier_id');
        $reason = InputValidation::text($request, 'reason', 1000, 'Bulk price adjustment');
        if ($reason === null) {
            Response::error('Reason must be plain text of 1000 characters or less.', 422);
            return;
        }
        $reason = $reason !== '' ? $reason : 'Bulk price adjustment';

        $actionType = strtoupper(trim((string)(
            $request->body('action_type') ?? $request->body('adjustment_type', 'PERCENT')
        )));
        $valueRaw = $request->body('adjustment_value') ?? $request->body('value', 0);
        if (!is_numeric($valueRaw)) {
            Response::error('Adjustment value must be a number.', 422);
            return;
        }
        $value = (float)$valueRaw;
        $roundToRaw = $request->body('round_to', 0);
        if (!is_numeric($roundToRaw) || !in_array((float)$roundToRaw, [0.0, 1.0, 5.0, 10.0, 50.0], true)) {
            Response::error('round_to must be one of 0, 1, 5, 10 or 50.', 422);
            return;
        }
        $roundTo = (float)$roundToRaw;

        // Lowercase legacy aliases from the modal's adjustment_type.
        $actionType = [
            'FIXED' => 'FIXED_AMOUNT',
        ][$actionType] ?? $actionType;
        $validActions = ['RECALCULATE_FROM_COST', 'PERCENTAGE_INCREASE',
            'PERCENTAGE_DECREASE', 'FIXED_AMOUNT_ADD', 'PERCENT', 'FIXED_AMOUNT'];
        if (!in_array($actionType, $validActions, true)) {
            Response::error('Invalid bulk price action_type.', 422);
            return;
        }
        // S-06 direction/zero rules, never a silent inversion or
        // no-op: directional actions carry direction in the action
        // itself. The modal sends a signed adjustment_value
        // (decrease negative, increase/add positive), so a negative
        // PERCENTAGE_DECREASE is read as its magnitude, but a
        // negative PERCENTAGE_INCREASE / FIXED_AMOUNT_ADD is a
        // contradictory instruction and is rejected instead of
        // being abs()-flipped into the opposite price move.
        // Legacy PERCENT/FIXED_AMOUNT keep signed semantics, but
        // zero and a percent at/below -100 (price to zero or
        // negative, previously floored and silently skipped per
        // product) are rejected up front.
        if (!is_finite($value)) {
            Response::error('Adjustment value must be a finite number.', 422);
            return;
        }
        if (in_array($actionType, ['PERCENTAGE_INCREASE', 'FIXED_AMOUNT_ADD'], true)
            && $value < 0) {
            Response::error(
                'Adjustment value must be positive for ' . $actionType
                . '; use PERCENTAGE_DECREASE (or a signed legacy PERCENT/FIXED_AMOUNT) to lower prices.',
                422
            );
            return;
        }
        if (in_array($actionType, ['PERCENTAGE_INCREASE', 'PERCENTAGE_DECREASE', 'FIXED_AMOUNT_ADD', 'PERCENT', 'FIXED_AMOUNT'], true)) {
            if ($value == 0.0) {
                Response::error('Adjustment value must not be zero; nothing would change.', 422);
                return;
            }
            if ($actionType === 'PERCENTAGE_DECREASE') {
                $value = abs($value);
            }
        }
        if (($actionType === 'PERCENTAGE_DECREASE' && $value >= 100)
            || ($actionType === 'PERCENT' && $value <= -100)) {
            Response::error('Percentage decrease must be less than 100%.', 422);
            return;
        }

        $pdo = Database::getConnection();
        Database::beginTransaction();

        try {
            // Claim the key inside the price-update transaction: the
            // record and the new prices commit or roll back together,
            // and a concurrent duplicate blocks on the unique index,
            // then replays via the catch below.
            $idempotencyRecordId = $idempotencyKey !== null
                ? Idempotency::claim($pdo, 'bulk_price_update', $idempotencyKey, $idempotencyHash, (int)$session['userId'])
                : null;

            $query = "SELECT id, name, sku, purchase_price, selling_price, pricing_mode, markup_percentage, margin_percentage FROM products WHERE status = 'active'";
            $bindings = [];

            if (!empty($productIds) && is_array($productIds)) {
                $productIds = array_values(array_filter(array_map('intval', $productIds)));
                if ($productIds === []) {
                    throw new \InvalidArgumentException('No valid product_ids supplied.');
                }
                $placeholders = implode(',', array_fill(0, count($productIds), '?'));
                $query .= " AND id IN ({$placeholders})";
                $bindings = $productIds;
            } else {
                if ($categoryId && $categoryId !== 'all') {
                    $query .= " AND category_id = ?";
                    $bindings[] = (int)$categoryId;
                }
                if ($supplierId && $supplierId !== 'all') {
                    $query .= " AND supplier_id = ?";
                    $bindings[] = (int)$supplierId;
                }
            }
            $query .= " ORDER BY id ASC FOR UPDATE";

            $stmt = $pdo->prepare($query);
            $stmt->execute($bindings);
            $products = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $updatedCount = 0;
            $batchesUpdated = 0;
            // S-06: every product the action could not move is
            // counted with a reason, and a run that changes
            // nothing at all is a 422 below, never a silent
            // "Successfully updated prices for 0 products".
            $skippedCount = 0;
            $skippedReasons = [];
            $updStmt = $pdo->prepare("UPDATE products SET selling_price = ? WHERE id = ?");
            // POS prices come from the FIFO batches actually consumed
            // (major 3), so a bulk price change must move the
            // remaining batches' retail price in the same transaction
            // or old stock keeps selling at the old price while the
            // screen says "updated".
            //
            // L-13 batch-price flattening fix: batches are no
            // longer all flattened to the new catalog price. A
            // percentage change scales each batch's own retail
            // price by the same factor, a fixed-amount change adds
            // the same delta to each batch, and RECALCULATE_FROM_COST
            // only moves batches that were mirroring the old
            // catalog price (equal or unset). A batch deliberately
            // priced differently keeps its differential. A batch
            // wholesale price that was only mirroring the old
            // retail price (equal or unset) follows the new catalog
            // price; a real wholesale price is left alone.
            // Depleted batches keep their historical price.
            $batchScaleStmt = $pdo->prepare(
                "UPDATE inventory_batches
                 SET retail_selling_price = CASE
                         WHEN retail_selling_price > 0
                         THEN ROUND(retail_selling_price * ?, 2)
                         ELSE ? END,
                     wholesale_selling_price = CASE
                         WHEN wholesale_selling_price <= 0
                           OR ABS(wholesale_selling_price - ?) < 0.005
                         THEN ? ELSE wholesale_selling_price END
                 WHERE product_id = ? AND remaining_quantity > 0"
            );
            $batchDeltaStmt = $pdo->prepare(
                "UPDATE inventory_batches
                 SET retail_selling_price = CASE
                         WHEN retail_selling_price > 0
                         THEN GREATEST(0, ROUND(retail_selling_price + ?, 2))
                         ELSE ? END,
                     wholesale_selling_price = CASE
                         WHEN wholesale_selling_price <= 0
                           OR ABS(wholesale_selling_price - ?) < 0.005
                         THEN ? ELSE wholesale_selling_price END
                 WHERE product_id = ? AND remaining_quantity > 0"
            );
            $batchMirrorStmt = $pdo->prepare(
                "UPDATE inventory_batches
                 SET retail_selling_price = CASE
                         WHEN retail_selling_price <= 0
                           OR ABS(retail_selling_price - ?) < 0.005
                         THEN ? ELSE retail_selling_price END,
                     wholesale_selling_price = CASE
                         WHEN wholesale_selling_price <= 0
                           OR ABS(wholesale_selling_price - ?) < 0.005
                         THEN ? ELSE wholesale_selling_price END
                 WHERE product_id = ? AND remaining_quantity > 0"
            );
            $histStmt = $pdo->prepare("
                INSERT INTO product_price_history (
                    product_id, branch_id, old_cost, new_cost, cost_change_percent,
                    old_selling_price, new_selling_price, price_change_percent,
                    pricing_mode, reason, user_id
                ) VALUES (?, NULL, ?, ?, 0.00, ?, ?, ?, ?, ?, ?)
            ");

            foreach ($products as $p) {
                $oldPrice = (float)$p['selling_price'];
                $cost = (float)$p['purchase_price'];
                $newPrice = $oldPrice;

                switch ($actionType) {
                    case 'PERCENTAGE_INCREASE':
                    case 'PERCENT':
                        $newPrice = $oldPrice * (1 + ($value / 100));
                        break;
                    case 'PERCENTAGE_DECREASE':
                        $newPrice = $oldPrice * (1 - ($value / 100));
                        break;
                    case 'FIXED_AMOUNT_ADD':
                    case 'FIXED_AMOUNT':
                        $newPrice = $oldPrice + $value;
                        break;
                    case 'RECALCULATE_FROM_COST':
                        $mode = $p['pricing_mode'] ?: 'FIXED';
                        $markup = (float)($p['markup_percentage'] ?? 0);
                        $margin = (float)($p['margin_percentage'] ?? 0);
                        if ($mode === 'MARKUP' && $markup > 0) {
                            $newPrice = $cost * (1 + ($markup / 100));
                        } elseif ($mode === 'MARGIN' && $margin > 0 && $margin < 100) {
                            $newPrice = $cost / (1 - ($margin / 100));
                        }
                        break;
                }

                $newPrice = round(max(0.0, $newPrice), 2);
                if ($roundTo > 0 && $newPrice > 0) {
                    $rounded = round($newPrice / $roundTo) * $roundTo;
                    // Never round a real price down to zero.
                    $newPrice = round($rounded > 0 ? $rounded : $newPrice, 2);
                }

                if ($newPrice > 0) {
                    if (in_array($actionType, ['PERCENTAGE_INCREASE', 'PERCENTAGE_DECREASE', 'PERCENT'], true)
                        && $oldPrice > 0) {
                        $batchScaleStmt->execute([
                            $newPrice / $oldPrice, $newPrice,
                            $oldPrice, $newPrice, $p['id'],
                        ]);
                        $batchesUpdated += $batchScaleStmt->rowCount();
                    } elseif (in_array($actionType, ['FIXED_AMOUNT_ADD', 'FIXED_AMOUNT'], true)) {
                        $batchDeltaStmt->execute([
                            round($newPrice - $oldPrice, 2), $newPrice,
                            $oldPrice, $newPrice, $p['id'],
                        ]);
                        $batchesUpdated += $batchDeltaStmt->rowCount();
                    } else {
                        // RECALCULATE_FROM_COST (or a percentage on
                        // a zero catalog price): only mirroring
                        // batches follow the recalculated price.
                        $batchMirrorStmt->execute([
                            $oldPrice, $newPrice, $oldPrice, $newPrice, $p['id'],
                        ]);
                        $batchesUpdated += $batchMirrorStmt->rowCount();
                    }
                }
                if ($newPrice <= 0) {
                    $skippedCount++;
                    $skippedReasons['price_would_be_zero'] =
                        ($skippedReasons['price_would_be_zero'] ?? 0) + 1;
                } elseif (abs($newPrice - $oldPrice) <= 0.001) {
                    $skippedCount++;
                    $skipReason = $actionType === 'RECALCULATE_FROM_COST'
                        ? 'no_markup_or_margin_to_recalculate'
                        : 'rounded_price_unchanged';
                    $skippedReasons[$skipReason] =
                        ($skippedReasons[$skipReason] ?? 0) + 1;
                }
                if (abs($newPrice - $oldPrice) > 0.001 && $newPrice > 0) {
                    $updStmt->execute([$newPrice, $p['id']]);
                    $priceChangePercent = $oldPrice > 0 ? round((($newPrice - $oldPrice) / $oldPrice) * 100, 2) : 0.0;
                    $histStmt->execute([
                        $p['id'],
                        $cost,
                        $cost,
                        $oldPrice,
                        $newPrice,
                        $priceChangePercent,
                        $p['pricing_mode'] ?: 'FIXED',
                        $reason,
                        $session['userId']
                    ]);
                    $updatedCount++;
                }
            }

            if ($products === []) {
                throw new \InvalidArgumentException(
                    'No active products matched the selected scope, so no prices were changed. '
                    . 'Check the product/category/supplier selection (inactive products are excluded).'
                );
            }
            if ($updatedCount === 0 && $batchesUpdated === 0) {
                throw new \InvalidArgumentException(
                    'Bulk price update changed nothing: all ' . count($products)
                    . ' matched product(s) were skipped ('
                    . implode(', ', array_map(
                        static fn($k, $v) => "{$k}: {$v}",
                        array_keys($skippedReasons), array_values($skippedReasons)
                    ))
                    . '). No prices were changed.'
                );
            }

            Auth::logAudit(
                $session['userId'],
                'BULK_PRICE_UPDATE',
                'Products',
                null,
                "Bulk updated prices for {$updatedCount} products, {$batchesUpdated} remaining batches ({$actionType}). Reason: {$reason}",
                $request->getClientIp()
            );

            $resultPayload = [
                'updated_count' => $updatedCount,
                'batches_updated' => $batchesUpdated,
                'matched_count' => count($products),
                'skipped_count' => $skippedCount,
                'skipped_reasons' => $skippedReasons,
            ];
            if ($idempotencyRecordId !== null) {
                Idempotency::complete($pdo, $idempotencyRecordId, 'bulk_price_update', null, $resultPayload);
            }

            Database::commit();
            $resultPayload['idempotent_replay'] = false;
            Response::success(
                $resultPayload,
                "Successfully updated prices for {$updatedCount} products ({$batchesUpdated} stock batches repriced)"
                    . ($skippedCount > 0 ? "; {$skippedCount} product(s) skipped unchanged." : '.'),
                200,
                ['updated_count' => $updatedCount, 'batches_updated' => $batchesUpdated,
                 'matched_count' => count($products), 'skipped_count' => $skippedCount,
                 'skipped_reasons' => $skippedReasons]
            );
        } catch (\InvalidArgumentException $e) {
            Database::rollBack();
            Response::error($e->getMessage(), 422);
        } catch (\Throwable $e) {
            Database::rollBack();
            if ($idempotencyKey !== null && Idempotency::isUniqueViolation($e)) {
                $record = Idempotency::findRecord($pdo, 'bulk_price_update', $idempotencyKey, $idempotencyHash);
                if ($record !== null) {
                    Idempotency::replayRecord($record, 'Bulk price update already applied. Returning the original result.');
                }
            }
            error_log("Failed bulk price update: " . $e->getMessage());
            Response::error('Failed to perform bulk price update.', 500);
        }
    }

    /**
     * DELETE /api/products/{id} (ADMIN only)
     */
    public function destroy(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);

        $pdo = Database::getConnection();

        // Batch 2 audit item 34: the whole delete is one transaction.
        // Before, branch_stocks was deleted first and a later FK failure
        // on products (purchase/quotation/transfer/return history) left
        // a partial delete: stock rows gone, product still present.
        Database::beginTransaction();
        try {
            $productStmt = $pdo->prepare("SELECT id FROM products WHERE id = ? FOR UPDATE");
            $productStmt->execute([$id]);
            if (!$productStmt->fetch(PDO::FETCH_ASSOC)) {
                Database::rollBack();
                Response::error('Product not found.', 404);
                return;
            }

            // Check if product is tied to sales
            $saleCheck = $pdo->prepare("SELECT COUNT(*) FROM sale_items WHERE product_id = ?");
            $saleCheck->execute([$id]);
            if ((int)$saleCheck->fetchColumn() > 0) {
                // Soft-delete to discontinued to preserve historical accounting
                $pdo->prepare("UPDATE products SET status = 'discontinued' WHERE id = ?")->execute([$id]);
                $pdo->prepare(
                    'INSERT INTO audit_logs (user_id, action, module, record_id, details, ip_address)
                     VALUES (?, ?, ?, ?, ?, ?)'
                )->execute([
                    (int)$session['userId'], 'DELETE_PRODUCT', 'Products', $id,
                    "Product ID: {$id} has sales history; status changed to discontinued",
                    substr($request->getClientIp(), 0, 45),
                ]);
                Database::commit();
                Response::success(null, 'Product has historical sales transactions. Status changed to "discontinued" to preserve accounting integrity.');
                return;
            }

            $pdo->prepare("DELETE FROM branch_stocks WHERE product_id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM products WHERE id = ?")->execute([$id]);

            // Direct audit insert (not Auth::logAudit, which swallows
            // failures) so the audit row commits/rolls back with the delete.
            $pdo->prepare(
                'INSERT INTO audit_logs (user_id, action, module, record_id, details, ip_address)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([
                (int)$session['userId'],
                'DELETE_PRODUCT',
                'Products',
                $id,
                "Deleted product ID: {$id}",
                substr($request->getClientIp(), 0, 45),
            ]);

            Database::commit();
            Response::success(null, 'Product deleted successfully');
        } catch (\Throwable $e) {
            Database::rollBack();
            error_log('Failed to delete product: ' . $e->getMessage());
            if ($e instanceof \PDOException && (string)$e->getCode() === '23000') {
                Response::error('Cannot delete this product because linked records exist (purchases, quotations, transfers or returns). Nothing was deleted. You can set its status to discontinued instead.', 409);
                return;
            }
            Response::error('Unable to delete product. Nothing was deleted. Please try again.', 500);
        }
    }
}
