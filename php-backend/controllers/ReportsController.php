<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\InputValidation;
use App\Core\Policy;
use App\Core\Request;
use App\Core\Response;
use PDO;

class ReportsController
{
    /**
     * OPS-03: exclusive upper bound (date_to + 1 day) for half-open
     * ranges on raw datetime columns, replacing index-defeating
     * DATE(col) predicates with identical semantics. Callers validate
     * dates first (BIZ-24, 422); the raw fallback is only defensive.
     */
    private static function dayAfter(mixed $date): string
    {
        $raw = is_scalar($date) ? trim((string)$date) : '';
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
        if ($parsed === false || $parsed->format('Y-m-d') !== $raw) {
            return $raw;
        }
        return $parsed->modify('+1 day')->format('Y-m-d');
    }

    /**
     * BIZ-24: report parameters are validated, never silently cast.
     * Before, date_from=garbage / branch_id=abc / date_from>date_to
     * returned a misleading empty report (200) instead of a clear 422.
     */
    private static function dateParam(Request $request, string $name, string $default): string
    {
        $raw = $request->query($name);
        if ($raw === null || $raw === '') {
            return $default;
        }
        $raw = is_scalar($raw) ? trim((string)$raw) : '';
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
        if ($parsed === false || $parsed->format('Y-m-d') !== $raw) {
            Response::error("{$name} must be a valid date (YYYY-MM-DD).", 422);
        }
        return $raw;
    }

    /** @return array{0:string,1:string} validated [date_from, date_to] */
    private static function dateRange(Request $request): array
    {
        $from = self::dateParam($request, 'date_from', date('Y-m-01'));
        $to = self::dateParam($request, 'date_to', date('Y-m-d'));
        if ($from > $to) {
            Response::error('date_from must be on or before date_to.', 422);
        }
        return [$from, $to];
    }

    /**
     * Optional branch filter: absent/''/'all' = all branches (null).
     * Anything else must be a positive branch id that exists.
     */
    private static function branchParam(Request $request, PDO $pdo): ?int
    {
        // B-07: shared strict parser (huge digit strings used to
        // saturate the (int) cast before the existence check).
        [$branchOk, $branchId] = InputValidation::branchId($request->query('branch_id'), true);
        if (!$branchOk) {
            Response::error('branch_id must be a valid branch id, or all.', 422);
        }
        if ($branchId === null) {
            return null;
        }
        $stmt = $pdo->prepare('SELECT id FROM branches WHERE id = ? LIMIT 1');
        $stmt->execute([$branchId]);
        if (!$stmt->fetchColumn()) {
            Response::error('Selected branch does not exist.', 422);
        }
        return $branchId;
    }

    /**
     * L-18: no report endpoint consumes a `month` parameter (periods
     * are date_from/date_to, or today/this-month for summary), and
     * price-change-alerts / daily take no branch_id (dead-stock
     * accepts an optional branch_id, absent/all = all branches).
     * Silently ignoring such a parameter returned a misleading
     * all-branches / current-month report with 200; reject it with
     * a clear 422 instead (an invalid month value included).
     */
    private static function rejectUnsupportedParams(Request $request, array $names): void
    {
        foreach ($names as $name) {
            $raw = $request->query($name);
            if ($raw === null || $raw === '') {
                continue;
            }
            if ($name === 'month') {
                Response::error('month is not supported on this report; use date_from and date_to (YYYY-MM-DD) for the period.', 422);
            }
            Response::error("{$name} is not supported on this report.", 422);
        }
    }

