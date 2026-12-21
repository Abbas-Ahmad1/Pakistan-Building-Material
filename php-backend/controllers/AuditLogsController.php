<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use PDO;

class AuditLogsController
{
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
            $where .= " AND al.module = :module";
            $bindings[':module'] = $module;
        }

        if ($action && $action !== 'all') {
            $where .= " AND al.action = :action";
            $bindings[':action'] = $action;
        }

        if ($search !== '') {
            $where .= " AND (al.details LIKE :search_1 OR u.name LIKE :search_2 OR al.action LIKE :search_3)";
            $bindings[':search_1'] = "%{$search}%";
            $bindings[':search_2'] = "%{$search}%";
            $bindings[':search_3'] = "%{$search}%";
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

        Response::success($logs, '', 200, [
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
        ]);
    }
}
