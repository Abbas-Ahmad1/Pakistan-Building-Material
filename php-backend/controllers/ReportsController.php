<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use PDO;

class ReportsController
{
    /**
     * GET /api/reports/profit-loss (P&L Financial Analysis)
     */
    public function profitLoss(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        $dateFrom = $request->query('date_from', date('Y-m-01'));
        $dateTo = $request->query('date_to', date('Y-m-d'));
        $branchId = $request->query('branch_id');

        $pdo = Database::getConnection();

        // 1. Sales & Gross Profit. Period attribution (Claude report
        // minor, 2026-12-25): a sale counts in its sale period at its
        // ORIGINAL values, and a sales return counts in the period it
        // was recorded in — a January return no longer restates
        // December. The sale row's net_total/cogs_total/gross_profit
        // are reduced by every return whenever it happens, so the
        // original COGS/profit are reconstructed by adding back all
        // returns against the sale (migration 021 stores each
        // return's reversed COGS/profit), then returns recorded in
        // THIS period are subtracted below. All-time totals reconcile
        // exactly with the old sale-date view.
        $salesQuery = "
            SELECT
                COUNT(*) as total_sales_count,
                COALESCE(SUM(COALESCE(original_grand_total, grand_total)), 0) as total_revenue,
                COALESCE(SUM(subtotal), 0) as gross_sales,
                COALESCE(SUM(discount_amount), 0) as total_discounts,
                COALESCE(SUM(cogs_total + COALESCE(ret.cogs_reversed, 0)), 0) as total_cogs,
                COALESCE(SUM(gross_profit + COALESCE(ret.profit_reversed, 0)), 0) as gross_profit
            FROM sales s
            LEFT JOIN (
                SELECT sale_id,
                       SUM(cogs_reversed_amount) AS cogs_reversed,
                       SUM(profit_reversed_amount) AS profit_reversed
                FROM sales_returns
                GROUP BY sale_id
            ) ret ON ret.sale_id = s.id
            WHERE DATE(s.sale_date) >= :d_from AND DATE(s.sale_date) <= :d_to AND s.status = 'COMPLETED'
        ";

        $bindings = [':d_from' => $dateFrom, ':d_to' => $dateTo];
        if ($branchId && $branchId !== 'all') {
            $salesQuery .= " AND s.branch_id = :b_id";
            $bindings[':b_id'] = (int)$branchId;
        }

        $sStmt = $pdo->prepare($salesQuery);
        $sStmt->execute($bindings);
        $salesData = $sStmt->fetch(PDO::FETCH_ASSOC);

        // Returns recorded in this period (whatever month the sale
        // was in): revenue, COGS and profit all reverse here.
        $returnsQuery = "
            SELECT
                COALESCE(SUM(sr.total_refund_amount), 0) as total_sales_returns,
                COALESCE(SUM(sr.cogs_reversed_amount), 0) as cogs_reversed,
                COALESCE(SUM(sr.profit_reversed_amount), 0) as profit_reversed
            FROM sales_returns sr
            INNER JOIN sales s ON s.id = sr.sale_id AND s.status = 'COMPLETED'
            WHERE DATE(sr.created_at) >= :d_from AND DATE(sr.created_at) <= :d_to
        ";
        $returnsBindings = [':d_from' => $dateFrom, ':d_to' => $dateTo];
        if ($branchId && $branchId !== 'all') {
            $returnsQuery .= " AND COALESCE(sr.branch_id, s.branch_id) = :b_id";
            $returnsBindings[':b_id'] = (int)$branchId;
        }
        $rStmt = $pdo->prepare($returnsQuery);
        $rStmt->execute($returnsBindings);
        $returnsData = $rStmt->fetch(PDO::FETCH_ASSOC);

        $salesData['total_revenue'] = round(
            (float)$salesData['total_revenue'] - (float)$returnsData['total_sales_returns'], 2);
        $salesData['total_cogs'] = round(
            (float)$salesData['total_cogs'] - (float)$returnsData['cogs_reversed'], 2);
        $salesData['gross_profit'] = round(
            (float)$salesData['gross_profit'] - (float)$returnsData['profit_reversed'], 2);
        $salesData['total_sales_returns'] = (float)$returnsData['total_sales_returns'];

        // 2. Expenses (same branch filter as sales; legacy NULL-branch
        // expenses count only in the all-branches view)
        $expQuery = "
            SELECT 
                category,
                COALESCE(SUM(amount), 0) as category_total
            FROM expenses
            WHERE DATE(expense_date) >= :d_from AND DATE(expense_date) <= :d_to
        ";
        $expBindings = [':d_from' => $dateFrom, ':d_to' => $dateTo];
        if ($branchId && $branchId !== 'all') {
            $expQuery .= " AND branch_id = :b_id";
            $expBindings[':b_id'] = (int)$branchId;
        }
        $expQuery .= " GROUP BY category ORDER BY category_total DESC";
        $expStmt = $pdo->prepare($expQuery);
        $expStmt->execute($expBindings);
        $expenseCategories = $expStmt->fetchAll(PDO::FETCH_ASSOC);

        $totalExpenses = 0.00;
        foreach ($expenseCategories as $ec) {
            $totalExpenses += (float)$ec['category_total'];
        }

        $grossProfit = (float)$salesData['gross_profit'];
        $netProfit = round($grossProfit - $totalExpenses, 2);
        $netMargin = ((float)$salesData['total_revenue'] > 0)
            ? round(($netProfit / (float)$salesData['total_revenue']) * 100, 2)
            : 0.00;

        Response::success([
            'date_from'           => $dateFrom,
            'date_to'             => $dateTo,
            'total_sales_count'   => (int)$salesData['total_sales_count'],
            'total_revenue'       => (float)$salesData['total_revenue'],
            'gross_sales'         => (float)$salesData['gross_sales'],
            'total_discounts'     => (float)$salesData['total_discounts'],
            'total_sales_returns' => (float)$salesData['total_sales_returns'],
            'total_cogs'          => (float)$salesData['total_cogs'],
            'gross_profit'        => $grossProfit,
            'total_expenses'      => $totalExpenses,
            'net_profit'          => $netProfit,
            'net_profit_margin'   => $netMargin,
            'expenses_breakdown'  => $expenseCategories,
        ]);
    }