    /**
     * GET /api/reports/profit-loss (P&L Financial Analysis)
     */
    public function profitLoss(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        self::rejectUnsupportedParams($request, ['month']);

        [$dateFrom, $dateTo] = self::dateRange($request);
        $pdo = Database::getConnection();
        $branchId = self::branchParam($request, $pdo);

        // 1. Sales & Gross Profit. One period policy (F-08): a sale
        // counts in its sale period at its ORIGINAL values; a return
        // counts in the period it was recorded in; a void counts as a
        // reversal in the void period (below), so neither a January
        // return nor a January void restates December. The sale row's
        // net_total/cogs_total/gross_profit are reduced by every
        // return whenever it happens, so original COGS/profit are
        // reconstructed by adding back all returns against the sale
        // (migration 021), then returns recorded in THIS period are
        // subtracted below. A VOID sale keeps grand_total/COGS/profit
        // as snapshot, so it is included here when voided_at is known
        // and reversed in its void period; legacy VOID rows without
        // voided_at stay excluded (their reversal period is unknown).
        // Bridge: gross_sales (gross lines) - total_discounts
        // (line discounts + order discount) = original goods revenue
        // before returns/voids. Loading fees are mazdoor amanat and
        // never enter revenue (memo below, H-03).
        $salesQuery = "
            SELECT
                COUNT(*) as total_sales_count,
                COALESCE(SUM(COALESCE(original_grand_total, grand_total) - COALESCE(loading_fee, 0)), 0) as total_revenue,
                COALESCE(SUM(subtotal), 0) as gross_sales,
                COALESCE(SUM(discount_amount), 0) as total_order_discounts,
                COALESCE(SUM(COALESCE(ld.line_discounts, 0)), 0) as total_line_discounts,
                COALESCE(SUM(COALESCE(loading_fee, 0)), 0) as total_loading_fees,
                COALESCE(SUM(cogs_total + COALESCE(ret.cogs_reversed, 0)), 0) as total_cogs,
                COALESCE(SUM(gross_profit - COALESCE(loading_fee, 0) + COALESCE(ret.profit_reversed, 0)), 0) as gross_profit
            FROM sales s
            LEFT JOIN (
                SELECT sale_id,
                       SUM(cogs_reversed_amount) AS cogs_reversed,
                       SUM(profit_reversed_amount) AS profit_reversed
                FROM sales_returns
                GROUP BY sale_id
            ) ret ON ret.sale_id = s.id
            LEFT JOIN (
                SELECT sale_id, SUM(discount) AS line_discounts
                FROM sale_items
                GROUP BY sale_id
            ) ld ON ld.sale_id = s.id
            WHERE s.sale_date >= :d_from AND s.sale_date < :d_to
              AND (s.status = 'COMPLETED'
                   OR (s.status = 'VOID' AND s.voided_at IS NOT NULL))
        ";

        $bindings = [':d_from' => $dateFrom, ':d_to' => self::dayAfter($dateTo)];
        if ($branchId !== null) {
            $salesQuery .= " AND s.branch_id = :b_id";
            $bindings[':b_id'] = $branchId;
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
            WHERE sr.created_at >= :d_from AND sr.created_at < :d_to
        ";
        $returnsBindings = [':d_from' => $dateFrom, ':d_to' => self::dayAfter($dateTo)];
        if ($branchId !== null) {
            $returnsQuery .= " AND COALESCE(sr.branch_id, s.branch_id) = :b_id";
            $returnsBindings[':b_id'] = $branchId;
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

        // Voids recorded in this period reverse the original sale
        // (whatever period it was in), mirroring returns above.
        $voidQuery = "
            SELECT
                COUNT(*) as void_count,
                COALESCE(SUM(COALESCE(original_grand_total, grand_total) - COALESCE(loading_fee, 0)), 0) as void_revenue,
                COALESCE(SUM(cogs_total), 0) as void_cogs,
                COALESCE(SUM(gross_profit - COALESCE(loading_fee, 0)), 0) as void_profit
            FROM sales s
            WHERE s.status = 'VOID' AND s.voided_at IS NOT NULL
              AND s.voided_at >= :d_from AND s.voided_at < :d_to
        ";
        $voidBindings = [':d_from' => $dateFrom, ':d_to' => self::dayAfter($dateTo)];
        if ($branchId !== null) {
            $voidQuery .= " AND s.branch_id = :b_id";
            $voidBindings[':b_id'] = $branchId;
        }
        $vStmt = $pdo->prepare($voidQuery);
        $vStmt->execute($voidBindings);
        $voidData = $vStmt->fetch(PDO::FETCH_ASSOC);
        $salesData['total_revenue'] = round(
            (float)$salesData['total_revenue'] - (float)$voidData['void_revenue'], 2);
        $salesData['total_cogs'] = round(
            (float)$salesData['total_cogs'] - (float)$voidData['void_cogs'], 2);
        $salesData['gross_profit'] = round(
            (float)$salesData['gross_profit'] - (float)$voidData['void_profit'], 2);

        // H-03: loading fees are mazdoor amanat, never revenue or
        // profit. They are reported as a memo OUTSIDE the revenue
        // waterfall (billed in period / paid to mazdoor in period /
        // current balance payable), so the waterfall foots exactly:
        // gross_sales - total_discounts - returns - voids
        // = total_revenue. Billed basis (owner decision 2026-12-31):
        // fees on non-void bills count even before the customer pays.
        // R-20: loading memo capped at today even when the
        // requested P&L period runs into the future — a
        // future-dated bill's fee is not billed/payable yet,
        // matching LoadingFees totals and Zakat.
        $memoToExcl = min(self::dayAfter($dateTo), date('Y-m-d', strtotime('+1 day')));
        $memoBindings = [':d_from' => $dateFrom, ':d_to' => $memoToExcl];
        $memoBranchSql = '';
        if ($branchId !== null) {
            $memoBranchSql = ' AND branch_id = :b_id';
            $memoBindings[':b_id'] = $branchId;
        }
        // M-04/R-07: billed memo is event-dated like the rest of
        // P&L. The old figure summed the CURRENT loading_fee of
        // period bills, so changing a fee next month restated
        // this period, and sale_loading_fee_adjustments (024)
        // was written but never read. Now: period bills at their
        // fee as known at period end (current minus later
        // changes), plus fee changes recorded in the period on
        // earlier bills, minus voids in the period of earlier
        // bills at their then-current fee.
        $adjTableExists = (bool)$pdo->query(
            "SHOW TABLES LIKE 'sale_loading_fee_adjustments'"
        )->fetchColumn();
        if ($adjTableExists) {
            $billedStmt = $pdo->prepare(
                "SELECT COALESCE(SUM(
                    COALESCE(s.loading_fee, 0) - COALESCE(adj.later_diff, 0)), 0)
                 FROM sales s
                 LEFT JOIN (
                    SELECT sale_id, SUM(amount_diff) AS later_diff
                    FROM sale_loading_fee_adjustments
                    WHERE created_at >= :d_to2
                    GROUP BY sale_id
                 ) adj ON adj.sale_id = s.id
                 WHERE s.sale_date >= :d_from AND s.sale_date < :d_to
                   AND (s.status <> 'VOID' OR s.voided_at IS NULL
                        OR s.voided_at >= :d_to3)"
                . ($branchId !== null ? ' AND s.branch_id = :b_id' : '')
            );
            $billedStmt->execute(array_merge($memoBindings, [
                ':d_to2' => $memoToExcl,
                ':d_to3' => $memoToExcl,
            ]));
            $loadingBilled = round((float)$billedStmt->fetchColumn(), 2);
            $adjStmt = $pdo->prepare(
                "SELECT COALESCE(SUM(a.amount_diff), 0)
                 FROM sale_loading_fee_adjustments a
                 INNER JOIN sales s ON s.id = a.sale_id
                 WHERE a.created_at >= :d_from AND a.created_at < :d_to
                   AND s.sale_date < :d_from2
                   AND (s.status <> 'VOID' OR s.voided_at IS NULL
                        OR s.voided_at >= :d_from3)"
                . ($branchId !== null ? ' AND a.branch_id = :b_id' : '')
            );
            $adjStmt->execute(array_merge($memoBindings, [
                ':d_from2' => $dateFrom, ':d_from3' => $dateFrom,
            ]));
            $loadingBilled = round(
                $loadingBilled + (float)$adjStmt->fetchColumn(), 2);
        } else {
            $billedStmt = $pdo->prepare(
                "SELECT COALESCE(SUM(COALESCE(loading_fee, 0)), 0) FROM sales
                 WHERE sale_date >= :d_from AND sale_date < :d_to
                   AND (status <> 'VOID' OR voided_at IS NULL OR voided_at >= :d_to2)"
                . $memoBranchSql
            );
            $billedStmt->execute(array_merge($memoBindings, [':d_to2' => $memoToExcl]));
            $loadingBilled = round((float)$billedStmt->fetchColumn(), 2);
        }
        $billedVoidStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(COALESCE(loading_fee, 0)), 0) FROM sales
             WHERE status = 'VOID' AND voided_at IS NOT NULL
               AND voided_at >= :d_from AND voided_at < :d_to
               AND sale_date < :d_from2"
            . $memoBranchSql
        );
        $billedVoidStmt->execute(array_merge($memoBindings, [':d_from2' => $dateFrom]));
        $loadingBilled = round($loadingBilled - (float)$billedVoidStmt->fetchColumn(), 2);

        $loadingPaid = 0.00;
        $loadingAllPaid = 0.00;
        $loadingTableExists = (bool)$pdo->query(
            "SHOW TABLES LIKE 'loading_fee_payments'"
        )->fetchColumn();
        if ($loadingTableExists) {
            $paidStmt = $pdo->prepare(
                "SELECT COALESCE(SUM(amount), 0) FROM loading_fee_payments
                 WHERE payment_date >= :d_from AND payment_date < :d_to
                   AND (status = 'ACTIVE' OR voided_at IS NULL OR voided_at >= :d_to2)"
                . $memoBranchSql
            );
            $paidStmt->execute(array_merge($memoBindings, [':d_to2' => $memoToExcl]));
            $loadingPaid = round((float)$paidStmt->fetchColumn(), 2);
            $paidVoidStmt = $pdo->prepare(
                "SELECT COALESCE(SUM(amount), 0) FROM loading_fee_payments
                 WHERE status = 'VOID' AND voided_at IS NOT NULL
                   AND voided_at >= :d_from AND voided_at < :d_to
                   AND payment_date < :d_from2"
                . $memoBranchSql
            );
            $paidVoidStmt->execute(array_merge($memoBindings, [':d_from2' => $dateFrom]));
            $loadingPaid = round($loadingPaid - (float)$paidVoidStmt->fetchColumn(), 2);

            $allPaidStmt = $pdo->prepare(
                "SELECT COALESCE(SUM(amount), 0) FROM loading_fee_payments
                 WHERE status = 'ACTIVE' AND payment_date <= CURDATE()" . $memoBranchSql
            );
            $allPaidStmt->execute($branchId !== null ? [':b_id' => $branchId] : []);
            $loadingAllPaid = round((float)$allPaidStmt->fetchColumn(), 2);
        }
        // Current balance payable (all time, same branch scope),
        // exactly as LoadingFeesController::totals computes it.
        $allBilledStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(COALESCE(loading_fee, 0)), 0) FROM sales
             WHERE status <> 'VOID' AND DATE(sale_date) <= CURDATE()" . $memoBranchSql
        );
        $allBilledStmt->execute($branchId !== null ? [':b_id' => $branchId] : []);
        $loadingPayable = round(
            (float)$allBilledStmt->fetchColumn() - $loadingAllPaid, 2);
        // R-20: future-dated fees left out of billed/payable,
        // reported so the cap is visible, never silent.
        $futureBilledStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(COALESCE(loading_fee, 0)), 0) FROM sales
             WHERE status <> 'VOID' AND DATE(sale_date) > CURDATE()" . $memoBranchSql
        );
        $futureBilledStmt->execute($branchId !== null ? [':b_id' => $branchId] : []);
        $loadingFutureExcluded = round((float)$futureBilledStmt->fetchColumn(), 2);

        // Inventory adjustments (F-14): shrinkage (OUT) is a loss and
        // found stock (IN) a gain in the period recorded, at the
        // unit_cost stored on the adjustment transaction (FIFO cost
        // for OUT since this batch). Opening stock and branch
        // transfers are not P&L and are excluded by reference_type.
        $invAdjQuery = "
            SELECT COALESCE(SUM(quantity * unit_cost), 0)
            FROM inventory_transactions
            WHERE reference_type = 'STOCK_ADJUSTMENT'
              AND transaction_type IN ('ADJUSTMENT_IN', 'ADJUSTMENT_OUT')
              AND created_at >= :d_from AND created_at < :d_to
        ";
        $invAdjBindings = [':d_from' => $dateFrom, ':d_to' => self::dayAfter($dateTo)];
        if ($branchId !== null) {
            $invAdjQuery .= " AND branch_id = :b_id";
            $invAdjBindings[':b_id'] = $branchId;
        }
        $invAdjStmt = $pdo->prepare($invAdjQuery);
        $invAdjStmt->execute($invAdjBindings);
        $inventoryAdjustment = round((float)$invAdjStmt->fetchColumn(), 2);

        // 2. Expenses (same branch filter as sales; legacy NULL-branch
        // expenses count only in the all-branches view)
        // M-17 signed: VOID expenses count on expense_date and
        // reverse (negative, same category) on voided_at, so a
        // later void never restates this period.
        $expBranch = $branchId !== null ? ' AND branch_id = :b_id' : '';
        $expBranch2 = $branchId !== null ? ' AND branch_id = :b_id2' : '';
        if (Policy::expensesHaveStatus($pdo)) {
            $expQuery = "
                SELECT category, COALESCE(SUM(signed_amount), 0) as category_total FROM (
                    SELECT category, amount as signed_amount FROM expenses
                    WHERE expense_date >= :d_from AND expense_date < :d_to{$expBranch}
                    UNION ALL
                    SELECT category, -amount as signed_amount FROM expenses
                    WHERE status = 'VOID' AND voided_at >= :d_from2 AND voided_at < :d_to2{$expBranch2}
                ) signed_expenses
                GROUP BY category ORDER BY category_total DESC";
            $expBindings = [':d_from' => $dateFrom, ':d_to' => self::dayAfter($dateTo),
                            ':d_from2' => $dateFrom, ':d_to2' => self::dayAfter($dateTo)];
            if ($branchId !== null) {
                $expBindings[':b_id'] = $branchId;
                $expBindings[':b_id2'] = $branchId;
            }
        } else {
            $expQuery = "
                SELECT category,
                       COALESCE(SUM(amount), 0) as category_total
                FROM expenses
                WHERE expense_date >= :d_from AND expense_date < :d_to{$expBranch}
                GROUP BY category ORDER BY category_total DESC";
            $expBindings = [':d_from' => $dateFrom, ':d_to' => self::dayAfter($dateTo)];
            if ($branchId !== null) {
                $expBindings[':b_id'] = $branchId;
            }
        }
        $expStmt = $pdo->prepare($expQuery);
        $expStmt->execute($expBindings);
        $expenseCategories = $expStmt->fetchAll(PDO::FETCH_ASSOC);

        $totalExpenses = 0.00;
        foreach ($expenseCategories as $ec) {
            $totalExpenses += (float)$ec['category_total'];
        }

        // R-04: Riyal sale profit is real other income and was
        // outside P&L entirely. It now counts in net profit,
        // event-dated from the locked sale snapshots (migration
        // 049): sale in its txn period, void reversing in the
        // void period. Reporting inclusion only — Riyal sale
        // cash is still NOT wired into the drawer/daily cash
        // movement (owner cash-path decision open), and the
        // fields below say so. Pre-049 (no snapshot column) the
        // figure is null, never a restated estimate.
        $riyalProfit = null;
        $riyalSoldRs = null;
        $riyalCostRs = null;
        try {
            $riyalReady = (bool)$pdo->query(
                "SHOW COLUMNS FROM riyal_transactions LIKE 'profit_rs_snapshot'"
            )->fetchColumn();
            if ($riyalReady) {
                $riyalBranch = $branchId !== null ? ' AND branch_id = :b_id' : '';
                $riyalBranch2 = $branchId !== null ? ' AND branch_id = :b_id2' : '';
                $riyalStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(profit), 0) AS profit,
                            COALESCE(SUM(sold_rs), 0) AS sold_rs,
                            COALESCE(SUM(cost_rs), 0) AS cost_rs FROM (
                        SELECT profit_rs_snapshot AS profit,
                               rs_amount AS sold_rs,
                               cost_rs_snapshot AS cost_rs
                        FROM riyal_transactions
                        WHERE type = 'SOLD'
                          AND txn_date >= :d_from AND txn_date < :d_to
                          AND (status = 'ACTIVE' OR voided_at IS NULL
                               OR voided_at >= :d_to2){$riyalBranch}
                        UNION ALL
                        SELECT -profit_rs_snapshot, -rs_amount,
                               -cost_rs_snapshot
                        FROM riyal_transactions
                        WHERE type = 'SOLD' AND status = 'VOID'
                          AND voided_at IS NOT NULL
                          AND voided_at >= :d_from2 AND voided_at < :d_to3
                          AND txn_date < :d_from3{$riyalBranch2}
                     ) r"
                );
                $riyalBindings = [
                    ':d_from' => $dateFrom,
                    ':d_to' => self::dayAfter($dateTo),
                    ':d_to2' => self::dayAfter($dateTo),
                    ':d_from2' => $dateFrom,
                    ':d_to3' => self::dayAfter($dateTo),
                    ':d_from3' => $dateFrom,
                ];
                if ($branchId !== null) {
                    $riyalBindings[':b_id'] = $branchId;
                    $riyalBindings[':b_id2'] = $branchId;
                }
                $riyalStmt->execute($riyalBindings);
                $riyalRow = $riyalStmt->fetch(PDO::FETCH_ASSOC) ?: [];
                $riyalProfit = round((float)($riyalRow['profit'] ?? 0), 2);
                $riyalSoldRs = round((float)($riyalRow['sold_rs'] ?? 0), 2);
                $riyalCostRs = round((float)($riyalRow['cost_rs'] ?? 0), 2);
            }
        } catch (\Throwable $e) {
            $riyalProfit = null;
            $riyalSoldRs = null;
            $riyalCostRs = null;
        }

        $grossProfit = (float)$salesData['gross_profit'];
        $netProfit = round(
            $grossProfit - $totalExpenses + $inventoryAdjustment
            + ($riyalProfit ?? 0.0), 2);
        $netMargin = ((float)$salesData['total_revenue'] > 0)
            ? round(($netProfit / (float)$salesData['total_revenue']) * 100, 2)
            : 0.00;

        Response::success([
            'date_from'           => $dateFrom,
            'date_to'             => $dateTo,
            // BIZ-14: P&L is EVENT-PERIOD basis (returns/voids in
            // the period recorded); dashboard/branch analytics are
            // sale-date basis at current net values. Labelled so
            // the legitimate difference is never mistaken for an
            // error; aligning them is an owner decision.
            'basis'               => 'EVENT_PERIOD',
            'basis_note'          => 'Profit & Loss uses event-period basis: sales in their sale period at original values, returns and voids in the period they were recorded. Dashboard and branch analytics use sale-date basis at current net values, so totals can differ for the same dates.',
            'total_sales_count'   => (int)$salesData['total_sales_count'],
            'total_revenue'       => (float)$salesData['total_revenue'],
            'gross_sales'         => (float)$salesData['gross_sales'],
            // Waterfall foots exactly: gross_sales - total_discounts
            // - returns - voids = total_revenue (H-03). Loading fees
            // are an amanat memo outside revenue, never added in.
            'total_discounts'     => round((float)$salesData['total_line_discounts']
                + (float)$salesData['total_order_discounts'], 2),
            'total_line_discounts'  => (float)$salesData['total_line_discounts'],
            'total_order_discounts' => (float)$salesData['total_order_discounts'],
            'total_loading_fees'    => $loadingBilled,
            'loading_fees_billed'   => $loadingBilled,
            'loading_fees_paid_mazdoor' => $loadingPaid,
            'loading_balance_payable' => $loadingPayable,
            'loading_future_billed_excluded' => $loadingFutureExcluded,
            'loading_payable_basis' => 'BILLED_UP_TO_TODAY_EXCLUDES_FUTURE_DATED_BILLS',
            'total_sales_returns' => (float)$salesData['total_sales_returns'],
            'total_voids'         => (float)$voidData['void_revenue'],
            'void_count'          => (int)$voidData['void_count'],
            'inventory_adjustment' => $inventoryAdjustment,
            'riyal_profit' => $riyalProfit,
            'riyal_sold_rs' => $riyalSoldRs,
            'riyal_cost_rs' => $riyalCostRs,
            'riyal_included_in_net_profit' => $riyalProfit !== null,
            'riyal_basis_note' => $riyalProfit !== null
                ? 'Riyal profit (locked sale snapshots, event-dated) is included in net profit as other income. Riyal sale cash is not wired into the drawer or daily cash movement until the owner decides the cash path.'
                : 'Riyal profit is not included: migration 049 (sale profit snapshots) has not run on this server yet.',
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
        self::rejectUnsupportedParams($request, ['month']);

        $rawLimit = $request->query('limit');
        if ($rawLimit !== null && $rawLimit !== ''
            && (!is_scalar($rawLimit) || !preg_match('/^\d+$/', trim((string)$rawLimit))
                || (int)$rawLimit < 1 || (int)$rawLimit > 100)) {
            Response::error('limit must be a whole number between 1 and 100.', 422);
            return;
        }
        $limit = $rawLimit === null || $rawLimit === '' ? 10 : (int)$rawLimit;
        [$dateFrom, $dateTo] = self::dateRange($request);
        // F-10: optional branch filter, same contract as profit-loss
        // (absent/'all' = every branch). ADMIN-only endpoint, so no
        // cashier scope guard is needed here.
        $pdo = Database::getConnection();
        $branchId = self::branchParam($request, $pdo);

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
                    -- BIZ-18: new lines already carry their allocated
                    -- order discount in line_profit; only the
                    -- un-allocated remainder (legacy rows) comes off.
                    - GREATEST(CASE WHEN bill.line_total_sum > 0.005
                           THEN LEAST(s.discount_amount, bill.line_total_sum)
                                * si.line_total / bill.line_total_sum
                           ELSE 0 END
                           - COALESCE(si.order_discount_allocated, 0), 0)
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
            WHERE s.sale_date >= :s_from AND s.sale_date < :s_to AND s.status = 'COMPLETED'
            " . ($branchId !== null ? " AND s.branch_id = :b_id" : "") . "
            GROUP BY p.id, p.name, p.sku, p.unit, c.name
            HAVING units_sold > 0
            ORDER BY units_sold DESC
            LIMIT :limit
        ");

        $stmt->bindValue(':s_from', $dateFrom);
        $stmt->bindValue(':s_to', self::dayAfter($dateTo));
        if ($branchId !== null) {
            $stmt->bindValue(':b_id', $branchId, PDO::PARAM_INT);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $bestsellers = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // R-23 basis label: sale-date period, net of returns
        // recorded up to now (a later return restates this
        // list), unlike event-period P&L.
        Response::success($bestsellers, '', 200, [
            'basis' => 'SALE_DATE_NET_OF_RETURNS_TO_DATE',
            'basis_note' => 'Bestsellers count completed bills by sale date in the period, net of returns recorded up to now and after bill discount allocation. A return recorded later restates this list; Profit & Loss (event-period) will not match exactly.',
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'branch_id' => $branchId,
        ]);
    }

    /**
     * GET /api/reports/summary (Store Real-Time KPI Dashboard Overview)
     */
    public function summary(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';
        self::rejectUnsupportedParams($request, ['month']);
        // BIZ-24: validate any date params even though summary is
        // today/month based; bad dates must not silently return 200.
        self::dateRange($request);

        $pdo = Database::getConnection();

        $today = date('Y-m-d');
        $thisMonth = date('Y-m-01');
        // Branch scope: cashier own branch only; ADMIN all or ?branch_id=
        $summaryBranchId = null;
        if (!$isAdmin) {
            [$branchOk, $requestedBranch] = InputValidation::branchId($request->query('branch_id'), true);
            if (!$branchOk) {
                Response::error('branch_id must be a valid branch id, or all.', 422);
                return;
            }
            $rawBranch = $request->query('branch_id');
            if ((is_string($rawBranch) && strtolower(trim($rawBranch)) === 'all')
                || ($requestedBranch !== null && $requestedBranch !== (int)$session['branchId'])) {
                Response::error('Forbidden: cashiers can only view their own branch.', 403);
                return;
            }
            $summaryBranchId = (int)$session['branchId'];
        } else {
            $summaryBranchId = self::branchParam($request, $pdo);
        }

        // Today / month sales (F-18): same period policy as P&L
        // (F-08) instead of current net_total/gross_profit, which a
        // later return or void silently restated. Revenue/profit =
        // original bills dated in the period (VOID snapshot included
        // when voided_at is known) minus returns and voids recorded
        // in the period. paid stays the current paid_amount of the
        // period's completed bills (collections against those bills).
        // The month is capped at today so a future-dated sale cannot
        // inflate this month. Branch clause is qualified per query.
        $periodSales = function (string $from, string $to) use ($pdo, $isAdmin, $summaryBranchId) {
            $branchSales = $summaryBranchId !== null ? " AND s.branch_id = ?" : "";
            $branchRet = $summaryBranchId !== null
                ? " AND COALESCE(sr.branch_id, s.branch_id) = ?" : "";
            $branchVoid = $summaryBranchId !== null ? " AND branch_id = ?" : "";
            $bp = $summaryBranchId !== null ? [$summaryBranchId] : [];

            $stmt = $pdo->prepare("
                SELECT COUNT(*) as count,
                    COALESCE(SUM(COALESCE(s.original_grand_total, s.grand_total) - COALESCE(s.loading_fee, 0)), 0) as revenue,
                    COALESCE(SUM(CASE WHEN s.status = 'COMPLETED' THEN s.paid_amount ELSE 0 END), 0) as paid,
                    " . ($isAdmin
                        ? "COALESCE(SUM(s.gross_profit - COALESCE(s.loading_fee, 0) + COALESCE(ret.profit_reversed, 0)), 0) as profit"
                        : "0 as profit") . "
                FROM sales s
                LEFT JOIN (
                    SELECT sale_id, SUM(profit_reversed_amount) AS profit_reversed
                    FROM sales_returns GROUP BY sale_id
                ) ret ON ret.sale_id = s.id
                WHERE s.sale_date >= ? AND s.sale_date < ?
                  AND (s.status = 'COMPLETED'
                       OR (s.status = 'VOID' AND s.voided_at IS NOT NULL)){$branchSales}
            ");
            $stmt->execute(array_merge([$from, self::dayAfter($to)], $bp));
            $data = $stmt->fetch(PDO::FETCH_ASSOC);

            $retStmt = $pdo->prepare("
                SELECT COALESCE(SUM(sr.total_refund_amount), 0) as refunds,
                       COALESCE(SUM(sr.profit_reversed_amount), 0) as profit_reversed
                FROM sales_returns sr
                INNER JOIN sales s ON s.id = sr.sale_id AND s.status = 'COMPLETED'
                WHERE sr.created_at >= ? AND sr.created_at < ?{$branchRet}
            ");
            $retStmt->execute(array_merge([$from, self::dayAfter($to)], $bp));
            $ret = $retStmt->fetch(PDO::FETCH_ASSOC);

            $voidStmt = $pdo->prepare("
                SELECT COALESCE(SUM(COALESCE(original_grand_total, grand_total) - COALESCE(loading_fee, 0)), 0) as void_revenue,
                       COALESCE(SUM(gross_profit - COALESCE(loading_fee, 0)), 0) as void_profit
                FROM sales
                WHERE status = 'VOID' AND voided_at IS NOT NULL
                  AND voided_at >= ? AND voided_at < ?{$branchVoid}
            ");
            $voidStmt->execute(array_merge([$from, self::dayAfter($to)], $bp));
            $void = $voidStmt->fetch(PDO::FETCH_ASSOC);

            $data['revenue'] = round((float)$data['revenue']
                - (float)$ret['refunds'] - (float)$void['void_revenue'], 2);
            $data['profit'] = $isAdmin
                ? round((float)$data['profit']
                    - (float)$ret['profit_reversed'] - (float)$void['void_profit'], 2)
                : 0.0;
            return $data;
        };
        $todayData = $periodSales($today, $today);
        $monthData = $periodSales($thisMonth, $today);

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
            // R-25: all-branches balances derive from the same
            // formula as a single branch (bill dues + opening
            // remainders, every branch incl. legacy NULL-branch
            // rows), never the stored customers/suppliers balance
            // columns — the two definitions diverged whenever a
            // stored balance drifted, so all-branch and the sum
            // of branches disagreed.
            $custDue = (float)$pdo->query(
                "SELECT COALESCE((SELECT SUM(due_amount) FROM sales WHERE status = 'COMPLETED'), 0)
                      + COALESCE((SELECT SUM(remaining_amount) FROM customer_opening_receivables), 0)"
            )->fetchColumn();
            $supDue = (float)$pdo->query(
                "SELECT COALESCE((SELECT SUM(due_amount) FROM purchases), 0)
                      + COALESCE((SELECT SUM(remaining_amount) FROM supplier_opening_payables), 0)"
            )->fetchColumn();
            $alerts = $pdo->query("
                SELECT
                    SUM(CASE WHEN current_stock <= 0 THEN 1 ELSE 0 END) as out_of_stock,
                    SUM(CASE WHEN current_stock > 0 AND current_stock <= minimum_stock THEN 1 ELSE 0 END) as low_stock,
                    COUNT(*) as total_items
                FROM products WHERE status = 'active'
            ")->fetch(PDO::FETCH_ASSOC);
        }

        Response::success([
            // R-23 basis labels (see periodSales / R-25 above).
            'basis' => 'EVENT_PERIOD',
            'basis_note' => 'Today/this-month revenue and profit use event-period basis: bills in their sale period at original values (loading fee excluded), returns and voids in the period recorded. Collected (paid) is the current paid amount on those period bills. Receivables/payables are current derived balances: bill dues plus opening remainders, all branches combined the same way as one branch.',
            'balances_basis' => 'DERIVED_BILL_DUES_PLUS_OPENING_REMAINDERS',
            'branch_id' => $summaryBranchId,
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
        self::rejectUnsupportedParams($request, ['month']);

        $rawDays = $request->query('days');
        if ($rawDays !== null && $rawDays !== ''
            && (!is_scalar($rawDays) || !preg_match('/^\d+$/', trim((string)$rawDays))
                || (int)$rawDays < 1 || (int)$rawDays > 3650)) {
            Response::error('days must be a whole number between 1 and 3650.', 422);
            return;
        }
        $days = $rawDays === null || $rawDays === '' ? 60 : (int)$rawDays;
        $cutoffDate = date('Y-m-d', strtotime("-{$days} days"));

        $pdo = Database::getConnection();
        // Optional branch scope: absent/''/'all' keeps the
        // all-branch report (global products.current_stock,
        // last sale anywhere). With a branch_id, stock and tied
        // capital come from that branch's branch_stocks row
        // only and last_sold_date counts only that branch's
        // sales, so stock sitting dead in one branch is not
        // hidden by sales in another.
        $branchId = self::branchParam($request, $pdo);
        $stockExpr = $branchId === null ? 'p.current_stock' : 'bs.current_stock';
        $branchJoin = $branchId === null ? '' :
            'INNER JOIN branch_stocks bs ON bs.product_id = p.id AND bs.branch_id = :branch_stock';
        $saleBranch = $branchId === null ? '' : ' AND s.branch_id = :branch_sale';
        $branchParams = $branchId === null ? [] :
            [':branch_stock' => $branchId, ':branch_sale' => $branchId];

        $stmt = $pdo->prepare("
            SELECT 
                p.id,
                p.sku,
                p.name,
                p.unit,
                p.purchase_price,
                p.selling_price,
                {$stockExpr} as current_stock,
                ({$stockExpr} * CASE WHEN p.weighted_avg_cost > 0
                     THEN p.weighted_avg_cost ELSE p.purchase_price END) as tied_capital,
                c.name as category_name,
                MAX(s.sale_date) as last_sold_date
            FROM products p
            {$branchJoin}
            LEFT JOIN categories c ON p.category_id = c.id
            LEFT JOIN sale_items si ON p.id = si.product_id
            LEFT JOIN sales s ON si.sale_id = s.id AND s.status = 'COMPLETED'{$saleBranch}
            WHERE p.status = 'active' AND {$stockExpr} > 0
            GROUP BY p.id, p.sku, p.name, p.unit, p.purchase_price, p.selling_price, {$stockExpr}, c.name
            HAVING last_sold_date IS NULL OR last_sold_date < :cutoff
            ORDER BY tied_capital DESC
            LIMIT 100
        ");

        $stmt->execute([':cutoff' => $cutoffDate] + $branchParams);
        $deadStock = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($deadStock as &$ds) {
            $ds['tied_capital'] = (float)$ds['tied_capital'];
        }
        unset($ds);

        // M-18: totals cover the FULL dead-stock set, not just
        // the top-100 page above. Same WHERE/HAVING definition,
        // aggregated in a derived table so the count/capital can
        // never disagree with the list's membership rule.
        $aggBranchParams = $branchId === null ? [] :
            [':branch_stock_agg' => $branchId, ':branch_sale_agg' => $branchId];
        $aggBranchJoin = $branchId === null ? '' :
            'INNER JOIN branch_stocks bs ON bs.product_id = p.id AND bs.branch_id = :branch_stock_agg';
        $aggSaleBranch = $branchId === null ? '' : ' AND s.branch_id = :branch_sale_agg';
        $aggStmt = $pdo->prepare("
            SELECT COUNT(*) AS total_items_count,
                   COALESCE(SUM(tied_capital), 0) AS total_tied_capital
            FROM (
                SELECT
                    p.id,
                    ({$stockExpr} * CASE WHEN p.weighted_avg_cost > 0
                         THEN p.weighted_avg_cost ELSE p.purchase_price END) as tied_capital,
                    MAX(s.sale_date) as last_sold_date
                FROM products p
                {$aggBranchJoin}
                LEFT JOIN sale_items si ON p.id = si.product_id
                LEFT JOIN sales s ON si.sale_id = s.id AND s.status = 'COMPLETED'{$aggSaleBranch}
                WHERE p.status = 'active' AND {$stockExpr} > 0
                GROUP BY p.id, {$stockExpr}, p.weighted_avg_cost, p.purchase_price
                HAVING last_sold_date IS NULL OR last_sold_date < :cutoff_agg
            ) dead
        ");
        $aggStmt->execute([':cutoff_agg' => $cutoffDate] + $aggBranchParams);
        $agg = $aggStmt->fetch(PDO::FETCH_ASSOC);

        Response::success([
            // R-23 basis label.
            'basis' => 'CURRENT_STOCK_NO_SALE_WITHIN_THRESHOLD',
            'basis_note' => 'Dead stock is current stock on hand with no completed sale in the threshold days (all branches, or the selected branch stock/sales when a branch is chosen). Tied capital values that stock at weighted average cost (purchase price when no WAC).',
            'days_threshold'     => $days,
            // null = all branches (the default report).
            'branch_id'          => $branchId,
            // Full-set totals (all dead items, not only the page).
            'total_items_count'  => (int)$agg['total_items_count'],
            'total_tied_capital' => round((float)$agg['total_tied_capital'], 2),
            // The items list itself is the top 100 by tied capital.
            'items_returned'     => count($deadStock),
            'items_limit'        => 100,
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
        self::rejectUnsupportedParams($request, ['month', 'branch_id']);

        $rawThreshold = $request->query('threshold');
        if ($rawThreshold !== null && $rawThreshold !== ''
            && (!is_scalar($rawThreshold) || !is_numeric(trim((string)$rawThreshold))
                || (float)$rawThreshold < 0 || (float)$rawThreshold > 1000)) {
            Response::error('threshold must be a number between 0 and 1000.', 422);
            return;
        }
        $threshold = $rawThreshold === null || $rawThreshold === '' ? 5.0 : (float)$rawThreshold;
        // Pagination: limit defaults to the historical 500-row
        // page; offset walks the rest of the alert set (meta
        // total says how many there are). Invalid values are a
        // clear 422, never silently cast (BIZ-24).
        $rawLimit = $request->query('limit');
        if ($rawLimit !== null && $rawLimit !== ''
            && (!is_scalar($rawLimit) || !preg_match('/^\d+$/', trim((string)$rawLimit))
                || (int)$rawLimit < 1 || (int)$rawLimit > 5000)) {
            Response::error('limit must be a whole number between 1 and 5000.', 422);
            return;
        }
        $limit = $rawLimit === null || $rawLimit === '' ? 500 : (int)$rawLimit;
        $rawOffset = $request->query('offset');
        if ($rawOffset !== null && $rawOffset !== ''
            && (!is_scalar($rawOffset) || !preg_match('/^\d+$/', trim((string)$rawOffset))
                || (int)$rawOffset > 1000000)) {
            Response::error('offset must be a whole number between 0 and 1000000.', 422);
            return;
        }
        $offset = $rawOffset === null || $rawOffset === '' ? 0 : (int)$rawOffset;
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
              AND ABS(p.cost_change_percent) >= :threshold
            ORDER BY ABS(p.cost_change_percent) DESC, p.last_cost_update DESC, p.id ASC
            LIMIT :limit OFFSET :offset
        ");
        $stmt->bindValue(':threshold', $threshold);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $alerts = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // M-18: the old OR clause (any cost != previous_cost)
        // bypassed the threshold entirely; the filter is now
        // only ABS(cost_change_percent) >= threshold, so
        // threshold=0 matches every active product (>=, not >).
        // Total uses the identical WHERE, so a capped page
        // (default 500 rows) is never mistaken for the whole
        // alert set; offset/limit walk the rest.
        $countStmt = $pdo->prepare("
            SELECT COUNT(*) FROM products p
            WHERE p.status = 'active'
              AND ABS(p.cost_change_percent) >= :threshold_count
        ");
        $countStmt->execute([':threshold_count' => $threshold]);
        $alertsTotal = (int)$countStmt->fetchColumn();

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
        unset($a);

        Response::success($alerts, '', 200, [
            // R-23 basis label.
            'basis' => 'CURRENT_COST_CHANGE_VS_PREVIOUS_COST',
            'basis_note' => 'Price alerts compare each active product current purchase cost with its previous cost; margin uses the current selling price. This is a current snapshot, not a period report.',
            'total' => $alertsTotal,
            'returned' => count($alerts),
            'limit' => $limit,
            'offset' => $offset,
            'threshold' => $threshold,
        ]);
    }

    /**
     * GET /api/reports/daily?date=YYYY-MM-DD (Stage E daily branch report)
     *
     * Figure definitions (all for the given Asia/Karachi calendar date;
     * stored timestamps are local time as everywhere else in the system):
     * - sales_total / sales_count: SUM(original_grand_total) / COUNT
     *   of bills whose sale_date is that date, grouped by
     *   sales.branch_id (F-08 period policy: a later return or void
     *   no longer restates the sale day; returns and voids reverse
     *   in their own columns on their own dates below). VOID bills
     *   with a known voided_at count at their snapshot total;
     *   legacy VOID rows without voided_at stay excluded.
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
     * - paint_card_cash_out: ACTIVE paint card payouts that date
     *   (paint_card_returns.return_date, branch_id), cash out of the
     *   drawer exactly as CashDrawerController counts them per shift;
     *   a VOID payout drops out, like the drawer term.
     * - paint_card_claim_cash_received / paint_card_claim_bank_received:
     *   claim settlements that date (settlement_date, branch_id) split
     *   by method. Cash enters net movement; Bank is shown separately
     *   and never enters cash. 'Adjusted in Purchase Bill' is neither
     *   cash nor bank and stays out of both columns.
     * - hawala_cash_out: ACTIVE direct hawala payouts that date
     *   (hawala_payments.payment_date; direct payouts are always
     *   cash) plus PAID CASH order receivers paid that date
     *   (hawala_order_receivers.paid_at), by branch_id — the same
     *   cash-out terms the drawer counts per shift.
     * - hawala_non_cash_paid_out (R-01): PAID BANK/JAZZCASH/
     *   EASYPAISA order receivers that date. Informational only:
     *   no drawer cash moved, so it never enters hawala_cash_out
     *   or net_cash_movement.
     * - hawala_client_cash_received / hawala_client_bank_received:
     *   client advance/settlement funds that date (fund_date,
     *   branch_id) split by method; only Cash enters net movement,
     *   Bank is a separate column.
     * - net_cash_movement = checkout_cash_received - void_cash_refund
     *   - sales_return_cash_refund + khata_cash_received
     *   - supplier_cash_paid - cash_expenses - paint_card_cash_out
     *   + paint_card_claim_cash_received - hawala_cash_out
     *   + hawala_client_cash_received.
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
        self::rejectUnsupportedParams($request, ['month']);
        if ($request->query('branch_id') !== null && $request->query('branch_id') !== '') {
            Response::error('branch_id is not supported on the daily report; it returns every branch (cashiers see only their own).', 422);
            return;
        }

        $pdo = Database::getConnection();
        $fields = ['sales_count', 'sales_total', 'checkout_cash_received',
            'void_count', 'void_amount', 'void_cash_refund',
            'sales_return_count', 'sales_return_amount',
            'sales_return_cash_refund',
            'khata_received', 'khata_cash_received', 'supplier_payments_paid',
            'supplier_cash_paid', 'expenses_total', 'cash_expenses',
            'bypass_cash_expenses',
            'paint_card_cash_out', 'paint_card_claim_cash_received',
            'paint_card_claim_bank_received',
            'hawala_cash_out', 'hawala_non_cash_paid_out',
            'hawala_client_cash_received',
            'hawala_client_bank_received', 'loading_fee_cash_out',
            'general_udhaar_cash_out', 'general_udhaar_cash_in',
            'riyal_sold_rs', 'riyal_profit',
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

        // OPS-03: half-open [date, date+1) on raw datetime columns.
        $dateNext = self::dayAfter($date);
        $run = function (string $sql, ?array $params = null) use ($pdo, $date, $dateNext) {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params ?? [$date, $dateNext]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        };

        foreach ($run("SELECT branch_id, COUNT(*) AS c, COALESCE(SUM(COALESCE(original_grand_total, grand_total) - COALESCE(loading_fee, 0)),0) AS t
                        FROM sales WHERE sale_date >= ? AND sale_date < ?
                          AND (status = 'COMPLETED'
                               OR (status = 'VOID' AND voided_at IS NOT NULL))
                        GROUP BY branch_id") as $r) {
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
                          AND cp.payment_date >= ? AND cp.payment_date < ?
                        GROUP BY s.branch_id") as $r) {
            $add($r['branch_id'], 'checkout_cash_received', $cents($r['t']));
        }
        foreach ($run("SELECT s.branch_id AS branch_id, COALESCE(SUM(cp.amount),0) AS t
                        FROM customer_payments cp JOIN sales s ON cp.sale_id = s.id
                        WHERE cp.branch_id IS NULL AND cp.payment_method = 'Cash'
                          AND cp.status = 'REVERSED' AND cp.reversed_at IS NOT NULL
                          AND cp.reversed_at >= ? AND cp.reversed_at < ?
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
                        WHERE sr.created_at >= ? AND sr.created_at < ?
                        GROUP BY COALESCE(sr.branch_id, s.branch_id)") as $r) {
            $add($r['branch_id'], 'sales_return_count', (int)$r['c']);
            $add($r['branch_id'], 'sales_return_amount', $cents($r['amt']));
            $add($r['branch_id'], 'sales_return_cash_refund', $cents($r['t']));
        }
        foreach ($run("SELECT branch_id, COUNT(*) AS c,
                              COALESCE(SUM(COALESCE(original_grand_total, grand_total) - COALESCE(loading_fee, 0)),0) AS amt,
                              COALESCE(SUM(void_cash_refund),0) AS t
                        FROM sales
                        WHERE status = 'VOID' AND voided_at IS NOT NULL
                          AND voided_at >= ? AND voided_at < ? GROUP BY branch_id") as $r) {
            $add($r['branch_id'], 'void_count', (int)$r['c']);
            $add($r['branch_id'], 'void_amount', $cents($r['amt']));
            $add($r['branch_id'], 'void_cash_refund', $cents($r['t']));
        }
        foreach ($run("SELECT branch_id, COALESCE(SUM(amount),0) AS t,
                              COALESCE(SUM(CASE WHEN payment_method = 'Cash' THEN amount ELSE 0 END),0) AS cash_t
                        FROM customer_payments
                        WHERE branch_id IS NOT NULL AND payment_method <> 'Store Credit'
                          AND payment_date >= ? AND payment_date < ? GROUP BY branch_id") as $r) {
            $add($r['branch_id'], 'khata_received', $cents($r['t']));
            $add($r['branch_id'], 'khata_cash_received', $cents($r['cash_t']));
        }
        foreach ($run("SELECT branch_id, COALESCE(SUM(amount),0) AS t,
                              COALESCE(SUM(CASE WHEN payment_method = 'Cash' THEN amount ELSE 0 END),0) AS cash_t
                        FROM customer_payments
                        WHERE branch_id IS NOT NULL AND payment_method <> 'Store Credit' AND status = 'REVERSED'
                          AND reversed_at IS NOT NULL AND reversed_at >= ? AND reversed_at < ?
                        GROUP BY branch_id") as $r) {
            $add($r['branch_id'], 'khata_received', -$cents($r['t']));
            $add($r['branch_id'], 'khata_cash_received', -$cents($r['cash_t']));
        }
        foreach ($run("SELECT branch_id, COALESCE(SUM(amount),0) AS t,
                              COALESCE(SUM(CASE WHEN payment_method = 'Cash' THEN amount ELSE 0 END),0) AS cash_t
                        FROM supplier_payments
                        WHERE payment_date >= ? AND payment_date < ?
                        GROUP BY branch_id") as $r) {
            $add($r['branch_id'], 'supplier_payments_paid', $cents($r['t']));
            $add($r['branch_id'], 'supplier_cash_paid', $cents($r['cash_t']));
        }
        foreach ($run("SELECT branch_id, COALESCE(SUM(amount),0) AS t,
                              COALESCE(SUM(CASE WHEN payment_method = 'Cash' THEN amount ELSE 0 END),0) AS cash_t
                        FROM supplier_payments
                        WHERE status = 'REVERSED' AND reversed_at IS NOT NULL
                          AND reversed_at >= ? AND reversed_at < ? GROUP BY branch_id") as $r) {
            $add($r['branch_id'], 'supplier_payments_paid', -$cents($r['t']));
            $add($r['branch_id'], 'supplier_cash_paid', -$cents($r['cash_t']));
        }
        foreach ($run("SELECT branch_id, COALESCE(SUM(amount),0) AS t,
                              COALESCE(SUM(CASE WHEN payment_method = 'Cash' THEN amount ELSE 0 END),0) AS cash_t
                        FROM expenses WHERE expense_date >= ? AND expense_date < ? GROUP BY branch_id") as $r) {
            $add($r['branch_id'], 'expenses_total', $cents($r['t']));
            $add($r['branch_id'], 'cash_expenses', $cents($r['cash_t']));
        }
        // M-17: VOID expense reversal dated on voided_at (negative
        // leg); the original day above is never restated.
        if (Policy::expensesHaveStatus($pdo)) {
            foreach ($run("SELECT branch_id, COALESCE(SUM(amount),0) AS t,
                                  COALESCE(SUM(CASE WHEN payment_method = 'Cash' THEN amount ELSE 0 END),0) AS cash_t
                            FROM expenses
                            WHERE status = 'VOID' AND voided_at >= ? AND voided_at < ?
                            GROUP BY branch_id") as $r) {
                $add($r['branch_id'], 'expenses_total', -$cents($r['t']));
                $add($r['branch_id'], 'cash_expenses', -$cents($r['cash_t']));
            }
        }
        // M-04: ADMIN drawer-bypass cash expenses (backdated /
        // no-shift, reason recorded) never left a drawer that
        // day, so they are their own line and stay OUT of
        // net_cash_movement below instead of distorting it.
        // Guarded: column arrives with migration 035.
        try {
            foreach ($run("SELECT branch_id, COALESCE(SUM(amount),0) AS t
                            FROM expenses
                            WHERE payment_method = 'Cash'
                              AND drawer_bypass_reason IS NOT NULL
                              AND drawer_bypass_reason <> ''
                              AND expense_date >= ? AND expense_date < ?
                            GROUP BY branch_id") as $r) {
                $add($r['branch_id'], 'bypass_cash_expenses', $cents($r['t']));
            }
            if (Policy::expensesHaveStatus($pdo)) {
                foreach ($run("SELECT branch_id, COALESCE(SUM(amount),0) AS t
                                FROM expenses
                                WHERE payment_method = 'Cash'
                                  AND drawer_bypass_reason IS NOT NULL
                                  AND drawer_bypass_reason <> ''
                                  AND status = 'VOID'
                                  AND voided_at >= ? AND voided_at < ?
                                GROUP BY branch_id") as $r) {
                    $add($r['branch_id'], 'bypass_cash_expenses', -$cents($r['t']));
                }
            }
        } catch (\Throwable $e) {
            // Pre-035 database: no bypass column, term absent.
        }

        // Paint card claims (migration 025, BIZ-04): dated, branch-
        // scoped versions of the drawer terms — ACTIVE payouts are
        // cash out on return_date; claim settlements are cash/bank in
        // on settlement_date. Guarded like opening balances below so a
        // pre-025 database still gets its daily report.
        try {
            // M-04: payout counts on return_date even if voided
            // later; the void reverses on voided_at. Same-day
            // payout+void nets zero.
            foreach ($run("SELECT branch_id, COALESCE(SUM(card_amount),0) AS t
                            FROM paint_card_returns
                            WHERE return_date = ?
                              AND (status = 'ACTIVE' OR voided_at IS NULL
                                   OR DATE(voided_at) > ?)
                            GROUP BY branch_id", [$date, $date]) as $r) {
                $add($r['branch_id'], 'paint_card_cash_out', $cents($r['t']));
            }
            foreach ($run("SELECT branch_id, COALESCE(SUM(card_amount),0) AS t
                            FROM paint_card_returns
                            WHERE status = 'VOID' AND voided_at IS NOT NULL
                              AND voided_at >= ? AND voided_at < ?
                              AND return_date < ?
                            GROUP BY branch_id", [$date, $dateNext, $date]) as $r) {
                $add($r['branch_id'], 'paint_card_cash_out', -$cents($r['t']));
            }
            // Receipts count on settlement_date whatever their
            // current status; BIZ-16 reversals subtract on
            // reversed_at (same-day receipt + reversal nets zero).
            foreach ($run("SELECT branch_id,
                                  COALESCE(SUM(CASE WHEN method = 'Cash' THEN amount ELSE 0 END),0) AS cash_t,
                                  COALESCE(SUM(CASE WHEN method = 'Bank' THEN amount ELSE 0 END),0) AS bank_t
                            FROM paint_card_claim_settlements
                            WHERE settlement_date = ? GROUP BY branch_id", [$date]) as $r) {
                $add($r['branch_id'], 'paint_card_claim_cash_received', $cents($r['cash_t']));
                $add($r['branch_id'], 'paint_card_claim_bank_received', $cents($r['bank_t']));
            }
            foreach ($run("SELECT branch_id,
                                  COALESCE(SUM(CASE WHEN method = 'Cash' THEN amount ELSE 0 END),0) AS cash_t,
                                  COALESCE(SUM(CASE WHEN method = 'Bank' THEN amount ELSE 0 END),0) AS bank_t
                            FROM paint_card_claim_settlements
                            WHERE status = 'REVERSED' AND reversed_at IS NOT NULL
                              AND reversed_at >= ? AND reversed_at < ?
                            GROUP BY branch_id") as $r) {
                $add($r['branch_id'], 'paint_card_claim_cash_received', -$cents($r['cash_t']));
                $add($r['branch_id'], 'paint_card_claim_bank_received', -$cents($r['bank_t']));
            }
        } catch (\Throwable $e) {
            // Pre-025 database: paint terms simply absent.
        }

        // Hawala Hundi (migrations 027/028, BIZ-04): ACTIVE direct
        // payouts + PAID order receivers are cash out on their paid
        // date; client advance/settlement funds are cash/bank in on
        // fund_date. Same drawer terms, dated and branch-scoped.
        try {
            foreach ($run("SELECT branch_id, COALESCE(SUM(amount),0) AS t
                            FROM hawala_payments
                            WHERE payment_date = ?
                              AND (status = 'ACTIVE' OR voided_at IS NULL
                                   OR DATE(voided_at) > ?)
                            GROUP BY branch_id", [$date, $date]) as $r) {
                $add($r['branch_id'], 'hawala_cash_out', $cents($r['t']));
            }
            foreach ($run("SELECT branch_id, COALESCE(SUM(amount),0) AS t
                            FROM hawala_payments
                            WHERE status = 'VOID' AND voided_at IS NOT NULL
                              AND voided_at >= ? AND voided_at < ?
                              AND payment_date < ?
                            GROUP BY branch_id", [$date, $dateNext, $date]) as $r) {
                $add($r['branch_id'], 'hawala_cash_out', -$cents($r['t']));
            }
            foreach ($run("SELECT branch_id,
                                  COALESCE(SUM(CASE WHEN method = 'Cash' THEN amount ELSE 0 END),0) AS cash_t,
                                  COALESCE(SUM(CASE WHEN method = 'Bank' THEN amount ELSE 0 END),0) AS bank_t
                            FROM hawala_client_funds
                            WHERE fund_date = ? GROUP BY branch_id", [$date]) as $r) {
                $add($r['branch_id'], 'hawala_client_cash_received', $cents($r['cash_t']));
                $add($r['branch_id'], 'hawala_client_bank_received', $cents($r['bank_t']));
            }
            // BIZ-16 reversals subtract on reversed_at.
            foreach ($run("SELECT branch_id,
                                  COALESCE(SUM(CASE WHEN method = 'Cash' THEN amount ELSE 0 END),0) AS cash_t,
                                  COALESCE(SUM(CASE WHEN method = 'Bank' THEN amount ELSE 0 END),0) AS bank_t
                            FROM hawala_client_funds
                            WHERE status = 'REVERSED' AND reversed_at IS NOT NULL
                              AND reversed_at >= ? AND reversed_at < ?
                            GROUP BY branch_id") as $r) {
                $add($r['branch_id'], 'hawala_client_cash_received', -$cents($r['cash_t']));
                $add($r['branch_id'], 'hawala_client_bank_received', -$cents($r['bank_t']));
            }
        } catch (\Throwable $e) {
            // Pre-027 database: hawala terms simply absent.
        }
        try {
            // R-01: split order payouts by the order payment
            // method (migration 046). Only CASH is drawer cash
            // out; BANK/JAZZCASH/EASYPAISA is reported separately
            // and stays out of net_cash_movement.
            foreach ($run("SELECT r.branch_id AS branch_id,
                                  COALESCE(SUM(CASE WHEN COALESCE(o.payment_method, 'CASH') = 'CASH'
                                                    THEN r.amount ELSE 0 END),0) AS cash_t,
                                  COALESCE(SUM(CASE WHEN COALESCE(o.payment_method, 'CASH') <> 'CASH'
                                                    THEN r.amount ELSE 0 END),0) AS non_cash_t
                            FROM hawala_order_receivers r
                            INNER JOIN hawala_orders o ON o.id = r.order_id
                            WHERE r.status = 'PAID' AND r.paid_at IS NOT NULL
                              AND r.paid_at >= ? AND r.paid_at < ?
                            GROUP BY r.branch_id") as $r) {
                $add($r['branch_id'], 'hawala_cash_out', $cents($r['cash_t']));
                $add($r['branch_id'], 'hawala_non_cash_paid_out', $cents($r['non_cash_t']));
            }
        } catch (\Throwable $e) {
            // Pre-046 (no payment_method) or pre-028 database:
            // every order payout was drawer cash, as before.
            try {
                foreach ($run("SELECT branch_id, COALESCE(SUM(amount),0) AS t
                                FROM hawala_order_receivers
                                WHERE status = 'PAID' AND paid_at IS NOT NULL
                                  AND paid_at >= ? AND paid_at < ?
                                GROUP BY branch_id") as $r) {
                    $add($r['branch_id'], 'hawala_cash_out', $cents($r['t']));
                }
            } catch (\Throwable $e2) {
                // Pre-028 database: order-receiver term absent.
            }
        }

        // R-05 unpay legs: original payout stays on its paid
        // day, untick subtracts on the untick day (cash vs
        // non-cash split like PAID receivers above).
        try {
            foreach ($run("SELECT branch_id,
                                  COALESCE(SUM(CASE WHEN payment_method = 'CASH' THEN amount ELSE 0 END),0) AS cash_t,
                                  COALESCE(SUM(CASE WHEN payment_method <> 'CASH' THEN amount ELSE 0 END),0) AS non_cash_t
                            FROM hawala_receiver_unpay_events
                            WHERE original_paid_at >= ? AND original_paid_at < ?
                            GROUP BY branch_id") as $r) {
                $add($r['branch_id'], 'hawala_cash_out', $cents($r['cash_t']));
                $add($r['branch_id'], 'hawala_non_cash_paid_out', $cents($r['non_cash_t']));
            }
            foreach ($run("SELECT branch_id,
                                  COALESCE(SUM(CASE WHEN payment_method = 'CASH' THEN amount ELSE 0 END),0) AS cash_t,
                                  COALESCE(SUM(CASE WHEN payment_method <> 'CASH' THEN amount ELSE 0 END),0) AS non_cash_t
                            FROM hawala_receiver_unpay_events
                            WHERE unpaid_at >= ? AND unpaid_at < ?
                            GROUP BY branch_id") as $r) {
                $add($r['branch_id'], 'hawala_cash_out', -$cents($r['cash_t']));
                $add($r['branch_id'], 'hawala_non_cash_paid_out', -$cents($r['non_cash_t']));
            }
        } catch (\Throwable $e) {
            // Pre-052 database: no unpay events recorded.
        }

        // R-04 Riyal memo legs (ADMIN fields below): sold Rs.
        // and locked profit on txn_date, void reversing on
        // voided_at. Deliberately NOT in net_cash_movement:
        // Riyal sale cash has no drawer path yet (owner decision).
        try {
            foreach ($run("SELECT branch_id,
                                  COALESCE(SUM(rs_amount),0) AS sold_t,
                                  COALESCE(SUM(profit_rs_snapshot),0) AS profit_t
                            FROM riyal_transactions
                            WHERE type = 'SOLD' AND txn_date = ?
                              AND (status = 'ACTIVE' OR voided_at IS NULL
                                   OR DATE(voided_at) > ?)
                            GROUP BY branch_id", [$date, $date]) as $r) {
                $add($r['branch_id'], 'riyal_sold_rs', $cents($r['sold_t']));
                $add($r['branch_id'], 'riyal_profit', $cents($r['profit_t']));
            }
            foreach ($run("SELECT branch_id,
                                  COALESCE(SUM(rs_amount),0) AS sold_t,
                                  COALESCE(SUM(profit_rs_snapshot),0) AS profit_t
                            FROM riyal_transactions
                            WHERE type = 'SOLD' AND status = 'VOID'
                              AND voided_at IS NOT NULL
                              AND voided_at >= ? AND voided_at < ?
                              AND txn_date < ?
                            GROUP BY branch_id", [$date, $dateNext, $date]) as $r) {
                $add($r['branch_id'], 'riyal_sold_rs', -$cents($r['sold_t']));
                $add($r['branch_id'], 'riyal_profit', -$cents($r['profit_t']));
            }
        } catch (\Throwable $e) {
            // Pre-043/049 database: Riyal memo absent (zero).
        }

        // Loading / Unloading (migration 036): ACTIVE mazdoor
        // payments are cash out on payment_date, same drawer term.
        try {
            foreach ($run("SELECT branch_id, COALESCE(SUM(amount),0) AS t
                            FROM loading_fee_payments
                            WHERE payment_date = ?
                              AND (status = 'ACTIVE' OR voided_at IS NULL
                                   OR DATE(voided_at) > ?)
                            GROUP BY branch_id", [$date, $date]) as $r) {
                $add($r['branch_id'], 'loading_fee_cash_out', $cents($r['t']));
            }
            foreach ($run("SELECT branch_id, COALESCE(SUM(amount),0) AS t
                            FROM loading_fee_payments
                            WHERE status = 'VOID' AND voided_at IS NOT NULL
                              AND voided_at >= ? AND voided_at < ?
                              AND payment_date < ?
                            GROUP BY branch_id", [$date, $dateNext, $date]) as $r) {
                $add($r['branch_id'], 'loading_fee_cash_out', -$cents($r['t']));
            }
        } catch (\Throwable $e) {
            // Pre-036 database: loading term simply absent.
        }

        // General Udhaar (migration 038): loan cash out on
        // loan_date, repayment cash in on repay_date, same drawer
        // terms. Neither is sale/expense/profit.
        try {
            // M-04: given/repaid count on their own date even if
            // voided later; the void reverses on voided_at.
            foreach ($run("SELECT branch_id, COALESCE(SUM(amount),0) AS t
                            FROM general_loans
                            WHERE loan_date = ?
                              AND (status <> 'VOID' OR voided_at IS NULL
                                   OR DATE(voided_at) > ?)
                            GROUP BY branch_id", [$date, $date]) as $r) {
                $add($r['branch_id'], 'general_udhaar_cash_out', $cents($r['t']));
            }
            foreach ($run("SELECT branch_id, COALESCE(SUM(amount),0) AS t
                            FROM general_loans
                            WHERE status = 'VOID' AND voided_at IS NOT NULL
                              AND voided_at >= ? AND voided_at < ?
                              AND loan_date < ?
                            GROUP BY branch_id", [$date, $dateNext, $date]) as $r) {
                $add($r['branch_id'], 'general_udhaar_cash_out', -$cents($r['t']));
            }
            foreach ($run("SELECT branch_id, COALESCE(SUM(amount),0) AS t
                            FROM general_loan_repayments
                            WHERE repay_date = ?
                              AND (status = 'ACTIVE' OR voided_at IS NULL
                                   OR DATE(voided_at) > ?)
                            GROUP BY branch_id", [$date, $date]) as $r) {
                $add($r['branch_id'], 'general_udhaar_cash_in', $cents($r['t']));
            }
            foreach ($run("SELECT branch_id, COALESCE(SUM(amount),0) AS t
                            FROM general_loan_repayments
                            WHERE status = 'VOID' AND voided_at IS NOT NULL
                              AND voided_at >= ? AND voided_at < ?
                              AND repay_date < ?
                            GROUP BY branch_id", [$date, $dateNext, $date]) as $r) {
                $add($r['branch_id'], 'general_udhaar_cash_in', -$cents($r['t']));
            }
        } catch (\Throwable $e) {
            // Pre-038 database: udhaar terms simply absent.
        }

        // Opening cash/bank (Stage F): informational opening figure per
        // branch, shown only on its own balance_date; never part of net
        // movement and never repeated on later days.
        try {
            foreach ($run(
                "SELECT branch_id, account_type, amount FROM opening_balances
                 WHERE balance_date = ?",
                [$date]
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
                - ($row['cash_expenses'] - $row['bypass_cash_expenses'])
                - $row['paint_card_cash_out']
                + $row['paint_card_claim_cash_received']
                - $row['hawala_cash_out']
                + $row['hawala_client_cash_received']
                - $row['loading_fee_cash_out']
                - $row['general_udhaar_cash_out']
                + $row['general_udhaar_cash_in'];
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
            if (!$isAdmin) {
                // L-08: General Udhaar is ADMIN-only and supplier
                // payments are ADMIN-only elsewhere, so a cashier's
                // own-branch row must not carry those totals. Null
                // (not 0) so the UI cannot present them as real
                // zeroes. net_cash_movement still includes the cash
                // that actually left/entered the drawer, so drawer
                // reconciliation stays truthful.
                foreach (['supplier_payments_paid', 'supplier_cash_paid',
                          'general_udhaar_cash_out', 'general_udhaar_cash_in',
                          'riyal_sold_rs', 'riyal_profit'] as $adminOnlyField) {
                    $formatted[$adminOnlyField] = null;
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
            // R-23 basis label.
            'basis' => 'EVENT_DATE_CASH_MOVEMENT',
            'basis_note' => 'Daily branch report is event-dated: sales on their sale date at original bill total, returns/voids/payments/expenses on the date recorded. Net cash movement is actual cash in minus cash out that date (checkout cash, khata cash, paint/Wadi/loading/udhaar cash legs); non-cash amounts are shown separately and never enter net cash.',
            'branches' => $out,
            'total' => $totalOut,
            'riyal_basis_note' => $isAdmin
                ? 'riyal_sold_rs / riyal_profit are memo legs (locked sale snapshots, event-dated) and are not part of net_cash_movement: Riyal sale cash is not wired into the drawer until the owner decides the cash path.'
                : null,
        ]);
    }
}
