<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Policy;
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
        $isCashier = (($session['role'] ?? '') !== 'ADMIN');
        $range = (string)$request->query('range', '7days');
        // Branch scope (Stage E): cashier always own branch; ADMIN all
        // branches or ?branch_id= filter.
        $scopeBranchId = null;
        if ($isCashier) {
            $requestedBranch = $request->query('branch_id');
            if ($requestedBranch !== null && $requestedBranch !== '' && $requestedBranch !== 'all'
                && (int)$requestedBranch !== (int)$session['branchId']) {
                Response::error('Forbidden: cashiers can only view their own branch.', 403);
                return;
            }
            if ($requestedBranch === 'all') {
                Response::error('Forbidden: cashiers can only view their own branch.', 403);
                return;
            }
            $scopeBranchId = (int)$session['branchId'];
        } elseif ($request->query('branch_id') && $request->query('branch_id') !== 'all') {
            $scopeBranchId = (int)$request->query('branch_id');
        }

        $pdo = Database::getConnection();

        // 1. Today's Core KPIs. Batch 2 (audit item 31): sales
        // figures are net of returns via net_total (a return lowers
        // net_total and gross_profit on the sale row), here, in the
        // trend chart and in the per-branch breakdown below.
        $todaySalesQuery = "
            SELECT 
                COALESCE(SUM(COALESCE(net_total, grand_total) - COALESCE(loading_fee, 0)), 0) as todaySales,
                COALESCE(SUM(gross_profit - COALESCE(loading_fee, 0)), 0) as todayProfit,
                COUNT(*) as todayOrdersCount
            FROM sales
            WHERE sale_date >= CURDATE() AND sale_date < CURDATE() + INTERVAL 1 DAY AND status = 'COMPLETED'
        ";
        $salesBindings = [];
        if ($scopeBranchId !== null) {
            $todaySalesQuery .= " AND branch_id = :branch_id";
            $salesBindings[':branch_id'] = $scopeBranchId;
        }
        $todayStmt = $pdo->prepare($todaySalesQuery);
        $todayStmt->execute($salesBindings);
        $todaySalesRow = $todayStmt->fetch(PDO::FETCH_ASSOC);

        // General Udhaar dashboard cut (owner-approved 2026-12-31):
        // for ADMIN only, the displayed Today's Sales figure is
        // actual sales - udhaar given today + repayments received
        // today, so shop money given out is visible on the main
        // dashboard. This is display-only: sale records, profit,
        // chart, P&L and reports keep actual figures. Cashiers see
        // actual sales and never receive udhaar amounts. M-04:
        // voids are dated on voided_at (see queries below), so
        // voiding reverses the cut on the void day without
        // restating the original day.
        $todaySalesActual = (float)($todaySalesRow['todaySales'] ?? 0);
        $generalUdhaarGivenToday = 0.0;
        $generalUdhaarRepaidToday = 0.0;
        $udhaarGivenByBranch = [];
        $udhaarRepaidByBranch = [];
        if (!$isCashier) {
            // Pre-038 guard: dashboard must still load before the
            // General Udhaar migration has run. information_schema
            // lookup only (MariaDB rejects SHOW TABLES LIKE ? with
            // a COLLATE clause — proven on the demo).
            $udhaarTableCount = (int)$pdo->query(
                "SELECT COUNT(*) FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME IN ('general_loans', 'general_loan_repayments')"
            )->fetchColumn();
            if ($udhaarTableCount === 2) {
                // M-04 reversal dating: a loan counts as given on
                // its loan_date even if voided LATER (yesterday's
                // card never restates); voiding it today is a
                // reversal TODAY (cash back, like a repayment), so
                // it subtracts from today's given. Same-day
                // give+void nets to zero. Repayments mirror this.
                $givenStmt = $pdo->query(
                    "SELECT branch_id, COALESCE(SUM(net), 0) AS total FROM (
                        SELECT branch_id, amount AS net FROM general_loans
                        WHERE loan_date = CURDATE()
                          AND (status <> 'VOID' OR voided_at IS NULL
                               OR DATE(voided_at) > CURDATE())
                        UNION ALL
                        SELECT branch_id, -amount AS net FROM general_loans
                        WHERE status = 'VOID' AND voided_at IS NOT NULL
                          AND DATE(voided_at) = CURDATE()
                          AND loan_date < CURDATE()
                     ) g GROUP BY branch_id"
                );
                foreach ($givenStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $udhaarGivenByBranch[(int)$row['branch_id']] = (float)$row['total'];
                }
                $repaidStmt = $pdo->query(
                    "SELECT branch_id, COALESCE(SUM(net), 0) AS total FROM (
                        SELECT branch_id, amount AS net FROM general_loan_repayments
                        WHERE repay_date = CURDATE()
                          AND (status = 'ACTIVE' OR voided_at IS NULL
                               OR DATE(voided_at) > CURDATE())
                        UNION ALL
                        SELECT branch_id, -amount AS net FROM general_loan_repayments
                        WHERE status = 'VOID' AND voided_at IS NOT NULL
                          AND DATE(voided_at) = CURDATE()
                          AND repay_date < CURDATE()
                     ) r GROUP BY branch_id"
                );
                foreach ($repaidStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $udhaarRepaidByBranch[(int)$row['branch_id']] = (float)$row['total'];
                }
                if ($scopeBranchId !== null) {
                    $generalUdhaarGivenToday = $udhaarGivenByBranch[$scopeBranchId] ?? 0.0;
                    $generalUdhaarRepaidToday = $udhaarRepaidByBranch[$scopeBranchId] ?? 0.0;
                } else {
                    $generalUdhaarGivenToday = array_sum($udhaarGivenByBranch);
                    $generalUdhaarRepaidToday = array_sum($udhaarRepaidByBranch);
                }
            }
        }
        // True figure, never clamped: if udhaar given today exceeds
        // today's sales, this can go negative — that is the point
        // of the cut, and the card subtitle shows the breakdown.
        $todaySalesDisplayed = round(
            $todaySalesActual - $generalUdhaarGivenToday + $generalUdhaarRepaidToday, 2);

        // M-17: VOID expenses count on expense_date and reverse on
        // voided_at; today is the signed sum of both legs.
        $expHasStatus = Policy::expensesHaveStatus($pdo);
        $todayExpQuery = $expHasStatus ? "
            SELECT COALESCE(SUM(
                CASE WHEN expense_date >= CURDATE() AND expense_date < CURDATE() + INTERVAL 1 DAY THEN amount ELSE 0 END
                - CASE WHEN status = 'VOID' AND voided_at >= CURDATE() AND voided_at < CURDATE() + INTERVAL 1 DAY THEN amount ELSE 0 END
            ), 0) as todayExpenses
            FROM expenses
            WHERE (expense_date >= CURDATE() AND expense_date < CURDATE() + INTERVAL 1 DAY)
               OR (status = 'VOID' AND voided_at >= CURDATE() AND voided_at < CURDATE() + INTERVAL 1 DAY)
        " : "
            SELECT COALESCE(SUM(amount), 0) as todayExpenses
            FROM expenses
            WHERE expense_date >= CURDATE() AND expense_date < CURDATE() + INTERVAL 1 DAY
        ";
        $expBindings = [];
        if ($scopeBranchId !== null) {
            $todayExpQuery .= " AND branch_id = :branch_id";
            $expBindings[':branch_id'] = $scopeBranchId;
        }
        $todayExpStmt = $pdo->prepare($todayExpQuery);
        $todayExpStmt->execute($expBindings);
        $todayExpenseRow = $todayExpStmt->fetch(PDO::FETCH_ASSOC);

        // 2. Inventory Metrics. Stage G: cost/retail value is batch
        // based — SUM(remaining_quantity x batch unit_cost / batch
        // retail price), scoped to the branch when one is selected.
        // Stock beyond batch cover (legacy) falls back to product
        // purchase/selling price. Product counts stay catalog-wide.
        if ($scopeBranchId !== null) {
            $invStmt = $pdo->prepare("
                SELECT
                    COUNT(*) as totalProducts,
                    SUM(CASE WHEN COALESCE(bs.current_stock,0) <= COALESCE(bs.minimum_stock,p.minimum_stock) AND COALESCE(bs.current_stock,0) > 0 THEN 1 ELSE 0 END) as lowStockCount,
                    SUM(CASE WHEN COALESCE(bs.current_stock,0) <= 0 THEN 1 ELSE 0 END) as outOfStockCount
                FROM products p
                LEFT JOIN branch_stocks bs ON bs.product_id = p.id AND bs.branch_id = ?
                WHERE p.status = 'active'
            ");
            $invStmt->execute([$scopeBranchId]);
        } else {
            $invStmt = $pdo->query("
                SELECT
                    COUNT(*) as totalProducts,
                    SUM(CASE WHEN current_stock <= minimum_stock AND current_stock > 0 THEN 1 ELSE 0 END) as lowStockCount,
                    SUM(CASE WHEN current_stock <= 0 THEN 1 ELSE 0 END) as outOfStockCount
                FROM products
                WHERE status = 'active'
            ");
        }
        $inventoryRow = $invStmt->fetch(PDO::FETCH_ASSOC);

        $batchWhere = $scopeBranchId !== null ? 'AND ib.branch_id = :branch_id' : '';
        $batchValStmt = $pdo->prepare("
            SELECT
              COALESCE(SUM(ib.remaining_quantity * ib.unit_cost), 0) AS batch_cost,
              COALESCE(SUM(ib.remaining_quantity *
                CASE WHEN ib.retail_selling_price > 0 THEN ib.retail_selling_price
                     ELSE p.selling_price END), 0) AS batch_retail
            FROM inventory_batches ib
            JOIN products p ON p.id = ib.product_id
            WHERE ib.remaining_quantity > 0 AND p.status = 'active' {$batchWhere}
        ");
        $batchValStmt->execute($scopeBranchId !== null ? [':branch_id' => $scopeBranchId] : []);
        $batchValRow = $batchValStmt->fetch(PDO::FETCH_ASSOC);

        if ($scopeBranchId !== null) {
            $fallbackStmt = $pdo->prepare("
                SELECT
                  COALESCE(SUM(GREATEST(COALESCE(bs.current_stock, 0) - COALESCE(b.batch_qty, 0), 0)
                    * p.purchase_price), 0) AS fallback_cost,
                  COALESCE(SUM(GREATEST(COALESCE(bs.current_stock, 0) - COALESCE(b.batch_qty, 0), 0)
                    * p.selling_price), 0) AS fallback_retail
                FROM products p
                LEFT JOIN branch_stocks bs ON bs.product_id = p.id AND bs.branch_id = :branch_id
                LEFT JOIN (
                  SELECT product_id, SUM(remaining_quantity) AS batch_qty
                  FROM inventory_batches
                  WHERE branch_id = :branch_id2 AND remaining_quantity > 0
                  GROUP BY product_id
                ) b ON b.product_id = p.id
                WHERE p.status = 'active'
            ");
            $fallbackStmt->execute([
                ':branch_id' => $scopeBranchId, ':branch_id2' => $scopeBranchId,
            ]);
        } else {
            $fallbackStmt = $pdo->prepare("
                SELECT
                  COALESCE(SUM(GREATEST(p.current_stock - COALESCE(b.batch_qty, 0), 0)
                    * p.purchase_price), 0) AS fallback_cost,
                  COALESCE(SUM(GREATEST(p.current_stock - COALESCE(b.batch_qty, 0), 0)
                    * p.selling_price), 0) AS fallback_retail
                FROM products p
                LEFT JOIN (
                  SELECT product_id, SUM(remaining_quantity) AS batch_qty
                  FROM inventory_batches WHERE remaining_quantity > 0
                  GROUP BY product_id
                ) b ON b.product_id = p.id
                WHERE p.status = 'active'
            ");
            $fallbackStmt->execute([]);
        }
        $fallbackRow = $fallbackStmt->fetch(PDO::FETCH_ASSOC);
        $inventoryRow['totalInventoryCostValue'] = round(
            (float)$batchValRow['batch_cost'] + (float)$fallbackRow['fallback_cost'], 2);
        $inventoryRow['totalInventoryRetailValue'] = round(
            (float)$batchValRow['batch_retail'] + (float)$fallbackRow['fallback_retail'], 2);

        // 3. Customers & Suppliers Ledgers
        if ($scopeBranchId !== null) {
            $custStmt = $pdo->prepare("
                SELECT
                    (SELECT COUNT(DISTINCT customer_id) FROM (
                        SELECT customer_id FROM sales WHERE branch_id = ?
                        UNION
                        SELECT customer_id FROM customer_opening_receivables WHERE branch_id = ?
                     ) branch_customers) as totalCustomers,
                    COALESCE((SELECT SUM(due_amount) FROM sales WHERE branch_id = ? AND status = 'COMPLETED'), 0)
                    + COALESCE((SELECT SUM(remaining_amount) FROM customer_opening_receivables WHERE branch_id = ?), 0)
                    as customerOutstandingBalance
            ");
            $custStmt->execute([$scopeBranchId, $scopeBranchId, $scopeBranchId, $scopeBranchId]);
            $supStmt = $pdo->prepare("
                SELECT
                    (SELECT COUNT(DISTINCT supplier_id) FROM (
                        SELECT supplier_id FROM purchases WHERE branch_id = ?
                        UNION
                        SELECT supplier_id FROM supplier_opening_payables WHERE branch_id = ?
                     ) branch_suppliers) as totalSuppliers,
                    COALESCE((SELECT SUM(due_amount) FROM purchases WHERE branch_id = ?), 0)
                    + COALESCE((SELECT SUM(remaining_amount) FROM supplier_opening_payables WHERE branch_id = ?), 0)
                    as supplierPayableBalance
            ");
            $supStmt->execute([$scopeBranchId, $scopeBranchId, $scopeBranchId, $scopeBranchId]);
        } else {
            $custStmt = $pdo->query("
                SELECT COUNT(*) as totalCustomers,
                    COALESCE(SUM(outstanding_balance), 0) as customerOutstandingBalance
                FROM customers
            ");
            $supStmt = $pdo->query("
                SELECT COUNT(*) as totalSuppliers,
                    COALESCE(SUM(payable_balance), 0) as supplierPayableBalance
                FROM suppliers
            ");
        }
        $customerRow = $custStmt->fetch(PDO::FETCH_ASSOC);
        $supplierRow = $supStmt->fetch(PDO::FETCH_ASSOC);

        // 4. Sales Trends (Daily / Weekly / Monthly)
        $daysCount = 7;
        if ($range === '30days') $daysCount = 30;
        elseif ($range === 'year') $daysCount = 365;
        elseif ($range === 'today') $daysCount = 1;

        $rawSalesQuery = "
            SELECT 
                DATE(sale_date) as day,
                COALESCE(SUM(COALESCE(net_total, grand_total) - COALESCE(loading_fee, 0)), 0) as sales,
                COALESCE(SUM(gross_profit - COALESCE(loading_fee, 0)), 0) as profit
            FROM sales
            WHERE sale_date >= DATE_SUB(NOW(), INTERVAL :days DAY) AND status = 'COMPLETED'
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

        // M-17 signed trend: original leg on expense_date, VOID
        // reversal leg negative on voided_at.
        $expBranchSql = $scopeBranchId !== null ? ' AND branch_id = :branch_id' : '';
        $expBranchSql2 = $scopeBranchId !== null ? ' AND branch_id = :branch_id2' : '';
        if (Policy::expensesHaveStatus($pdo)) {
            $rawExpQuery = "
                SELECT day, COALESCE(SUM(expenses), 0) as expenses FROM (
                    SELECT DATE(expense_date) as day, amount as expenses
                    FROM expenses
                    WHERE expense_date >= DATE_SUB(NOW(), INTERVAL :days DAY){$expBranchSql}
                    UNION ALL
                    SELECT DATE(voided_at) as day, -amount as expenses
                    FROM expenses
                    WHERE status = 'VOID' AND voided_at >= DATE_SUB(NOW(), INTERVAL :days2 DAY){$expBranchSql2}
                ) signed_expenses GROUP BY day";
            $rawExpBindings = [':days' => $daysCount, ':days2' => $daysCount];
            if ($scopeBranchId !== null) {
                $rawExpBindings[':branch_id'] = $scopeBranchId;
                $rawExpBindings[':branch_id2'] = $scopeBranchId;
            }
        } else {
            $rawExpQuery = "
                SELECT DATE(expense_date) as day,
                       COALESCE(SUM(amount), 0) as expenses
                FROM expenses
                WHERE expense_date >= DATE_SUB(NOW(), INTERVAL :days DAY){$expBranchSql}
                GROUP BY DATE(expense_date)";
            $rawExpBindings = [':days' => $daysCount];
            if ($scopeBranchId !== null) {
                $rawExpBindings[':branch_id'] = $scopeBranchId;
            }
        }
        $rawExpensesStmt = $pdo->prepare($rawExpQuery);
        $rawExpensesStmt->execute($rawExpBindings);
        $rawExpenses = $rawExpensesStmt->fetchAll(PDO::FETCH_ASSOC);

        $expenseMap = [];
        foreach ($rawExpenses as $exp) {
            $expenseMap[$exp['day']] = (float)$exp['expenses'];
        }

        $salesMap = [];
        foreach ($rawSales as $s) { $salesMap[(string)$s['day']] = $s; }
        $chartData = [];
        // Full date range: zero-sale and expense-only days stay visible.
        for ($i = $daysCount - 1; $i >= 0; $i--) {
            $day = date('Y-m-d', strtotime("-{$i} days"));
            $s = $salesMap[$day] ?? null;
            $chartData[] = [
                'label'    => $day,
                'sales'    => round((float)($s['sales'] ?? 0)),
                'profit'   => $isCashier ? 0 : round((float)($s['profit'] ?? 0)),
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
                s.status,
                s.sale_date as created_at,
                u.name as cashier_name
            FROM sales s
            JOIN customers c ON s.customer_id = c.id
            JOIN users u ON s.cashier_id = u.id
        ";
        $recBindings = [];
        $recentSalesQuery .= " WHERE s.status = 'COMPLETED'";
        if ($scopeBranchId !== null) {
            $recentSalesQuery .= " AND s.branch_id = :branch_id";
            $recBindings[':branch_id'] = $scopeBranchId;
        }
        $recentSalesQuery .= " ORDER BY s.sale_date DESC LIMIT 6";
        $recentStmt = $pdo->prepare($recentSalesQuery);
        $recentStmt->execute($recBindings);
        $recentSales = $recentStmt->fetchAll(PDO::FETCH_ASSOC);

        // 6. Low Stock Products
        if ($scopeBranchId !== null) {
            $lowStockStmt = $pdo->prepare("
                SELECT p.id, p.sku, p.name, c.name as category_name, p.unit,
                    COALESCE(bs.current_stock,0) as current_stock,
                    COALESCE(bs.minimum_stock,p.minimum_stock) as minimum_stock,
                    " . ($isCashier ? "0 as purchase_price," : "p.purchase_price,") . "
                    p.selling_price
                FROM products p
                JOIN categories c ON p.category_id = c.id
                LEFT JOIN branch_stocks bs ON bs.product_id = p.id AND bs.branch_id = ?
                WHERE p.status = 'active'
                  AND COALESCE(bs.current_stock,0) <= COALESCE(bs.minimum_stock,p.minimum_stock)
                ORDER BY COALESCE(bs.current_stock,0) ASC
                LIMIT 10
            ");
            $lowStockStmt->execute([$scopeBranchId]);
        } else {
            $lowStockStmt = $pdo->query("
                SELECT p.id, p.sku, p.name, c.name as category_name, p.unit,
                    p.current_stock, p.minimum_stock,
                    p.purchase_price, p.selling_price
                FROM products p
                JOIN categories c ON p.category_id = c.id
                WHERE p.status = 'active' AND p.current_stock <= p.minimum_stock
                ORDER BY p.current_stock ASC
                LIMIT 10
            ");
        }
        $lowStockProducts = $lowStockStmt->fetchAll(PDO::FETCH_ASSOC);

        // 7. Per-branch today/month sale + expense (Stage E). ADMIN sees
        // every branch (plus unknown-expense row when present in totals
        // via daily report); cashier only own branch.
        $breakdownStmt = $pdo->prepare("
            SELECT b.id AS branch_id, b.name AS branch_name, b.code AS branch_code,
                COALESCE((SELECT SUM(COALESCE(net_total, grand_total) - COALESCE(loading_fee, 0)) FROM sales
                          WHERE branch_id = b.id AND sale_date >= CURDATE() AND sale_date < CURDATE() + INTERVAL 1 DAY AND status = 'COMPLETED'), 0) AS today_sales,
                COALESCE((SELECT SUM(CASE WHEN expense_date >= CURDATE() AND expense_date < CURDATE() + INTERVAL 1 DAY THEN amount ELSE 0 END
                                     - CASE WHEN status = 'VOID' AND voided_at >= CURDATE() AND voided_at < CURDATE() + INTERVAL 1 DAY THEN amount ELSE 0 END)
                          FROM expenses WHERE branch_id = b.id
                            AND ((expense_date >= CURDATE() AND expense_date < CURDATE() + INTERVAL 1 DAY)
                              OR (status = 'VOID' AND voided_at >= CURDATE() AND voided_at < CURDATE() + INTERVAL 1 DAY))), 0) AS today_expenses,
                COALESCE((SELECT SUM(COALESCE(net_total, grand_total) - COALESCE(loading_fee, 0)) FROM sales
                          WHERE branch_id = b.id AND sale_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01') AND status = 'COMPLETED'), 0) AS month_sales,
                COALESCE((SELECT SUM(CASE WHEN expense_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01') THEN amount ELSE 0 END
                                     - CASE WHEN status = 'VOID' AND voided_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01') THEN amount ELSE 0 END)
                          FROM expenses WHERE branch_id = b.id
                            AND (expense_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
                              OR (status = 'VOID' AND voided_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')))), 0) AS month_expenses
            FROM branches b
            " . ($scopeBranchId !== null ? "WHERE b.id = :scope_branch" : "") . "
            ORDER BY b.id ASC
        ");
        // M-14: a selected branch scopes the breakdown to that
        // branch so its rows sum to the cards above; all-branches
        // keeps every row. (Cashier scope is always own branch.)
        $breakdownStmt->execute($scopeBranchId !== null ? [':scope_branch' => $scopeBranchId] : []);
        $branchBreakdown = [];
        foreach ($breakdownStmt->fetchAll(PDO::FETCH_ASSOC) as $b) {
            // Same General Udhaar cut per branch (ADMIN only) so
            // the branch table agrees with the Today's Sales card
            // on the same page. Month sales stay actual.
            $branchTodaySales = (float)$b['today_sales'];
            if (!$isCashier) {
                $branchTodaySales = round(
                    $branchTodaySales
                    - ($udhaarGivenByBranch[(int)$b['branch_id']] ?? 0.0)
                    + ($udhaarRepaidByBranch[(int)$b['branch_id']] ?? 0.0), 2);
            }
            $branchBreakdown[] = [
                'branch_id' => (int)$b['branch_id'],
                'branch_name' => $b['branch_name'],
                'branch_code' => $b['branch_code'],
                'today_sales' => $branchTodaySales,
                'today_expenses' => (float)$b['today_expenses'],
                'month_sales' => (float)$b['month_sales'],
                'month_expenses' => (float)$b['month_expenses'],
            ];
        }

        $metrics = [
            'todaySales'                 => $todaySalesDisplayed,
            'todaySalesActual'           => $todaySalesActual,
            'generalUdhaarGivenToday'    => $isCashier ? 0 : round($generalUdhaarGivenToday, 2),
            'generalUdhaarRepaidToday'   => $isCashier ? 0 : round($generalUdhaarRepaidToday, 2),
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
            // BIZ-14: dashboard sales/profit are SALE-DATE basis at
            // current net values (later returns/voids restate the
            // sale day). Profit & Loss is EVENT-PERIOD basis, so
            // the same dates can legitimately differ. Labelled,
            // not silently changed — aligning is an owner decision.
            'basis'                      => 'SALE_DATE_CURRENT_NET',
            'basis_note'                 => 'Dashboard uses sale-date basis at current net values: a later return or void restates the original sale day. Profit & Loss uses event-period basis (returns/voids in the period recorded), so totals can differ for the same dates.',
        ];

        Response::success($metrics);
    }
}