    /**
     * GET /api/reports/bestsellers (Top Moving Fast Products)
     */
    public function bestsellers(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        $limit = (int)($request->query('limit', 10));
        $dateFrom = $request->query('date_from', date('Y-m-01'));
        $dateTo = $request->query('date_to', date('Y-m-d'));

        $pdo = Database::getConnection();

        // Batch 2 (audit item 31): bestsellers are net of returns —
        // units subtract sale_items.returned_quantity, revenue
        // subtracts the actual refunded line value, and line_profit
        // is already reduced by the return transaction. A product
        // sold and fully returned no longer tops the list.
        // Whole-bill discount (Claude report minor, 2026-12-25):
        // line_total/line_profit only carry the LINE discount, so
        // the bill-level discount_amount is allocated to lines in
        // proportion to line_total (the same factor the return
        // refund uses) and subtracted from both revenue and profit.
        // Refunds already reflect that factor, so the full allocated
        // share comes off even after a partial return.
        $stmt = $pdo->prepare("
            SELECT
                p.id,
                p.name,
                p.sku,
                p.unit,
                c.name as category_name,
                COALESCE(SUM(si.quantity - si.returned_quantity), 0) as units_sold,
                COALESCE(SUM(si.returned_quantity), 0) as units_returned,
                COALESCE(SUM(
                    si.line_total
                    - CASE WHEN bill.line_total_sum > 0.005
                           THEN LEAST(s.discount_amount, bill.line_total_sum)
                                * si.line_total / bill.line_total_sum
                           ELSE 0 END
                    - COALESCE(ret.refunded, 0)
                ), 0) as total_revenue,
                COALESCE(SUM(
                    si.line_profit
                    - CASE WHEN bill.line_total_sum > 0.005
                           THEN LEAST(s.discount_amount, bill.line_total_sum)
                                * si.line_total / bill.line_total_sum
                           ELSE 0 END
                ), 0) as total_profit
            FROM sale_items si
            INNER JOIN sales s ON si.sale_id = s.id
            INNER JOIN products p ON si.product_id = p.id
            LEFT JOIN categories c ON p.category_id = c.id
            LEFT JOIN (
                SELECT sale_id, SUM(line_total) AS line_total_sum
                FROM sale_items
                GROUP BY sale_id
            ) bill ON bill.sale_id = si.sale_id
            LEFT JOIN (
                SELECT sale_item_id, SUM(refund_line_total) AS refunded
                FROM sales_return_items
                GROUP BY sale_item_id
            ) ret ON ret.sale_item_id = si.id
            WHERE DATE(s.sale_date) >= :d_from AND DATE(s.sale_date) <= :d_to AND s.status = 'COMPLETED'
            GROUP BY p.id, p.name, p.sku, p.unit, c.name
            HAVING units_sold > 0
            ORDER BY units_sold DESC
            LIMIT :limit
        ");

        $stmt->bindValue(':d_from', $dateFrom);
        $stmt->bindValue(':d_to', $dateTo);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $bestsellers = $stmt->fetchAll(PDO::FETCH_ASSOC);

        Response::success($bestsellers);
    }

    /**
     * GET /api/reports/summary (Store Real-Time KPI Dashboard Overview)
     */
    public function summary(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';

        $pdo = Database::getConnection();

        $today = date('Y-m-d');
        $thisMonth = date('Y-m-01');
        // Branch scope: cashier own branch only; ADMIN all or ?branch_id=
        $summaryBranchId = null;
        if (!$isAdmin) {
            $requestedBranch = $request->query('branch_id');
            if ($requestedBranch !== null && $requestedBranch !== ''
                && ($requestedBranch === 'all' || (int)$requestedBranch !== (int)$session['branchId'])) {
                Response::error('Forbidden: cashiers can only view their own branch.', 403);
                return;
            }
            $summaryBranchId = (int)$session['branchId'];
        } elseif ($request->query('branch_id') && $request->query('branch_id') !== 'all') {
            $summaryBranchId = (int)$request->query('branch_id');
        }
        $branchClause = $summaryBranchId !== null ? " AND branch_id = ?" : "";
        $branchParams = $summaryBranchId !== null ? [$summaryBranchId] : [];

        // Today sales
        $todayStmt = $pdo->prepare("
            SELECT 
                COUNT(*) as count,
                COALESCE(SUM(COALESCE(net_total, grand_total)), 0) as revenue,
                COALESCE(SUM(paid_amount), 0) as paid,
                " . ($isAdmin ? "COALESCE(SUM(gross_profit), 0) as profit" : "0 as profit") . "
            FROM sales WHERE DATE(sale_date) = ? AND status = 'COMPLETED'{$branchClause}
        ");
        $todayStmt->execute(array_merge([$today], $branchParams));
        $todayData = $todayStmt->fetch(PDO::FETCH_ASSOC);

        // Monthly sales
        $monthStmt = $pdo->prepare("
            SELECT 
                COUNT(*) as count,
                COALESCE(SUM(COALESCE(net_total, grand_total)), 0) as revenue,
                COALESCE(SUM(paid_amount), 0) as paid,
                " . ($isAdmin ? "COALESCE(SUM(gross_profit), 0) as profit" : "0 as profit") . "
            FROM sales WHERE DATE(sale_date) >= ? AND status = 'COMPLETED'{$branchClause}
        ");
        $monthStmt->execute(array_merge([$thisMonth], $branchParams));
        $monthData = $monthStmt->fetch(PDO::FETCH_ASSOC);

        // Outstanding Receivables & Payables (branch-derived when scoped;
        // supplier payables are ADMIN-only information for cashiers)
        if ($summaryBranchId !== null) {
            $dueStmt = $pdo->prepare("
                SELECT COALESCE((SELECT SUM(due_amount) FROM sales WHERE branch_id = ? AND status = 'COMPLETED'),0)
                     + COALESCE((SELECT SUM(remaining_amount) FROM customer_opening_receivables WHERE branch_id = ?),0)
            ");
            $dueStmt->execute([$summaryBranchId, $summaryBranchId]);
            $custDue = (float)$dueStmt->fetchColumn();
            if ($isAdmin) {
                $supStmt = $pdo->prepare("
                    SELECT COALESCE((SELECT SUM(due_amount) FROM purchases WHERE branch_id = ?),0)
                         + COALESCE((SELECT SUM(remaining_amount) FROM supplier_opening_payables WHERE branch_id = ?),0)
                ");
                $supStmt->execute([$summaryBranchId, $summaryBranchId]);
                $supDue = (float)$supStmt->fetchColumn();
            } else {
                $supDue = 0.0;
            }
            $alertStmt = $pdo->prepare("
                SELECT
                    SUM(CASE WHEN COALESCE(bs.current_stock,0) <= 0 THEN 1 ELSE 0 END) as out_of_stock,
                    SUM(CASE WHEN COALESCE(bs.current_stock,0) > 0 AND COALESCE(bs.current_stock,0) <= COALESCE(bs.minimum_stock,p.minimum_stock) THEN 1 ELSE 0 END) as low_stock,
                    COUNT(*) as total_items
                FROM products p
                LEFT JOIN branch_stocks bs ON bs.product_id = p.id AND bs.branch_id = ?
                WHERE p.status = 'active'
            ");
            $alertStmt->execute([$summaryBranchId]);
            $alerts = $alertStmt->fetch(PDO::FETCH_ASSOC);
        } else {
            $custDue = (float)$pdo->query("SELECT COALESCE(SUM(outstanding_balance), 0) FROM customers")->fetchColumn();
            $supDue = (float)$pdo->query("SELECT COALESCE(SUM(payable_balance), 0) FROM suppliers")->fetchColumn();
            $alerts = $pdo->query("
                SELECT
                    SUM(CASE WHEN current_stock <= 0 THEN 1 ELSE 0 END) as out_of_stock,
                    SUM(CASE WHEN current_stock > 0 AND current_stock <= minimum_stock THEN 1 ELSE 0 END) as low_stock,
                    COUNT(*) as total_items
                FROM products WHERE status = 'active'
            ")->fetch(PDO::FETCH_ASSOC);
        }

        Response::success([
            'today' => [
                'invoices_count' => (int)$todayData['count'],
                'revenue'        => (float)$todayData['revenue'],
                'paid'           => (float)$todayData['paid'],
                'gross_profit'   => (float)$todayData['profit'],
            ],
            'this_month' => [
                'invoices_count' => (int)$monthData['count'],
                'revenue'        => (float)$monthData['revenue'],
                'paid'           => (float)$monthData['paid'],
                'gross_profit'   => (float)$monthData['profit'],
            ],
            'financials' => [
                'total_receivables' => $custDue,
                'total_payables'    => $supDue,
            ],
            'inventory' => [
                'out_of_stock' => (int)$alerts['out_of_stock'],
                'low_stock'    => (int)$alerts['low_stock'],
                'total_items'  => (int)$alerts['total_items'],
            ],
        ]);
    }

    /**
     * GET /api/reports/dead-stock (Slow/Non-Moving Stock)
     */
    public function deadStock(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        $days = (int)($request->query('days', 60));
        $cutoffDate = date('Y-m-d', strtotime("-{$days} days"));

        $pdo = Database::getConnection();

        $stmt = $pdo->prepare("
            SELECT 
                p.id,
                p.sku,
                p.name,
                p.unit,
                p.purchase_price,
                p.selling_price,
                p.current_stock,
                (p.current_stock * p.purchase_price) as tied_capital,
                c.name as category_name,
                MAX(s.sale_date) as last_sold_date
            FROM products p
            LEFT JOIN categories c ON p.category_id = c.id
            LEFT JOIN sale_items si ON p.id = si.product_id
            LEFT JOIN sales s ON si.sale_id = s.id AND s.status = 'COMPLETED'
            WHERE p.status = 'active' AND p.current_stock > 0
            GROUP BY p.id, p.sku, p.name, p.unit, p.purchase_price, p.selling_price, p.current_stock, c.name
            HAVING last_sold_date IS NULL OR DATE(last_sold_date) < :cutoff
            ORDER BY tied_capital DESC
            LIMIT 100
        ");

        $stmt->execute([':cutoff' => $cutoffDate]);
        $deadStock = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $totalTiedCapital = 0.00;
        foreach ($deadStock as &$ds) {
            $ds['tied_capital'] = (float)$ds['tied_capital'];
            $totalTiedCapital += $ds['tied_capital'];
        }

        Response::success([
            'days_threshold'     => $days,
            'total_items_count'  => count($deadStock),
            'total_tied_capital' => $totalTiedCapital,
            'items'              => $deadStock,
        ]);
    }

    /**
     * GET /api/reports/price-change-alerts
     * Highlights products with significant cost changes, margin compressions, or pending price reviews
     */
    public function priceChangeAlerts(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        $threshold = (float)($request->query('threshold', 5.0));
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare("
            SELECT 
                p.id,
                p.name,
                p.sku,
                p.unit,
                c.name as category_name,
                p.purchase_price as current_cost,
                p.previous_cost,
                p.cost_change_percent,
                p.selling_price,
                p.pricing_mode,
                p.markup_percentage,
                p.margin_percentage,
                p.auto_price_update,
                p.last_cost_update,
                CASE 
                    WHEN p.selling_price > 0 THEN ROUND(((p.selling_price - p.purchase_price) / p.selling_price) * 100, 2)
                    ELSE 0.00
                END as current_margin_percent,
                p.current_stock
            FROM products p
            LEFT JOIN categories c ON p.category_id = c.id
            WHERE p.status = 'active'
              AND (ABS(p.cost_change_percent) >= :threshold OR (p.previous_cost > 0 AND p.purchase_price != p.previous_cost))
            ORDER BY ABS(p.cost_change_percent) DESC, p.last_cost_update DESC
        ");
        $stmt->execute([':threshold' => $threshold]);
        $alerts = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($alerts as &$a) {
            $a['id'] = (int)$a['id'];
            $a['current_cost'] = (float)$a['current_cost'];
            $a['previous_cost'] = (float)$a['previous_cost'];
            $a['cost_change_percent'] = (float)$a['cost_change_percent'];
            $a['selling_price'] = (float)$a['selling_price'];
            $a['current_margin_percent'] = (float)$a['current_margin_percent'];
            $a['auto_price_update'] = (bool)$a['auto_price_update'];
            $a['current_stock'] = (float)$a['current_stock'];
        }

        Response::success($alerts);
    }

    /**
     * GET /api/reports/daily?date=YYYY-MM-DD (Stage E daily branch report)
     *
     * Figure definitions (all for the given Asia/Karachi calendar date;
     * stored timestamps are local time as everywhere else in the system):
     * - sales_total / sales_count: SUM(net_total) / COUNT of COMPLETED
     *   sales whose sale_date is that date, grouped by sales.branch_id
     *   (VOID sales excluded, migration 014). net_total is revenue
     *   after sales returns (Batch 2, audit item 31), so a return
     *   recorded later restates the sale day's revenue figure; the
     *   cash fields below are unaffected and stay on their own dates.
     * - checkout_cash_received: customer_payments rows created at checkout
     *   (branch_id NULL, linked sale, method Cash) that date, grouped by
     *   the sale's branch. Advance applied at checkout is NOT included
     *   (it was counted as khata cash on the day it was received), and
     *   tendered/change never counts, only the bill amount received.
     * - khata_received / khata_cash_received: branch-tracked customer
     *   payments (branch_id NOT NULL) received that date, minus payments
     *   REVERSED that date (cash handed back). Cash subset is method Cash.
     *   A payment received and reversed the same day nets to zero: the
     *   receipt counts on payment_date whatever its current status, the
     *   reversal counts on reversed_at.
     * - supplier_payments_paid / supplier_cash_paid: same receipt /
     *   reversal dating for supplier payments.
     * - sales_return_cash_refund: cash refunded that date for sales
     *   returns (sales_returns.cash_refund_amount by created_at, refund
     *   branch with sale-branch fallback); ledger credit is not cash.
     * - expenses_total / cash_expenses: expenses by expense_date and
     *   branch_id (drawer petty-cash mirrors into expenses, counted once).
     * - void_cash_refund: cash refunded that date voiding sales
     *   (sales.void_cash_refund by voided_at, sale branch).
     * - void_count / void_amount: sales voided that date (voided_at)
     *   and their original bill total, so the void column reconciles
     *   against sales_total; void_cash_refund is the cash subset.
     * - sales_return_count / sales_return_amount: returns created
     *   that date and their total refund value (cash + ledger +
     *   external); sales_return_cash_refund is the cash subset that
     *   enters net_cash_movement.
     * - net_cash_movement = checkout_cash_received - void_cash_refund
     *   - sales_return_cash_refund + khata_cash_received
     *   - supplier_cash_paid - cash_expenses.
     * - opening_cash / opening_bank: Stage F opening balances, shown only
     *   on their own balance_date as an informational opening figure;
     *   excluded from net movement.
     * Legacy NULL-branch activity appears as a separate "Branch unknown"
     * row (ADMIN only) and is included in the grand total; no branch is
     * ever fabricated. Cashier sees only their own branch row, total null.
     */
    public function daily(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';
        $ownBranchId = (int)$session['branchId'];

        $config = require __DIR__ . '/../config/config.php';
        $timezone = is_array($config) && !empty($config['timezone'])
            ? (string)$config['timezone'] : 'Asia/Karachi';
        try {
            $zone = new \DateTimeZone($timezone);
        } catch (\Throwable $e) {
            $zone = new \DateTimeZone('Asia/Karachi');
        }
        $date = trim((string)$request->query('date', ''));
        if ($date === '') {
            $date = (new \DateTimeImmutable('now', $zone))->format('Y-m-d');
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $zone);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            Response::error('date must be a valid YYYY-MM-DD date.', 422);
            return;
        }

        $pdo = Database::getConnection();
        $fields = ['sales_count', 'sales_total', 'checkout_cash_received',
            'void_count', 'void_amount', 'void_cash_refund',
            'sales_return_count', 'sales_return_amount',
            'sales_return_cash_refund',
            'khata_received', 'khata_cash_received', 'supplier_payments_paid',
            'supplier_cash_paid', 'expenses_total', 'cash_expenses',
            'opening_cash', 'opening_bank', 'net_cash_movement'];
        $rows = [];
        $ensure = function ($branchId) use (&$rows, $fields) {
            $key = $branchId === null ? 'unknown' : (string)(int)$branchId;
            if (!isset($rows[$key])) {
                $rows[$key] = ['branch_id' => $branchId === null ? null : (int)$branchId];
                foreach ($fields as $f) {
                    $rows[$key][$f] = 0;
                }
            }
            return $key;
        };
        $add = function ($branchId, string $field, $cents) use (&$rows, $ensure) {
            $key = $ensure($branchId);
            $rows[$key][$field] += (int)$cents;
        };
        $cents = fn($v) => (int)round((float)$v * 100);

        // Branch directory (all branches, so zero-activity branches show).
        $branches = $pdo->query("SELECT id, name, code FROM branches ORDER BY id ASC")
            ->fetchAll(PDO::FETCH_ASSOC);
        $branchMeta = [];
        foreach ($branches as $b) {
            if ($isAdmin || (int)$b['id'] === $ownBranchId) {
                $ensure((int)$b['id']);
                $branchMeta[(int)$b['id']] = $b;
            }
        }

        $run = function (string $sql) use ($pdo, $date) {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$date]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        };

        foreach ($run("SELECT branch_id, COUNT(*) AS c, COALESCE(SUM(COALESCE(net_total, grand_total)),0) AS t
                        FROM sales WHERE DATE(sale_date) = ? AND status = 'COMPLETED' GROUP BY branch_id") as $r) {
            $add($r['branch_id'], 'sales_count', (int)$r['c']);
            $add($r['branch_id'], 'sales_total', $cents($r['t']));
        }
        // checkout_cash_received intentionally includes checkout cash of
        // sales voided later: the cash entered the drawer that day. The
        // matching cash-out is void_cash_refund on the void date/branch
        // (below), subtracted in net_cash_movement. Do not "fix" this by
        // excluding VOID sales here, or the original day understates cash
        // received and the refund would be subtracted twice.
        // Receipts count on payment_date regardless of current status
        // and reversals subtract on reversed_at, so a same-day payment
        // + reversal nets to zero instead of going negative.
        foreach ($run("SELECT s.branch_id AS branch_id, COALESCE(SUM(cp.amount),0) AS t
                        FROM customer_payments cp JOIN sales s ON cp.sale_id = s.id
                        WHERE cp.branch_id IS NULL AND cp.payment_method = 'Cash'
                          AND DATE(cp.payment_date) = ?
                        GROUP BY s.branch_id") as $r) {
            $add($r['branch_id'], 'checkout_cash_received', $cents($r['t']));
        }
        foreach ($run("SELECT s.branch_id AS branch_id, COALESCE(SUM(cp.amount),0) AS t
                        FROM customer_payments cp JOIN sales s ON cp.sale_id = s.id
                        WHERE cp.branch_id IS NULL AND cp.payment_method = 'Cash'
                          AND cp.status = 'REVERSED' AND cp.reversed_at IS NOT NULL
                          AND DATE(cp.reversed_at) = ?
                        GROUP BY s.branch_id") as $r) {
            $add($r['branch_id'], 'checkout_cash_received', -$cents($r['t']));
        }
        // Sales-return cash refunds are cash out on the return date, in
        // the branch the refund left (sales_returns.branch_id, migration
        // 016), falling back to the original sale's branch for legacy
        // rows where it is NULL.
        foreach ($run("SELECT COALESCE(sr.branch_id, s.branch_id) AS branch_id,
                              COUNT(*) AS c,
                              COALESCE(SUM(sr.total_refund_amount),0) AS amt,
                              COALESCE(SUM(sr.cash_refund_amount),0) AS t
                        FROM sales_returns sr JOIN sales s ON sr.sale_id = s.id
                        WHERE DATE(sr.created_at) = ?
                        GROUP BY COALESCE(sr.branch_id, s.branch_id)") as $r) {
            $add($r['branch_id'], 'sales_return_count', (int)$r['c']);
            $add($r['branch_id'], 'sales_return_amount', $cents($r['amt']));
            $add($r['branch_id'], 'sales_return_cash_refund', $cents($r['t']));
        }
        foreach ($run("SELECT branch_id, COUNT(*) AS c,
                              COALESCE(SUM(COALESCE(original_grand_total, grand_total)),0) AS amt,
                              COALESCE(SUM(void_cash_refund),0) AS t
                        FROM sales
                        WHERE status = 'VOID' AND voided_at IS NOT NULL
                          AND DATE(voided_at) = ? GROUP BY branch_id") as $r) {
            $add($r['branch_id'], 'void_count', (int)$r['c']);
            $add($r['branch_id'], 'void_amount', $cents($r['amt']));
            $add($r['branch_id'], 'void_cash_refund', $cents($r['t']));
        }
        foreach ($run("SELECT branch_id, COALESCE(SUM(amount),0) AS t,
                              COALESCE(SUM(CASE WHEN payment_method = 'Cash' THEN amount ELSE 0 END),0) AS cash_t
                        FROM customer_payments
                        WHERE branch_id IS NOT NULL AND payment_method <> 'Store Credit'
                          AND DATE(payment_date) = ? GROUP BY branch_id") as $r) {
            $add($r['branch_id'], 'khata_received', $cents($r['t']));
            $add($r['branch_id'], 'khata_cash_received', $cents($r['cash_t']));
        }
        foreach ($run("SELECT branch_id, COALESCE(SUM(amount),0) AS t,
                              COALESCE(SUM(CASE WHEN payment_method = 'Cash' THEN amount ELSE 0 END),0) AS cash_t
                        FROM customer_payments
                        WHERE branch_id IS NOT NULL AND payment_method <> 'Store Credit' AND status = 'REVERSED'
                          AND reversed_at IS NOT NULL AND DATE(reversed_at) = ?
                        GROUP BY branch_id") as $r) {
            $add($r['branch_id'], 'khata_received', -$cents($r['t']));
            $add($r['branch_id'], 'khata_cash_received', -$cents($r['cash_t']));
        }
        foreach ($run("SELECT branch_id, COALESCE(SUM(amount),0) AS t,
                              COALESCE(SUM(CASE WHEN payment_method = 'Cash' THEN amount ELSE 0 END),0) AS cash_t
                        FROM supplier_payments
                        WHERE DATE(payment_date) = ?
                        GROUP BY branch_id") as $r) {
            $add($r['branch_id'], 'supplier_payments_paid', $cents($r['t']));
            $add($r['branch_id'], 'supplier_cash_paid', $cents($r['cash_t']));
        }
        foreach ($run("SELECT branch_id, COALESCE(SUM(amount),0) AS t,
                              COALESCE(SUM(CASE WHEN payment_method = 'Cash' THEN amount ELSE 0 END),0) AS cash_t
                        FROM supplier_payments
                        WHERE status = 'REVERSED' AND reversed_at IS NOT NULL
                          AND DATE(reversed_at) = ? GROUP BY branch_id") as $r) {
            $add($r['branch_id'], 'supplier_payments_paid', -$cents($r['t']));
            $add($r['branch_id'], 'supplier_cash_paid', -$cents($r['cash_t']));
        }
        foreach ($run("SELECT branch_id, COALESCE(SUM(amount),0) AS t,
                              COALESCE(SUM(CASE WHEN payment_method = 'Cash' THEN amount ELSE 0 END),0) AS cash_t
                        FROM expenses WHERE DATE(expense_date) = ? GROUP BY branch_id") as $r) {
            $add($r['branch_id'], 'expenses_total', $cents($r['t']));
            $add($r['branch_id'], 'cash_expenses', $cents($r['cash_t']));
        }

        // Opening cash/bank (Stage F): informational opening figure per
        // branch, shown only on its own balance_date; never part of net
        // movement and never repeated on later days.
        try {
            foreach ($run(
                "SELECT branch_id, account_type, amount FROM opening_balances
                 WHERE balance_date = ?"
            ) as $r) {
                $add($r['branch_id'],
                    $r['account_type'] === 'BANK' ? 'opening_bank' : 'opening_cash',
                    $cents($r['amount']));
            }
        } catch (\Throwable $e) {
            // Pre-011 database: opening figures simply absent.
        }

        $out = [];
        $total = array_fill_keys($fields, 0);
        foreach ($rows as $key => $row) {
            if (!$isAdmin && $row['branch_id'] !== $ownBranchId) {
                continue;
            }
            $row['net_cash_movement'] = $row['checkout_cash_received']
                - $row['void_cash_refund'] - $row['sales_return_cash_refund']
                + $row['khata_cash_received'] - $row['supplier_cash_paid']
                - $row['cash_expenses'];
            $isUnknown = $row['branch_id'] === null;
            $hasActivity = false;
            foreach ($fields as $f) {
                if ($row[$f] !== 0) {
                    $hasActivity = true;
                }
                $total[$f] += $row[$f];
            }
            if ($isUnknown && !$hasActivity) {
                continue;
            }
            $meta = $isUnknown ? null : ($branchMeta[$row['branch_id']] ?? null);
            $formatted = [
                'branch_id' => $row['branch_id'],
                'branch_name' => $isUnknown ? 'Branch unknown' : ($meta['name'] ?? ('Branch #' . $row['branch_id'])),
                'branch_code' => $isUnknown ? null : ($meta['code'] ?? null),
                'sales_count' => (int)$row['sales_count'],
                'void_count' => (int)$row['void_count'],
                'sales_return_count' => (int)$row['sales_return_count'],
            ];
            foreach ($fields as $f) {
                if (!in_array($f, ['sales_count', 'void_count', 'sales_return_count'], true)) {
                    $formatted[$f] = $row[$f] / 100;
                }
            }
            $out[] = $formatted;
        }
        // Unknown row last.
        usort($out, fn($a, $b) => ($a['branch_id'] === null) <=> ($b['branch_id'] === null)
            ?: (($a['branch_id'] ?? PHP_INT_MAX) <=> ($b['branch_id'] ?? PHP_INT_MAX)));

        $totalOut = null;
        if ($isAdmin) {
            $totalOut = [
                'sales_count' => (int)$total['sales_count'],
                'void_count' => (int)$total['void_count'],
                'sales_return_count' => (int)$total['sales_return_count'],
            ];
            foreach ($fields as $f) {
                if (!in_array($f, ['sales_count', 'void_count', 'sales_return_count'], true)) {
                    $totalOut[$f] = $total[$f] / 100;
                }
            }
        }

        Response::success([
            'date' => $date,
            'branches' => $out,
            'total' => $totalOut,
        ]);
    }
}
