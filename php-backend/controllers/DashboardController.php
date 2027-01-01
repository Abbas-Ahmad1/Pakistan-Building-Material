<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\InputValidation;
use App\Core\InventoryBatchHelper;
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
        // R-10: branch_id is validated, never cast ('2abc' used
        // to scope to branch 2, 'abc' to branch 0 / empty cards).
        $scopeBranchId = null;
        // B-07: shared strict parser (also rejects huge digit
        // strings that saturated the old (int) cast).
        [$branchOk, $requestedBranch] = InputValidation::branchId($request->query('branch_id'), true);
        if (!$branchOk) {
            Response::error('branch_id must be a valid branch id, or all.', 422);
            return;
        }
        if ($requestedBranch !== null) {
            if ($isCashier
                && $requestedBranch !== (int)$session['branchId']) {
                Response::error('Forbidden: cashiers can only view their own branch.', 403);
                return;
            }
            $scopeBranchId = $requestedBranch;
        } elseif ($isCashier) {
            if (is_string($request->query('branch_id'))
                && strtolower(trim($request->query('branch_id'))) === 'all') {
                Response::error('Forbidden: cashiers can only view their own branch.', 403);
                return;
            }
            $scopeBranchId = (int)$session['branchId'];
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
        // Hawala dashboard cut/add (owner-approved 2026-12-31,
        // mirrors General Udhaar Option 2): ADMIN displayed
        // Today's Sales also subtracts today's CASH Hawala payouts
        // (shop cash handed to receivers) and adds today's client
        // funds received from the Saudi client. Display-only.
        // R-01: BANK/JAZZCASH/EASYPAISA order payouts move no shop
        // cash, so they do NOT cut Today's Sales.
        $hawalaPaidToday = 0.0;
        $hawalaClientFundsToday = 0.0;
        $hawalaPaidByBranch = [];
        $hawalaFundsByBranch = [];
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
        if (!$isCashier) {
            $hawalaTableCount = (int)$pdo->query(
                "SELECT COUNT(*) FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME IN ('hawala_payments', 'hawala_client_funds',
                                      'hawala_orders', 'hawala_order_receivers')"
            )->fetchColumn();
            if ($hawalaTableCount === 4) {
                // R-01: order payment_method arrives with migration
                // 046; before it every order payout was cash.
                $orderMethodColumn = (int)$pdo->query(
                    "SELECT COUNT(*) FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME = 'hawala_orders'
                       AND COLUMN_NAME = 'payment_method'"
                )->fetchColumn() > 0;
                $orderCashOnly = $orderMethodColumn
                    ? "AND COALESCE(o.payment_method, 'CASH') = 'CASH'" : '';
                // R-05: untick legs (migration 052) keep the
                // original payout on its paid day and subtract on
                // the untick day, instead of erasing history.
                $unpayTable = (int)$pdo->query(
                    "SELECT COUNT(*) FROM information_schema.TABLES
                     WHERE TABLE_SCHEMA = DATABASE()
                       AND TABLE_NAME = 'hawala_receiver_unpay_events'"
                )->fetchColumn() > 0;
                $unpayCashOnly = $orderMethodColumn
                    ? "AND payment_method = 'CASH'" : '';
                $unpayLegs = $unpayTable ? "
                        UNION ALL
                        SELECT branch_id, amount AS net
                        FROM hawala_receiver_unpay_events
                        WHERE DATE(original_paid_at) = CURDATE()
                          {$unpayCashOnly}
                        UNION ALL
                        SELECT branch_id, -amount AS net
                        FROM hawala_receiver_unpay_events
                        WHERE DATE(unpaid_at) = CURDATE()
                          {$unpayCashOnly}" : '';
                // Payouts today = CASH order receivers PAID today
                // (paid_at; untick/unpay erases paid_at so a
                // same-day untick nets to zero) + direct payments
                // dated today (direct payments are always cash).
                // Direct-payment voids use M-04
                // reversal dating: voided later still counts on
                // payment_date, voided today for an earlier
                // payment is a reversal today (negative payout,
                // i.e. cash back), same-day pay+void nets zero.
                $paidStmt = $pdo->query(
                    "SELECT branch_id, COALESCE(SUM(net), 0) AS total FROM (
                        SELECT r.branch_id, r.amount AS net
                        FROM hawala_order_receivers r
                        JOIN hawala_orders o ON o.id = r.order_id
                        WHERE r.status = 'PAID' AND o.status = 'ACTIVE'
                          AND DATE(r.paid_at) = CURDATE()
                          {$orderCashOnly}
                        UNION ALL
                        SELECT branch_id, amount AS net FROM hawala_payments
                        WHERE payment_date = CURDATE()
                          AND (status <> 'VOID' OR voided_at IS NULL
                               OR DATE(voided_at) > CURDATE())
                        UNION ALL
                        SELECT branch_id, -amount AS net FROM hawala_payments
                        WHERE status = 'VOID' AND voided_at IS NOT NULL
                          AND DATE(voided_at) = CURDATE()
                          AND payment_date < CURDATE()
                        {$unpayLegs}
                     ) p GROUP BY branch_id"
                );
                foreach ($paidStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $hawalaPaidByBranch[(int)$row['branch_id']] = (float)$row['total'];
                }
                // Client funds received today = ADVANCE +
                // SETTLEMENT, Cash and Bank both (money confirmed
                // received from the Saudi client). Reversals use
                // the same M-04 dating as above.
                $fundsStmt = $pdo->query(
                    "SELECT branch_id, COALESCE(SUM(net), 0) AS total FROM (
                        SELECT branch_id, amount AS net FROM hawala_client_funds
                        WHERE fund_date = CURDATE()
                          AND (status <> 'REVERSED' OR reversed_at IS NULL
                               OR DATE(reversed_at) > CURDATE())
                        UNION ALL
                        SELECT branch_id, -amount AS net FROM hawala_client_funds
                        WHERE status = 'REVERSED' AND reversed_at IS NOT NULL
                          AND DATE(reversed_at) = CURDATE()
                          AND fund_date < CURDATE()
                     ) f GROUP BY branch_id"
                );
                foreach ($fundsStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $hawalaFundsByBranch[(int)$row['branch_id']] = (float)$row['total'];
                }
                if ($scopeBranchId !== null) {
                    $hawalaPaidToday = $hawalaPaidByBranch[$scopeBranchId] ?? 0.0;
                    $hawalaClientFundsToday = $hawalaFundsByBranch[$scopeBranchId] ?? 0.0;
                } else {
                    $hawalaPaidToday = array_sum($hawalaPaidByBranch);
                    $hawalaClientFundsToday = array_sum($hawalaFundsByBranch);
                }
            }
        }
        // True figure, never clamped: if udhaar given today exceeds
        // today's sales, this can go negative — that is the point
        // of the cut, and the card subtitle shows the breakdown.
        $todaySalesDisplayed = round(
            $todaySalesActual - $generalUdhaarGivenToday + $generalUdhaarRepaidToday
            - $hawalaPaidToday + $hawalaClientFundsToday, 2);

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

        // 2. Inventory Metrics. Product counts stay active-only;
        // cost/retail valuation is the shared M-24 batch valuation
        // below, scoped to the branch when one is selected.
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

        // M-24: shared batch valuation (same logic as the
        // inventory summary, so the totals agree; all-branches is
        // exactly the sum of the per-branch figures): batches
        // valued FIFO but capped at branch stock per
        // product/branch, legacy stock beyond batch cover at
        // product prices, non-active (inactive/discontinued)
        // stock included in the total as its own line, and batch
        // quantity beyond branch stock reported as desync instead
        // of being counted in the asset value.
        $valuation = InventoryBatchHelper::valuation($pdo, $scopeBranchId);
        $inventoryRow['totalInventoryCostValue'] = $valuation['total_cost_value'];
        $inventoryRow['totalInventoryRetailValue'] = $valuation['total_retail_value'];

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
            // R-25: all-branches balances use the same derived
            // formula as one branch (bill dues + opening
            // remainders incl. legacy NULL-branch rows), not the
            // stored balance columns, so all-branch equals the
            // sum of branches by construction.
            $custStmt = $pdo->query("
                SELECT (SELECT COUNT(*) FROM customers) as totalCustomers,
                    COALESCE((SELECT SUM(due_amount) FROM sales WHERE status = 'COMPLETED'), 0)
                    + COALESCE((SELECT SUM(remaining_amount) FROM customer_opening_receivables), 0)
                    as customerOutstandingBalance
            ");
            $supStmt = $pdo->query("
                SELECT (SELECT COUNT(*) FROM suppliers) as totalSuppliers,
                    COALESCE((SELECT SUM(due_amount) FROM purchases), 0)
                    + COALESCE((SELECT SUM(remaining_amount) FROM supplier_opening_payables), 0)
                    as supplierPayableBalance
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
            WHERE sale_date >= DATE_SUB(CURDATE(), INTERVAL :days DAY)
              AND sale_date < CURDATE() + INTERVAL 1 DAY
              AND status = 'COMPLETED'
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
                    WHERE expense_date >= DATE_SUB(CURDATE(), INTERVAL :days DAY) AND expense_date < CURDATE() + INTERVAL 1 DAY{$expBranchSql}
                    UNION ALL
                    SELECT DATE(voided_at) as day, -amount as expenses
                    FROM expenses
                    WHERE status = 'VOID' AND voided_at >= DATE_SUB(CURDATE(), INTERVAL :days2 DAY) AND voided_at < CURDATE() + INTERVAL 1 DAY{$expBranchSql2}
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
                WHERE expense_date >= DATE_SUB(CURDATE(), INTERVAL :days DAY) AND expense_date < CURDATE() + INTERVAL 1 DAY{$expBranchSql}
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
                          WHERE branch_id = b.id AND sale_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01') AND sale_date < CURDATE() + INTERVAL 1 DAY AND status = 'COMPLETED'), 0) AS month_sales,
                COALESCE((SELECT SUM(CASE WHEN expense_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01') AND expense_date < CURDATE() + INTERVAL 1 DAY THEN amount ELSE 0 END
                                     - CASE WHEN status = 'VOID' AND voided_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01') AND voided_at < CURDATE() + INTERVAL 1 DAY THEN amount ELSE 0 END)
                          FROM expenses WHERE branch_id = b.id
                            AND ((expense_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01') AND expense_date < CURDATE() + INTERVAL 1 DAY)
                              OR (status = 'VOID' AND voided_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01') AND voided_at < CURDATE() + INTERVAL 1 DAY))), 0) AS month_expenses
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
                    + ($udhaarRepaidByBranch[(int)$b['branch_id']] ?? 0.0)
                    - ($hawalaPaidByBranch[(int)$b['branch_id']] ?? 0.0)
                    + ($hawalaFundsByBranch[(int)$b['branch_id']] ?? 0.0), 2);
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

        // R-10: legacy NULL-branch sales/expenses count in the
        // all-branches cards but belonged to no breakdown row, so
        // rows never summed to the cards. Surface them as an
        // explicit Unassigned row (ADMIN all-branches only; a
        // scoped/cashier view excludes NULL-branch rows already).
        if ($scopeBranchId === null && !$isCashier) {
            $nullStmt = $pdo->query("
                SELECT
                    COALESCE((SELECT SUM(COALESCE(net_total, grand_total) - COALESCE(loading_fee, 0)) FROM sales
                              WHERE branch_id IS NULL AND sale_date >= CURDATE() AND sale_date < CURDATE() + INTERVAL 1 DAY AND status = 'COMPLETED'), 0) AS today_sales,
                    COALESCE((SELECT SUM(CASE WHEN expense_date >= CURDATE() AND expense_date < CURDATE() + INTERVAL 1 DAY THEN amount ELSE 0 END
                                         - CASE WHEN status = 'VOID' AND voided_at >= CURDATE() AND voided_at < CURDATE() + INTERVAL 1 DAY THEN amount ELSE 0 END)
                              FROM expenses WHERE branch_id IS NULL
                                AND ((expense_date >= CURDATE() AND expense_date < CURDATE() + INTERVAL 1 DAY)
                                  OR (status = 'VOID' AND voided_at >= CURDATE() AND voided_at < CURDATE() + INTERVAL 1 DAY))), 0) AS today_expenses,
                    COALESCE((SELECT SUM(COALESCE(net_total, grand_total) - COALESCE(loading_fee, 0)) FROM sales
                              WHERE branch_id IS NULL AND sale_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01') AND sale_date < CURDATE() + INTERVAL 1 DAY AND status = 'COMPLETED'), 0) AS month_sales,
                    COALESCE((SELECT SUM(CASE WHEN expense_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01') AND expense_date < CURDATE() + INTERVAL 1 DAY THEN amount ELSE 0 END
                                         - CASE WHEN status = 'VOID' AND voided_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01') AND voided_at < CURDATE() + INTERVAL 1 DAY THEN amount ELSE 0 END)
                              FROM expenses WHERE branch_id IS NULL
                                AND ((expense_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01') AND expense_date < CURDATE() + INTERVAL 1 DAY)
                                  OR (status = 'VOID' AND voided_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01') AND voided_at < CURDATE() + INTERVAL 1 DAY))), 0) AS month_expenses
            ");
            $nullRow = $nullStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $nullTodaySales = round(
                (float)($nullRow['today_sales'] ?? 0)
                - ($udhaarGivenByBranch[0] ?? 0.0)
                + ($udhaarRepaidByBranch[0] ?? 0.0)
                - ($hawalaPaidByBranch[0] ?? 0.0)
                + ($hawalaFundsByBranch[0] ?? 0.0), 2);
            if (abs($nullTodaySales) > 0.004
                || abs((float)($nullRow['today_expenses'] ?? 0)) > 0.004
                || abs((float)($nullRow['month_sales'] ?? 0)) > 0.004
                || abs((float)($nullRow['month_expenses'] ?? 0)) > 0.004) {
                $branchBreakdown[] = [
                    'branch_id' => null,
                    'branch_name' => 'Unassigned (no branch)',
                    'branch_code' => null,
                    'today_sales' => $nullTodaySales,
                    'today_expenses' => (float)($nullRow['today_expenses'] ?? 0),
                    'month_sales' => (float)($nullRow['month_sales'] ?? 0),
                    'month_expenses' => (float)($nullRow['month_expenses'] ?? 0),
                ];
            }
        }

        // R-04 memo (ADMIN only): Riyal profit sold today, from
        // the locked sale snapshots (migration 049), event-dated
        // with void reversal. Reporting only: Riyal sale cash is
        // NOT wired into Today's Sales or the drawer (owner
        // decision still open), so this never moves the cards.
        $riyalProfitToday = null;
        $riyalSoldRsToday = null;
        if (!$isCashier) {
            try {
                $riyalReady = (bool)$pdo->query(
                    "SHOW COLUMNS FROM riyal_transactions LIKE 'profit_rs_snapshot'"
                )->fetchColumn();
                if ($riyalReady) {
                    $riyalBranchSql = $scopeBranchId !== null
                        ? ' AND branch_id = :branch_id' : '';
                    $riyalBranchSql2 = $scopeBranchId !== null
                        ? ' AND branch_id = :branch_id2' : '';
                    $riyalStmt = $pdo->prepare(
                        "SELECT COALESCE(SUM(profit), 0) AS profit,
                                COALESCE(SUM(sold_rs), 0) AS sold_rs FROM (
                            SELECT profit_rs_snapshot AS profit, rs_amount AS sold_rs
                            FROM riyal_transactions
                            WHERE type = 'SOLD' AND txn_date = CURDATE()
                              AND (status = 'ACTIVE' OR voided_at IS NULL
                                   OR DATE(voided_at) > CURDATE()){$riyalBranchSql}
                            UNION ALL
                            SELECT -profit_rs_snapshot, -rs_amount
                            FROM riyal_transactions
                            WHERE type = 'SOLD' AND status = 'VOID'
                              AND voided_at IS NOT NULL
                              AND DATE(voided_at) = CURDATE()
                              AND txn_date < CURDATE(){$riyalBranchSql2}
                         ) r"
                    );
                    $riyalStmt->execute($scopeBranchId !== null
                        ? [':branch_id' => $scopeBranchId,
                           ':branch_id2' => $scopeBranchId] : []);
                    $riyalRow = $riyalStmt->fetch(PDO::FETCH_ASSOC) ?: [];
                    $riyalProfitToday = round((float)($riyalRow['profit'] ?? 0), 2);
                    $riyalSoldRsToday = round((float)($riyalRow['sold_rs'] ?? 0), 2);
                }
            } catch (\Throwable $e) {
                $riyalProfitToday = null;
                $riyalSoldRsToday = null;
            }
        }

        $metrics = [
            'todaySales'                 => $todaySalesDisplayed,
            'todaySalesActual'           => $todaySalesActual,
            'generalUdhaarGivenToday'    => $isCashier ? 0 : round($generalUdhaarGivenToday, 2),
            'generalUdhaarRepaidToday'   => $isCashier ? 0 : round($generalUdhaarRepaidToday, 2),
            'hawalaPaidToday'            => $isCashier ? 0 : round($hawalaPaidToday, 2),
            'hawalaClientFundsToday'     => $isCashier ? 0 : round($hawalaClientFundsToday, 2),
            'todayProfit'                => $isCashier ? 0 : (float)($todaySalesRow['todayProfit'] ?? 0),
            'todayExpenses'              => (float)($todayExpenseRow['todayExpenses'] ?? 0),
            'todayOrdersCount'           => (int)($todaySalesRow['todayOrdersCount'] ?? 0),
            'totalProducts'              => (int)($inventoryRow['totalProducts'] ?? 0),
            // Totals include non-active stock; split below.
            // Cost figures are ADMIN-only (0 for cashiers).
            'totalInventoryCostValue'    => $isCashier ? 0 : (float)($inventoryRow['totalInventoryCostValue'] ?? 0),
            'totalInventoryRetailValue'  => (float)($inventoryRow['totalInventoryRetailValue'] ?? 0),
            'activeInventoryCostValue'     => $isCashier ? 0 : $valuation['active_cost_value'],
            'activeInventoryRetailValue'   => $valuation['active_retail_value'],
            'nonActiveInventoryCostValue'  => $isCashier ? 0 : $valuation['non_active_cost_value'],
            'nonActiveInventoryRetailValue' => $valuation['non_active_retail_value'],
            'inventoryBatchDesyncQuantity'    => $valuation['desync_quantity'],
            'inventoryBatchDesyncCostValue'   => $isCashier ? 0 : $valuation['desync_cost_value'],
            'inventoryBatchDesyncRetailValue' => $valuation['desync_retail_value'],
            'hasInventoryBatchDesync'         => $valuation['has_desync'],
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
            'riyal_profit_today'         => $riyalProfitToday,
            'riyal_sold_rs_today'        => $riyalSoldRsToday,
            'riyal_basis_note'           => $isCashier ? null
                : 'Riyal profit is a memo only on the dashboard: it is included in Profit & Loss, but Riyal sale cash is not wired into Today\'s Sales or the drawer until the owner decides the cash path.',
        ];

        Response::success($metrics);
    }
}
