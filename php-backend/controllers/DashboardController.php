<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use PDO;

class DashboardController
{
    /**
     * GET /api/dashboard/metrics
     */
    public function metrics(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $isCashier = ($session['role'] === 'CASHIER');
        $range = (string)$request->query('range', '7days');
        // Branch scope (Stage E): cashier always own branch; ADMIN all
        // branches or ?branch_id= filter.
        $scopeBranchId = null;
        if ($isCashier) {
            $scopeBranchId = (int)$session['branchId'];
        } elseif ($request->query('branch_id') && $request->query('branch_id') !== 'all') {
            $scopeBranchId = (int)$request->query('branch_id');
        }

        $pdo = Database::getConnection();

        // 1. Today's Core KPIs
        $todaySalesQuery = "
            SELECT 
                COALESCE(SUM(grand_total), 0) as todaySales,
                COALESCE(SUM(gross_profit), 0) as todayProfit,
                COUNT(*) as todayOrdersCount
            FROM sales
            WHERE DATE(sale_date) = CURDATE()
        ";
        $salesBindings = [];
        if ($scopeBranchId !== null) {
            $todaySalesQuery .= " AND branch_id = :branch_id";
            $salesBindings[':branch_id'] = $scopeBranchId;
        }
        $todayStmt = $pdo->prepare($todaySalesQuery);
        $todayStmt->execute($salesBindings);
        $todaySalesRow = $todayStmt->fetch(PDO::FETCH_ASSOC);

        $todayExpQuery = "
            SELECT COALESCE(SUM(amount), 0) as todayExpenses
            FROM expenses
            WHERE DATE(expense_date) = CURDATE()
        ";
        $expBindings = [];
        if ($scopeBranchId !== null) {
            $todayExpQuery .= " AND branch_id = :branch_id";
            $expBindings[':branch_id'] = $scopeBranchId;
        }
        $todayExpStmt = $pdo->prepare($todayExpQuery);
        $todayExpStmt->execute($expBindings);
        $todayExpenseRow = $todayExpStmt->fetch(PDO::FETCH_ASSOC);

        // 2. Inventory Metrics
        $invStmt = $pdo->query("
            SELECT 
                COUNT(*) as totalProducts,
                COALESCE(SUM(current_stock * purchase_price), 0) as totalInventoryCostValue,
                COALESCE(SUM(current_stock * selling_price), 0) as totalInventoryRetailValue,
                SUM(CASE WHEN current_stock <= minimum_stock AND current_stock > 0 THEN 1 ELSE 0 END) as lowStockCount,
                SUM(CASE WHEN current_stock <= 0 THEN 1 ELSE 0 END) as outOfStockCount
            FROM products
            WHERE status = 'active'
        ");
        $inventoryRow = $invStmt->fetch(PDO::FETCH_ASSOC);

        // 3. Customers & Suppliers Ledgers
        $custStmt = $pdo->query("
            SELECT 
                COUNT(*) as totalCustomers,
                COALESCE(SUM(outstanding_balance), 0) as customerOutstandingBalance
            FROM customers
        ");
        $customerRow = $custStmt->fetch(PDO::FETCH_ASSOC);

        $supStmt = $pdo->query("
            SELECT 
                COUNT(*) as totalSuppliers,
                COALESCE(SUM(payable_balance), 0) as supplierPayableBalance
            FROM suppliers
        ");
        $supplierRow = $supStmt->fetch(PDO::FETCH_ASSOC);

        // 4. Sales Trends (Daily / Weekly / Monthly)
        $daysCount = 7;
        if ($range === '30days') $daysCount = 30;
        elseif ($range === 'year') $daysCount = 365;
        elseif ($range === 'today') $daysCount = 1;

        $rawSalesQuery = "
            SELECT 
                DATE(sale_date) as day,
                COALESCE(SUM(grand_total), 0) as sales,
                COALESCE(SUM(gross_profit), 0) as profit
            FROM sales
            WHERE sale_date >= DATE_SUB(NOW(), INTERVAL :days DAY)
        ";
        $trendBindings = [':days' => $daysCount];
        if ($scopeBranchId !== null) {
            $rawSalesQuery .= " AND branch_id = :branch_id";
            $trendBindings[':branch_id'] = $scopeBranchId;
        }
        $rawSalesQuery .= " GROUP BY DATE(sale_date) ORDER BY DATE(sale_date) ASC";

        $salesTrendStmt = $pdo->prepare($rawSalesQuery);
        $salesTrendStmt->execute($trendBindings);
        $rawSales = $salesTrendStmt->fetchAll(PDO::FETCH_ASSOC);

        $rawExpQuery = "
            SELECT 
                DATE(expense_date) as day,
                COALESCE(SUM(amount), 0) as expenses
            FROM expenses
            WHERE expense_date >= DATE_SUB(NOW(), INTERVAL :days DAY)
        ";
        $rawExpBindings = [':days' => $daysCount];
        if ($scopeBranchId !== null) {
            $rawExpQuery .= " AND branch_id = :branch_id";
            $rawExpBindings[':branch_id'] = $scopeBranchId;
        }
        $rawExpQuery .= " GROUP BY DATE(expense_date)";
        $rawExpensesStmt = $pdo->prepare($rawExpQuery);
        $rawExpensesStmt->execute($rawExpBindings);
        $rawExpenses = $rawExpensesStmt->fetchAll(PDO::FETCH_ASSOC);

        $expenseMap = [];
        foreach ($rawExpenses as $exp) {
            $expenseMap[$exp['day']] = (float)$exp['expenses'];
        }

        $chartData = [];
        foreach ($rawSales as $s) {
            $day = (string)$s['day'];
            $chartData[] = [
                'label'    => $day,
                'sales'    => round((float)$s['sales']),
                'profit'   => $isCashier ? 0 : round((float)$s['profit']),
                'expenses' => round($expenseMap[$day] ?? 0.0),
            ];
        }

        if (empty($chartData)) {
            $chartData[] = [
                'label'    => date('Y-m-d'),
                'sales'    => round((float)($todaySalesRow['todaySales'] ?? 0)),
                'profit'   => $isCashier ? 0 : round((float)($todaySalesRow['todayProfit'] ?? 0)),
                'expenses' => round((float)($todayExpenseRow['todayExpenses'] ?? 0)),
            ];
        }

        // 5. Recent Sales
        $recentSalesQuery = "
            SELECT 
                s.id,
                s.invoice_number,
                c.name as customer_name,
                s.grand_total,
                s.paid_amount,
                s.due_amount,
                s.payment_method,
                s.payment_status,
                s.sale_date as created_at,
                u.name as cashier_name
            FROM sales s
            JOIN customers c ON s.customer_id = c.id
            JOIN users u ON s.cashier_id = u.id
        ";
        $recBindings = [];
        if ($scopeBranchId !== null) {
            $recentSalesQuery .= " WHERE s.branch_id = :branch_id";
            $recBindings[':branch_id'] = $scopeBranchId;
        }
        $recentSalesQuery .= " ORDER BY s.sale_date DESC LIMIT 6";
        $recentStmt = $pdo->prepare($recentSalesQuery);
        $recentStmt->execute($recBindings);
        $recentSales = $recentStmt->fetchAll(PDO::FETCH_ASSOC);

        // 6. Low Stock Products
        $lowStockStmt = $pdo->query("
            SELECT 
                p.id,
                p.sku,
                p.name,
                c.name as category_name,
                p.unit,
                p.current_stock,
                p.minimum_stock,
                " . ($isCashier ? "0 as purchase_price," : "p.purchase_price,") . "
                p.selling_price
            FROM products p
            JOIN categories c ON p.category_id = c.id
            WHERE p.status = 'active' AND p.current_stock <= p.minimum_stock
            ORDER BY p.current_stock ASC
            LIMIT 10
        ");
        $lowStockProducts = $lowStockStmt->fetchAll(PDO::FETCH_ASSOC);

        // 7. Per-branch today/month sale + expense (Stage E). ADMIN sees
        // every branch (plus unknown-expense row when present in totals
        // via daily report); cashier only own branch.
        $breakdownStmt = $pdo->prepare("
            SELECT b.id AS branch_id, b.name AS branch_name, b.code AS branch_code,
                COALESCE((SELECT SUM(grand_total) FROM sales
                          WHERE branch_id = b.id AND DATE(sale_date) = CURDATE()), 0) AS today_sales,
                COALESCE((SELECT SUM(amount) FROM expenses
                          WHERE branch_id = b.id AND DATE(expense_date) = CURDATE()), 0) AS today_expenses,
                COALESCE((SELECT SUM(grand_total) FROM sales
                          WHERE branch_id = b.id AND DATE(sale_date) >= DATE_FORMAT(CURDATE(), '%Y-%m-01')), 0) AS month_sales,
                COALESCE((SELECT SUM(amount) FROM expenses
                          WHERE branch_id = b.id AND DATE(expense_date) >= DATE_FORMAT(CURDATE(), '%Y-%m-01')), 0) AS month_expenses
            FROM branches b
            " . ($isCashier ? "WHERE b.id = :own_branch" : "") . "
            ORDER BY b.id ASC
        ");
        $breakdownStmt->execute($isCashier ? [':own_branch' => $scopeBranchId] : []);
        $branchBreakdown = [];
        foreach ($breakdownStmt->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $branchBreakdown[] = [
                'branch_id' => (int)$b['branch_id'],
                'branch_name' => $b['branch_name'],
                'branch_code' => $b['branch_code'],
                'today_sales' => (float)$b['today_sales'],
                'today_expenses' => (float)$b['today_expenses'],
                'month_sales' => (float)$b['month_sales'],
                'month_expenses' => (float)$b['month_expenses'],
            ];
        }

        $metrics = [
            'todaySales'                 => (float)($todaySalesRow['todaySales'] ?? 0),
            'todayProfit'                => $isCashier ? 0 : (float)($todaySalesRow['todayProfit'] ?? 0),
            'todayExpenses'              => (float)($todayExpenseRow['todayExpenses'] ?? 0),
            'todayOrdersCount'           => (int)($todaySalesRow['todayOrdersCount'] ?? 0),
            'totalProducts'              => (int)($inventoryRow['totalProducts'] ?? 0),
            'totalInventoryCostValue'    => $isCashier ? 0 : (float)($inventoryRow['totalInventoryCostValue'] ?? 0),
            'totalInventoryRetailValue'  => (float)($inventoryRow['totalInventoryRetailValue'] ?? 0),
            'lowStockCount'              => (int)($inventoryRow['lowStockCount'] ?? 0),
            'outOfStockCount'            => (int)($inventoryRow['outOfStockCount'] ?? 0),
            'totalCustomers'             => (int)($customerRow['totalCustomers'] ?? 0),
            'totalSuppliers'             => $isCashier ? 0 : (int)($supplierRow['totalSuppliers'] ?? 0),
            'customerOutstandingBalance' => (float)($customerRow['customerOutstandingBalance'] ?? 0),
            'supplierPayableBalance'     => $isCashier ? 0 : (float)($supplierRow['supplierPayableBalance'] ?? 0),
            'chartData'                  => $chartData,
            'recentSales'                => $recentSales,
            'lowStockProducts'           => $lowStockProducts,
            'branch_breakdown'           => $branchBreakdown,
            'scope_branch_id'            => $scopeBranchId,
        ];

        Response::success($metrics);
    }
}
