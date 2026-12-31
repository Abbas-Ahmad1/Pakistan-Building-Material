<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\SearchHelper;
use PDO;

class AuditLogsController
{
    /**
     * Canonical module values actually written to audit_logs (every
     * logAudit / direct-insert call site). The filter accepts each
     * exact value, a comma list for a labelled group (e.g.
     * module=Inventory,Products or module=Purchases,Suppliers), and
     * the legacy frontend value Database (= System + the admin/
     * config modules) so no filter silently returns nothing. A
     * single real module always matches exactly that module.
     * Returned as top-level `modules` for the UI, merged with the
     * DISTINCT module values present in audit_logs (M-09b).
     */
    public const MODULES = [
        'Auth', 'Branches', 'CashDrawer', 'Categories', 'Customers',
        'Expenses', 'GeneralUdhaar', 'Hawala', 'hawala_form_link',
        'hawala_request', 'Inventory', 'LoadingFees', 'OpeningBalances',
        'PaintCards', 'Products', 'Purchases', 'Quotations', 'Sales',
        'Settings', 'Suppliers', 'System', 'Uploads', 'Users', 'Zakat',
    ];

    private const MODULE_ALIASES = [
        'Database'  => ['System', 'Settings', 'Auth', 'Users', 'Branches'],
        'System & DB' => ['System', 'Settings', 'Auth', 'Users', 'Branches'],
    ];

    /**
     * GET /api/audit-logs
     */
    public function index(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        $module = $request->query('module');
        $action = $request->query('action');
        $search = trim((string)$request->query('search', ''));
        $dateFrom = $request->query('date_from');
        $dateTo = $request->query('date_to');
        $limit = max(1, min(1000, (int)($request->query('limit', 100))));
        $offset = max(0, (int)($request->query('offset', 0)));

        $pdo = Database::getConnection();

        $query = "
            SELECT 
                al.*,
                u.name as user_name,
                u.username,
                r.name as user_role
            FROM audit_logs al
            LEFT JOIN users u ON al.user_id = u.id
            LEFT JOIN roles r ON u.role_id = r.id
        ";

        $where = " WHERE 1=1";
        $bindings = [];

        if ($module && $module !== 'all') {
            $modules = self::MODULE_ALIASES[$module]
                ?? array_values(array_filter(array_map('trim', explode(',', (string)$module))));
            $placeholders = [];
            foreach ($modules as $i => $m) {
                $placeholders[] = ':module_' . $i;
                $bindings[':module_' . $i] = $m;
            }
            $where .= ' AND al.module IN (' . implode(', ', $placeholders) . ')';
        }

        if ($action && $action !== 'all') {
            $where .= " AND al.action = :action";
            $bindings[':action'] = $action;
        }

        if ($search !== '') {
            $where .= ' AND (' . SearchHelper::clause('al.details', ':search_1') . ' OR ' . SearchHelper::clause('u.name', ':search_2') . ' OR ' . SearchHelper::clause('al.action', ':search_3') . ')';
            $bindings[':search_1'] = SearchHelper::contains($search);
            $bindings[':search_2'] = SearchHelper::contains($search);
            $bindings[':search_3'] = SearchHelper::contains($search);
        }

        if ($dateFrom) {
            $where .= " AND DATE(al.created_at) >= :d_from";
            $bindings[':d_from'] = $dateFrom;
        }

        if ($dateTo) {
            $where .= " AND DATE(al.created_at) <= :d_to";
            $bindings[':d_to'] = $dateTo;
        }

        $query .= $where . " ORDER BY al.created_at DESC, al.id DESC LIMIT :limit OFFSET :offset";

        $stmt = $pdo->prepare($query);
        foreach ($bindings as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $countStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM audit_logs al
             LEFT JOIN users u ON al.user_id = u.id" . $where
        );
        $countStmt->execute($bindings);
        $total = (int)$countStmt->fetchColumn();

        // M-09b: canonical list merged with every module value
        // actually present in audit_logs, so a future module
        // appears in the filter automatically instead of being
        // unfilterable until this constant is updated. Dedupe is
        // case-insensitive (canonical spelling wins); sorted
        // case-insensitively for the UI.
        $modulesByKey = [];
        foreach (self::MODULES as $canonical) {
            $modulesByKey[strtolower($canonical)] = $canonical;
        }
        $dbModules = $pdo->query(
            "SELECT DISTINCT module FROM audit_logs
             WHERE module IS NOT NULL AND TRIM(module) <> ''"
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach ($dbModules as $dbModule) {
            $dbModule = trim((string)$dbModule);
            if ($dbModule !== '' && !isset($modulesByKey[strtolower($dbModule)])) {
                $modulesByKey[strtolower($dbModule)] = $dbModule;
            }
        }
        $modules = array_values($modulesByKey);
        sort($modules, SORT_STRING | SORT_FLAG_CASE);

        Response::success($logs, '', 200, [
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'modules' => $modules,
        ]);
    }
}
