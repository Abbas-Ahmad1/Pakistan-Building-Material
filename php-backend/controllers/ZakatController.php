<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\DrawerCashHelper;
use App\Core\Idempotency;
use App\Core\Policy;
use App\Core\Request;
use App\Core\Response;
use PDO;

class ZakatController
{
    /**
     * GET /api/zakat/calculate (Shariah Wealth Calculation)
     *
     * Batch 2 (audit item 13): every figure is real and current.
     * The old response used field names the frontend never read
     * (trade_receivables / current_liabilities), so receivables and
     * liabilities always showed 0 and cash/bank stayed at hard-coded
     * frontend defaults. The response now carries clear names
     * (receivables, liabilities, cash, bank) PLUS every legacy name
     * (trade_receivables, receivables_value, current_liabilities,
     * liabilities_value, cash_in_hand, suggested_cash, suggested_bank,
     * nisab_threshold, nisab_silver_pkr, zakat_rate,
     * zakat_rate_percent) with the same values, so old and new
     * frontends both work.
     *
     * Definitions (all branches, ADMIN only):
     * - inventory_value: batch remaining qty x batch unit cost, plus
     *   legacy stock beyond batch cover at product purchase price.
     * - cash: ALL branches, latest shift per cashier per branch —
     *   OPEN shift: live expected drawer cash (same formula as the
     *   Z-report); CLOSED shift: its actual closing cash; a branch
     *   with no shift ever: Stage F opening CASH balance. (Counting
     *   only one latest shift understated cash when several cashiers
     *   or branches held drawers at once.)
     * - bank: opening BANK balances + non-cash money in (customer
     *   payments by Bank Transfer/Card/EasyPaisa/JazzCash/Cheque,
     *   checkout rows included) - non-cash money out (supplier
     *   payments and expenses by those methods, external sales-return
     *   refunds and the external part of sale-void refunds).
     *   REVERSED payments
     *   are excluded (money handed back). M-19: the opening-date
     *   exclusion is PER BRANCH — a flow is excluded only when it
     *   falls before its own branch's opening BANK balance_date
     *   (checkout payments are attributed through their sale, the
     *   same for supplier payments through their purchase), so a
     *   branch opened later is not double-counted by the earliest
     *   branch's date and a branch with no opening BANK balance
     *   counts all its flows. Unattributed (NULL-branch) flows keep
     *   the old guard: excluded before the earliest opening date.
     *   Store Credit and Credit are not bank money and never count.
     * - receivables: customer khata outstanding (> 0) plus supplier
     *   advances (payments AND purchase-return credits beyond
     *   allocations, F-13 — prepaid goods are an asset), paint-card
     *   claims, a negative hawala balance, and General Udhaar
     *   outstanding (H-04, migration 038 — cash lent out is still
     *   the owner's wealth). Breakdown fields are returned too.
     * - liabilities: supplier payables (> 0) plus customer advances
     *   (khata money held beyond allocations — owed back to
     *   customers as goods or refund), hawala client money held,
     *   and the Loading balance payable (H-04, migration 036 —
     *   mazdoor amanat billed on non-void bills, not yet paid out,
     *   is not the owner's wealth).
     * - nisab: 612.36g silver x settings silver_rate_per_gram when
     *   set, else the previous Rs. 260/g benchmark. zakat_rate from
     *   settings when set, else 2.5%.
     * Figures are a starting point: the calculator UI keeps them
     * editable before saving, since only the owner knows cash kept
     * outside the shop.
     */
    public function calculate(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $pdo = Database::getConnection();

        // 1. Inventory value at cost (Stage G batch-based).
        $invCost = (float)$pdo->query("
            SELECT COALESCE(SUM(ib.remaining_quantity * ib.unit_cost), 0)
            FROM inventory_batches ib
            JOIN products p ON p.id = ib.product_id
            WHERE ib.remaining_quantity > 0 AND p.status = 'active'
        ")->fetchColumn();
        $invCost += (float)$pdo->query("
            SELECT COALESCE(SUM(GREATEST(p.current_stock - COALESCE(b.batch_qty, 0), 0)
              * p.purchase_price), 0)
            FROM products p
            LEFT JOIN (
              SELECT product_id, SUM(remaining_quantity) AS batch_qty
              FROM inventory_batches WHERE remaining_quantity > 0
              GROUP BY product_id
            ) b ON b.product_id = p.id
            WHERE p.status = 'active' AND p.current_stock > 0
        ")->fetchColumn();
        $invCost = round($invCost, 2);

        // 2. Cash in hand (per-branch latest shift / opening balance).
        $cash = round(self::cashInHand($pdo), 2);

        // 3. Bank balance (opening + net non-cash flows).
        $bank = round(self::bankBalance($pdo), 2);

        // 4. Receivables: customer khata due + supplier advances.
        // R-25: derived like every branch/all-branch balance
        // (completed bill dues + opening remainders), not the
        // stored outstanding_balance column.
        $customerDue = (float)$pdo->query(
            "SELECT COALESCE((SELECT SUM(due_amount) FROM sales WHERE status = 'COMPLETED'), 0)
                  + COALESCE((SELECT SUM(remaining_amount) FROM customer_opening_receivables), 0)"
        )->fetchColumn();
        $customerDue = round(max(0.0, $customerDue), 2);
        $supplierAdvances = self::supplierAdvanceTotal($pdo);
        // BIZ-13: paint-card claim outstanding and a negative
        // hawala client balance (shop paid receivers from its own
        // cash) are receivables; a positive hawala balance is
        // client money held = liability (below). Previously both
        // modules were invisible to Zakat.
        $paintClaim = self::paintClaimOutstanding($pdo);
        $hawalaBalance = self::hawalaClientBalance($pdo);
        $hawalaReceivable = round(max(0.0, -$hawalaBalance), 2);
        $hawalaHeld = round(max(0.0, $hawalaBalance), 2);
        // H-04: General Udhaar cash has left the drawer but is
        // still owed back — a receivable, like khata.
        $generalUdhaar = self::generalUdhaarOutstanding($pdo);
        $receivables = round(
            $customerDue + $supplierAdvances + $paintClaim + $hawalaReceivable
            + $generalUdhaar, 2);

        // 5. Liabilities: supplier payables + customer advances held.
        // R-25: derived (purchase dues + opening remainders),
        // same definition as dashboard/reports.
        $supplierPayables = (float)$pdo->query(
            "SELECT COALESCE((SELECT SUM(due_amount) FROM purchases), 0)
                  + COALESCE((SELECT SUM(remaining_amount) FROM supplier_opening_payables), 0)"
        )->fetchColumn();
        $supplierPayables = round(max(0.0, $supplierPayables), 2);
        $customerAdvances = self::advanceTotal(
            $pdo, 'customer_payments', 'customer_payment_allocations', 'customer_id'
        );
        // H-04: loading fees billed but not yet paid to the mazdoor
        // are amanat held for him — a liability, not wealth.
        $loadingPayable = self::loadingBalancePayable($pdo);
        $liabilities = round(
            $supplierPayables + $customerAdvances + $hawalaHeld + $loadingPayable, 2);

        // 6. Nisab + rate from settings when configured.
        $settings = [];
        try {
            foreach ($pdo->query(
                "SELECT `key`, `value` FROM settings
                 WHERE `key` IN ('zakat_rate', 'silver_rate_per_gram')"
            )->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $settings[$row['key']] = $row['value'];
            }
        } catch (\Throwable $e) {
            $settings = [];
        }
        $silverRateGram = isset($settings['silver_rate_per_gram'])
            && (float)$settings['silver_rate_per_gram'] > 0
            ? (float)$settings['silver_rate_per_gram'] : 260.00;
        $nisabThreshold = round(612.36 * $silverRateGram, 2);
        $zakatRate = isset($settings['zakat_rate'])
            && (float)$settings['zakat_rate'] > 0
            ? (float)$settings['zakat_rate'] : 2.5;

        // R-04: Riyal held is trade wealth that was invisible to
        // Zakat. Balance at pool cost (received Rs. minus locked
        // sale cost snapshots, migration 049) counts as an asset;
        // lifetime Riyal profit is a memo (its cash is not wired
        // into drawer/bank figures until the owner decides the
        // cash path, so counting profit again here would invent
        // wealth). Pre-043/049 the fields are null and nothing
        // is added.
        $riyal = self::riyalPosition($pdo);
        $riyalAsset = $riyal !== null
            ? round(max(0.0, $riyal['balance_cost_rs']), 2) : 0.0;

        $totalAssets = round(
            $invCost + $cash + $bank + $receivables + $riyalAsset, 2);
        $netZakatable = round(max(0.00, $totalAssets - $liabilities), 2);
        $isNisabMet = ($netZakatable >= $nisabThreshold);
        $zakatDue = $isNisabMet ? round($netZakatable * $zakatRate / 100, 2) : 0.00;

        Response::success([
            // Clear names (frontend consumes these).
            'inventory_value'      => $invCost,
            'cash'                 => $cash,
            'bank'                 => $bank,
            'receivables'          => $receivables,
            'liabilities'          => $liabilities,
            // Breakdown.
            'balances_basis'       => 'DERIVED_BILL_DUES_PLUS_OPENING_REMAINDERS',
            'balances_basis_note'  => 'Customer receivables and supplier payables are derived current balances (bill dues plus opening remainders, all branches), the same definition as dashboard and reports — not the stored customer/supplier balance columns. Loading payable excludes future-dated bills.',
            'customer_receivables' => round($customerDue, 2),
            'supplier_advances'    => round($supplierAdvances, 2),
            'supplier_payables'    => round($supplierPayables, 2),
            'customer_advances'    => round($customerAdvances, 2),
            'paint_card_claim_receivable' => $paintClaim,
            'hawala_receivable'    => $hawalaReceivable,
            'hawala_client_money_held' => $hawalaHeld,
            'hawala_client_balance' => $hawalaBalance,
            'general_udhaar_receivable' => $generalUdhaar,
            'loading_payable'      => $loadingPayable,
            'riyal_balance'        => $riyal['balance_riyal'] ?? null,
            'riyal_balance_cost_rs' => $riyal['balance_cost_rs'] ?? null,
            'riyal_asset_included' => $riyal !== null ? $riyalAsset : null,
            'riyal_profit_total_memo' => $riyal['total_profit'] ?? null,
            'riyal_basis_note'     => $riyal !== null
                ? 'Riyal held counts as an asset at pool cost. Riyal profit is memo only here (included in Profit & Loss); Riyal sale cash is not in the cash/bank figures until the owner decides the cash path, so add cash held outside the drawer manually if it exists.'
                : 'Riyal position not included: migration 043/049 has not run on this server yet.',
            // Totals.
            'total_assets'         => $totalAssets,
            'net_zakatable_wealth' => $netZakatable,
            'nisab_threshold'      => $nisabThreshold,
            'silver_rate_per_gram' => $silverRateGram,
            'is_nisab_met'         => $isNisabMet,
            'zakat_rate'           => $zakatRate,
            'zakat_due_amount'     => $zakatDue,
            // Legacy aliases (same values) for older frontends.
            'cash_in_hand'         => $cash,
            'suggested_cash'       => $cash,
            'bank_balance'         => $bank,
            'suggested_bank'       => $bank,
            'trade_receivables'    => $receivables,
            'receivables_value'    => $receivables,
            'current_liabilities'  => $liabilities,
            'liabilities_value'    => $liabilities,
            'nisab_silver_pkr'     => $nisabThreshold,
            'zakat_rate_percent'   => $zakatRate,
        ]);
    }

    /**
     * Physical cash now: per branch the latest shift decides (OPEN =
     * live expected drawer cash, CLOSED = actual closing cash); a
     * branch that never had a shift falls back to its Stage F
     * opening CASH balance.
     */
    private static function cashInHand(PDO $pdo): float
    {
        $openingCash = [];
        try {
            foreach ($pdo->query(
                "SELECT branch_id, amount FROM opening_balances
                 WHERE account_type = 'CASH'"
            )->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $openingCash[(int)$row['branch_id']] = (float)$row['amount'];
            }
        } catch (\Throwable $e) {
            $openingCash = []; // Pre-011 database.
        }

        $branches = $pdo->query("SELECT id FROM branches")
            ->fetchAll(PDO::FETCH_COLUMN);

        // BIZ-13 canonical drawer metric: physical cash per branch
        // is the sum of its OPEN drawers (live expected cash via
        // DrawerCashHelper — the same formula as the Z-report,
        // paint/hawala terms included). With no open drawer, only
        // the LATEST closed shift of the branch counts: sequential
        // shifts hand the same physical cash over (closing actual
        // becomes the next opening), so counting every cashier's
        // last closed shift double-counted the same drawer.
        $openShifts = $pdo->query(
            "SELECT id, branch_id, opening_balance
             FROM cash_drawer_shifts WHERE status = 'OPEN'"
        )->fetchAll(PDO::FETCH_ASSOC);
        $latestClosed = $pdo->query(
            "SELECT s.branch_id, s.expected_closing_cash, s.actual_closing_cash
             FROM cash_drawer_shifts s
             WHERE s.status = 'CLOSED' AND s.id = (
                 SELECT MAX(s2.id) FROM cash_drawer_shifts s2
                 WHERE s2.branch_id = s.branch_id AND s2.status = 'CLOSED'
             )"
        )->fetchAll(PDO::FETCH_ASSOC);

        $branchesWithShifts = [];
        $total = 0.00;
        $branchesWithOpen = [];
        foreach ($openShifts as $shift) {
            $branchesWithShifts[(int)$shift['branch_id']] = true;
            $branchesWithOpen[(int)$shift['branch_id']] = true;
            $metrics = DrawerCashHelper::metrics($pdo, (int)$shift['id']);
            $total += DrawerCashHelper::expectedCash(
                (float)$shift['opening_balance'], $metrics);
        }
        foreach ($latestClosed as $shift) {
            $branchId = (int)$shift['branch_id'];
            $branchesWithShifts[$branchId] = true;
            if (isset($branchesWithOpen[$branchId])) {
                continue; // Its cash already sits in the open drawer.
            }
            $total += $shift['actual_closing_cash'] !== null
                ? (float)$shift['actual_closing_cash']
                : (float)$shift['expected_closing_cash'];
        }
        foreach ($branches as $branchId) {
            if (!isset($branchesWithShifts[(int)$branchId])) {
                $total += $openingCash[(int)$branchId] ?? 0.00;
            }
        }
        return $total;
    }

    /**
     * Bank balance: opening BANK balances + net non-cash flows.
     *
     * M-19 per-branch exclusion: each flow is dropped only when it
     * predates its OWN branch's opening BANK balance_date (that
     * opening figure already represents it). The old code excluded
     * everything before the single earliest balance_date across all
     * branches, so a branch whose opening balance was recorded later
     * had its pre-opening flows counted on top of its opening figure
     * (double count), while flows of a branch with no opening balance
     * were wrongly dropped. A branch with no opening BANK row now
     * counts all its flows; only unattributed NULL-branch flows keep
     * the earliest-date guard, since no branch opening represents
     * them specifically.
     */
    private static function bankBalance(PDO $pdo): float
    {
        $opening = 0.00;
        $openingAvailable = true;
        try {
            $opening = (float)$pdo->query(
                "SELECT COALESCE(SUM(amount), 0) FROM opening_balances
                 WHERE account_type = 'BANK'"
            )->fetchColumn();
        } catch (\Throwable $e) {
            // Pre-011 database: flows only, no exclusion.
            $openingAvailable = false;
        }

        $methods = "('Bank Transfer', 'Card', 'EasyPaisa/JazzCash', 'Cheque')";

        // Checkout customer_payments carry branch_id NULL (the sale
        // carries the branch); attribute them through the sale so the
        // per-branch exclusion sees the right branch. Same for a
        // supplier payment recorded against a purchase.
        [$inJoin, $inWhere] = self::bankFlowClause(
            $openingAvailable,
            'COALESCE(cp.branch_id, s.branch_id)',
            'DATE(cp.payment_date)'
        );
        $moneyIn = (float)$pdo->query(
            "SELECT COALESCE(SUM(cp.amount), 0) FROM customer_payments cp
             LEFT JOIN sales s ON s.id = cp.sale_id
             {$inJoin}
             WHERE cp.status = 'COMPLETED' AND cp.payment_method IN {$methods}{$inWhere}"
        )->fetchColumn();

        [$outJoin, $outWhere] = self::bankFlowClause(
            $openingAvailable,
            'COALESCE(sp.branch_id, pu.branch_id)',
            'DATE(sp.payment_date)'
        );
        $moneyOut = (float)$pdo->query(
            "SELECT COALESCE(SUM(sp.amount), 0) FROM supplier_payments sp
             LEFT JOIN purchases pu ON pu.id = sp.purchase_id
             {$outJoin}
             WHERE sp.status = 'COMPLETED' AND sp.payment_method IN {$methods}{$outWhere}"
        )->fetchColumn();

        // M-17 signed: VOID bank expenses reverse on voided_at.
        [$expJoin, $expWhere] = self::bankFlowClause(
            $openingAvailable, 'e.branch_id', 'DATE(e.expense_date)'
        );
        $moneyOut += (float)$pdo->query(
            "SELECT COALESCE(SUM(e.amount), 0) FROM expenses e
             {$expJoin}
             WHERE e.payment_method IN {$methods}{$expWhere}"
        )->fetchColumn();
        if (Policy::expensesHaveStatus($pdo)) {
            [$voidExpJoin, $voidExpWhere] = self::bankFlowClause(
                $openingAvailable, 'e.branch_id', 'DATE(e.voided_at)'
            );
            $moneyOut -= (float)$pdo->query(
                "SELECT COALESCE(SUM(e.amount), 0) FROM expenses e
                 {$voidExpJoin}
                 WHERE e.status = 'VOID' AND e.payment_method IN {$methods}{$voidExpWhere}"
            )->fetchColumn();
        }

        // Non-cash refunds leave the bank (major 15): external
        // sales-return refunds (bank/card bills, migration 020) and
        // the external part of sale-void refunds. Cash refunds are
        // already reflected in drawer cash, never here.
        [$retJoin, $retWhere] = self::bankFlowClause(
            $openingAvailable,
            'COALESCE(sr.branch_id, s.branch_id)',
            'DATE(sr.created_at)'
        );
        $moneyOut += (float)$pdo->query(
            "SELECT COALESCE(SUM(sr.external_refund_amount), 0)
             FROM sales_returns sr
             LEFT JOIN sales s ON s.id = sr.sale_id
             {$retJoin}
             WHERE sr.external_refund_amount > 0{$retWhere}"
        )->fetchColumn();

        [$voidJoin, $voidWhere] = self::bankFlowClause(
            $openingAvailable, 's.branch_id', 'DATE(s.voided_at)'
        );
        $moneyOut += (float)$pdo->query(
            "SELECT COALESCE(SUM(s.void_checkout_refund - s.void_cash_refund), 0)
             FROM sales s
             {$voidJoin}
             WHERE s.status = 'VOID'{$voidWhere}"
        )->fetchColumn();

        // BIZ-13: bank-method paint claim settlements and hawala
        // client funds are bank money in (cash ones already sit in
        // drawer cash; adjusted-in-bill is neither). Same per-branch
        // opening exclusion as the other flows.
        try {
            [$paintJoin, $paintWhere] = self::bankFlowClause(
                $openingAvailable, 'st.branch_id', 'st.settlement_date'
            );
            $moneyIn += (float)$pdo->query(
                "SELECT COALESCE(SUM(st.amount), 0)
                 FROM paint_card_claim_settlements st
                 {$paintJoin}
                 WHERE st.status = 'ACTIVE' AND st.method = 'Bank'{$paintWhere}"
            )->fetchColumn();
        } catch (\Throwable $e) {
            // Pre-025/032 database: no paint bank term.
        }
        try {
            [$hawalaJoin, $hawalaWhere] = self::bankFlowClause(
                $openingAvailable, 'hf.branch_id', 'hf.fund_date'
            );
            $moneyIn += (float)$pdo->query(
                "SELECT COALESCE(SUM(hf.amount), 0)
                 FROM hawala_client_funds hf
                 {$hawalaJoin}
                 WHERE hf.status = 'ACTIVE' AND hf.method = 'Bank'{$hawalaWhere}"
            )->fetchColumn();
        } catch (\Throwable $e) {
            // Pre-027/032 database: no hawala bank term.
        }

        return $opening + $moneyIn - $moneyOut;
    }

    /**
     * M-19: JOIN + WHERE fragments applying the per-branch opening
     * BANK exclusion to one bank flow. $branchExpr is the flow's
     * effective branch (already COALESCE'd through a parent sale /
     * purchase where the flow row itself is branch-less) and
     * $dateExpr its flow date; both are fixed internal SQL
     * expressions, never input. A flow counts when its branch has no
     * opening BANK row, or its date is on/after that branch's
     * balance_date (same on-the-date-counts rule as before). An
     * unattributed flow (effective branch NULL) counts only on/after
     * the earliest opening date, preserving the old guard for legacy
     * rows no branch opening specifically represents.
     *
     * @return array{0: string, 1: string} [join, where-and-clause]
     */
    private static function bankFlowClause(
        bool $openingAvailable, string $branchExpr, string $dateExpr
    ): array {
        if (!$openingAvailable) {
            return ['', ''];
        }
        $join = "LEFT JOIN opening_balances ob
                   ON ob.branch_id = {$branchExpr}
                  AND ob.account_type = 'BANK'";
        $where = " AND (
            ({$branchExpr} IS NOT NULL
                AND (ob.id IS NULL OR {$dateExpr} >= ob.balance_date))
            OR ({$branchExpr} IS NULL AND {$dateExpr} >= COALESCE(
                (SELECT MIN(balance_date) FROM opening_balances
                 WHERE account_type = 'BANK'), '0000-01-01'))
            OR ({$branchExpr} IS NULL AND {$dateExpr} IS NULL
                AND NOT EXISTS (SELECT 1 FROM opening_balances
                                WHERE account_type = 'BANK'))
        )";
        return [$join, $where];
    }

    /** Paint-card claim still owed by companies (per supplier, floored). */
    private static function paintClaimOutstanding(PDO $pdo): float
    {
        try {
            $rows = $pdo->query(
                "SELECT r.supplier_id,
                        COALESCE(SUM(r.card_amount), 0) AS paid_out,
                        COALESCE((SELECT SUM(st.amount)
                                  FROM paint_card_claim_settlements st
                                  WHERE st.supplier_id = r.supplier_id
                                    AND st.status = 'ACTIVE'), 0) AS settled
                 FROM paint_card_returns r
                 WHERE r.status = 'ACTIVE'
                 GROUP BY r.supplier_id"
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return 0.0; // Pre-025/032 database.
        }
        $total = 0.0;
        foreach ($rows as $row) {
            $total += max(0.0, (float)$row['paid_out'] - (float)$row['settled']);
        }
        return round($total, 2);
    }

    /**
     * Global single-client hawala balance (BIZ-17): active client
     * funds minus active payouts (direct + PAID order receivers).
     * Positive = client money held by the shop (liability);
     * negative = receivable from the client.
     */
    private static function hawalaClientBalance(PDO $pdo): float
    {
        try {
            $funds = (float)$pdo->query(
                "SELECT COALESCE(SUM(amount), 0) FROM hawala_client_funds
                 WHERE status = 'ACTIVE'"
            )->fetchColumn();
            $paid = (float)$pdo->query(
                "SELECT COALESCE(SUM(amount), 0) FROM hawala_payments
                 WHERE status = 'ACTIVE'"
            )->fetchColumn();
        } catch (\Throwable $e) {
            return 0.0; // Pre-027/032 database.
        }
        try {
            $paid += (float)$pdo->query(
                "SELECT COALESCE(SUM(r.amount), 0)
                 FROM hawala_order_receivers r
                 INNER JOIN hawala_orders o
                   ON o.id = r.order_id AND o.status = 'ACTIVE'
                 WHERE r.status = 'PAID'"
            )->fetchColumn();
        } catch (\Throwable $e) {
            // Pre-028 database: direct payments only.
        }
        return round($funds - $paid, 2);
    }

    /**
     * Riyal position (R-04): ACTIVE balance, pool cost of the
     * balance (received Rs. - locked sale cost snapshots) and
     * lifetime locked profit. Null pre-043/049.
     */
    private static function riyalPosition(PDO $pdo): ?array
    {
        try {
            $ready = (bool)$pdo->query(
                "SHOW COLUMNS FROM riyal_transactions LIKE 'profit_rs_snapshot'"
            )->fetchColumn();
            if (!$ready) {
                return null;
            }
            $row = $pdo->query(
                "SELECT
                    COALESCE(SUM(CASE WHEN type = 'RECEIVED'
                        THEN riyal_amount ELSE -riyal_amount END), 0) AS balance_riyal,
                    COALESCE(SUM(CASE WHEN type = 'RECEIVED'
                        THEN rs_amount ELSE -COALESCE(cost_rs_snapshot, 0) END), 0) AS balance_cost_rs,
                    COALESCE(SUM(CASE WHEN type = 'SOLD'
                        THEN COALESCE(profit_rs_snapshot, 0) ELSE 0 END), 0) AS total_profit
                 FROM riyal_transactions WHERE status = 'ACTIVE'"
            )->fetch(PDO::FETCH_ASSOC) ?: [];
            return [
                'balance_riyal' => round((float)($row['balance_riyal'] ?? 0), 2),
                'balance_cost_rs' => round((float)($row['balance_cost_rs'] ?? 0), 2),
                'total_profit' => round((float)($row['total_profit'] ?? 0), 2),
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * H-04: General Udhaar outstanding (migration 038): non-void
     * loans minus ACTIVE repayments on them, floored at zero —
     * the same balance_receivable GeneralUdhaarController reports.
     */
    private static function generalUdhaarOutstanding(PDO $pdo): float
    {
        try {
            $given = (float)$pdo->query(
                "SELECT COALESCE(SUM(amount), 0) FROM general_loans
                 WHERE status <> 'VOID'"
            )->fetchColumn();
            $repaid = (float)$pdo->query(
                "SELECT COALESCE(SUM(r.amount), 0)
                 FROM general_loan_repayments r
                 INNER JOIN general_loans l ON l.id = r.loan_id
                   AND l.status <> 'VOID'
                 WHERE r.status = 'ACTIVE'"
            )->fetchColumn();
        } catch (\Throwable $e) {
            return 0.0; // Pre-038 database.
        }
        return round(max(0.0, $given - $repaid), 2);
    }

    /**
     * H-04: Loading balance payable (migration 036), billed-fee
     * basis (owner decision 2026-12-31): fees on non-void bills
     * minus ACTIVE mazdoor payments, floored at zero — exactly
     * LoadingFeesController::totals, never negative wealth.
     */
    private static function loadingBalancePayable(PDO $pdo): float
    {
        try {
            // R-20: capped at today, exactly like
            // LoadingFeesController::totals — a future-dated
            // bill's fee is not a liability yet.
            $billed = (float)$pdo->query(
                "SELECT COALESCE(SUM(COALESCE(loading_fee, 0)), 0)
                 FROM sales WHERE status <> 'VOID'
                   AND DATE(sale_date) <= CURDATE()"
            )->fetchColumn();
        } catch (\Throwable $e) {
            return 0.0;
        }
        $paid = 0.0;
        try {
            $paid = (float)$pdo->query(
                "SELECT COALESCE(SUM(amount), 0) FROM loading_fee_payments
                 WHERE status = 'ACTIVE' AND payment_date <= CURDATE()"
            )->fetchColumn();
        } catch (\Throwable $e) {
            // Pre-036 database: no mazdoor payments recorded.
        }
        return round(max(0.0, $billed - $paid), 2);
    }

    /**
     * Total advance held with / by one side: per (party, branch),
     * COMPLETED branch-tracked payments minus net allocations,
     * counting only positive remainders. Table/column names are
     * fixed internal identifiers, never input.
     */
    private static function advanceTotal(
        PDO $pdo, string $paymentsTable, string $allocationsTable, string $partyColumn
    ): float {
        $rows = $pdo->query("
            SELECT p.{$partyColumn} AS party_id, p.branch_id,
                   SUM(p.amount) AS paid,
                   COALESCE((
                       SELECT SUM(CASE WHEN a.entry_type = 'REVERSAL'
                                       THEN -a.amount ELSE a.amount END)
                       FROM {$allocationsTable} a
                       WHERE a.{$partyColumn} = p.{$partyColumn}
                         AND a.branch_id = p.branch_id
                   ), 0) AS allocated
            FROM {$paymentsTable} p
            WHERE p.branch_id IS NOT NULL AND p.status = 'COMPLETED'
            GROUP BY p.{$partyColumn}, p.branch_id
        ")->fetchAll(PDO::FETCH_ASSOC);

        $total = 0.00;
        foreach ($rows as $row) {
            $remainder = (float)$row['paid'] - (float)$row['allocated'];
            if ($remainder > 0.005) {
                $total += $remainder;
            }
        }
        return round($total, 2);
    }

    /**
     * Supplier advance (F-13): advance sources are COMPLETED
     * supplier payments AND purchase-return credits
     * (purchase_returns.total_amount), exactly as
     * SupplierPaymentService::advanceAvailableCents defines it.
     * Counting payments only understated receivables whenever goods
     * went back to a supplier beyond the bill's due. Per
     * (supplier, branch), sources minus net allocations, positive
     * remainders only.
     */
    private static function supplierAdvanceTotal(PDO $pdo): float
    {
        try {
            $rows = $pdo->query("
                SELECT src.party_id, src.branch_id,
                       SUM(src.source_amount) AS sources,
                       COALESCE(alloc.allocated, 0) AS allocated
                FROM (
                    SELECT supplier_id AS party_id, branch_id, amount AS source_amount
                    FROM supplier_payments
                    WHERE branch_id IS NOT NULL AND status = 'COMPLETED'
                    UNION ALL
                    SELECT supplier_id AS party_id, branch_id, total_amount AS source_amount
                    FROM purchase_returns
                    WHERE status = 'COMPLETED'
                ) src
                LEFT JOIN (
                    SELECT supplier_id, branch_id,
                           SUM(CASE WHEN entry_type = 'REVERSAL'
                                    THEN -amount ELSE amount END) AS allocated
                    FROM supplier_payment_allocations
                    GROUP BY supplier_id, branch_id
                ) alloc ON alloc.supplier_id = src.party_id
                       AND alloc.branch_id = src.branch_id
                GROUP BY src.party_id, src.branch_id, alloc.allocated
            ")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            // Pre-purchase-returns database: payments only.
            return self::advanceTotal(
                $pdo, 'supplier_payments', 'supplier_payment_allocations', 'supplier_id'
            );
        }
        $total = 0.00;
        foreach ($rows as $row) {
            $remainder = (float)$row['sources'] - (float)$row['allocated'];
            if ($remainder > 0.005) {
                $total += $remainder;
            }
        }
        return round($total, 2);
    }

    /**
     * GET /api/zakat/records or /api/zakat/history
     */
    public function history(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $pdo = Database::getConnection();

        $stmt = $pdo->query("
            SELECT * FROM zakat_records
            ORDER BY created_at DESC, id DESC
            LIMIT 200
        ");
        $records = $stmt->fetchAll(PDO::FETCH_ASSOC);

        Response::success($records);
    }

    /**
     * POST /api/zakat/save
     */
    public function save(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        // BE-02/BE-14: honour (and require) the Idempotency-Key the
        // zakat screen already sends; a retry replays the saved
        // assessment instead of storing a duplicate record.
        $idempotencyKey = Idempotency::requireKey($request, 'save a zakat assessment');
        $idempotencyHash = Idempotency::requestHash(
            ['scope' => 'zakat_save', 'user_id' => (int)$session['userId']],
            $request->body()
        );
        $record = Idempotency::findRecord(
            Database::getConnection(), 'zakat_save', $idempotencyKey, $idempotencyHash
        );
        if ($record !== null) {
            Idempotency::replayRecord($record, 'Zakat assessment already saved. Returning the original record.');
        }

        $fiscalYear = substr(trim((string)($request->body('fiscal_year') ?: date('Y'))), 0, 50);
        $invVal = (float)($request->body('inventory_value') ?? 0);
        $cashVal = (float)($request->body('cash_balance') ?? $request->body('cash_value') ?? 0);
        $bankVal = (float)($request->body('bank_balance') ?? 0);
        $receivables = (float)($request->body('receivables_value') ?? $request->body('receivables') ?? 0);
        $liabilities = (float)($request->body('liabilities_value') ?? $request->body('liabilities') ?? 0);
        $notes = trim((string)$request->body('notes', ''));

        // Server-side validation + recalculation (FE-10): component
        // figures stay owner-editable, but negatives are rejected
        // and net wealth / zakat are always recomputed here — a
        // client-sent net or zakat amount that disagrees with the
        // components is never stored. Below nisab (same silver-rate
        // rule as calculate()) zakat is 0.
        foreach ([$invVal, $cashVal, $bankVal, $receivables, $liabilities] as $component) {
            if (!is_finite($component) || $component < 0) {
                Response::error('Zakat figures cannot be negative.', 422);
                return;
            }
        }
        $zakatRate = (float)($request->body('zakat_rate') ?? 2.50);
        if (!is_finite($zakatRate) || $zakatRate <= 0 || $zakatRate > 100) {
            Response::error('Zakat rate must be greater than 0 and at most 100%.', 422);
            return;
        }
        $invVal = round($invVal, 2);
        $cashVal = round($cashVal, 2);
        $bankVal = round($bankVal, 2);
        $receivables = round($receivables, 2);
        $liabilities = round($liabilities, 2);
        $totalAssets = round($invVal + $cashVal + $bankVal + $receivables, 2);
        $netWealth = round(max(0.00, $totalAssets - $liabilities), 2);

        $pdo = Database::getConnection();
        $silverRateGram = 260.00;
        try {
            $silverStmt = $pdo->query(
                "SELECT `value` FROM settings WHERE `key` = 'silver_rate_per_gram' LIMIT 1"
            );
            $silverValue = $silverStmt ? (float)$silverStmt->fetchColumn() : 0.0;
            if ($silverValue > 0) {
                $silverRateGram = $silverValue;
            }
        } catch (\Throwable $e) {
            // Settings unavailable: default benchmark, as calculate().
        }
        $nisabThreshold = round(612.36 * $silverRateGram, 2);
        $zakatAmount = $netWealth >= $nisabThreshold
            ? round($netWealth * ($zakatRate / 100.0), 2) : 0.00;
        Database::beginTransaction();
        try {
            $idempotencyRecordId = Idempotency::claim(
                $pdo, 'zakat_save', $idempotencyKey, $idempotencyHash, (int)$session['userId']
            );
        $stmt = $pdo->prepare("
            INSERT INTO zakat_records (
                fiscal_year, cash_balance, bank_balance, inventory_value,
                receivables_value, liabilities_value, net_zakatable_amount,
                zakat_rate, calculated_zakat, notes
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $fiscalYear, $cashVal, $bankVal, $invVal,
            $receivables, $liabilities, $netWealth,
            $zakatRate, $zakatAmount, $notes ?: null
        ]);
        $id = (int)$pdo->lastInsertId();

        Auth::logAudit($session['userId'], 'SAVE_ZAKAT_RECORD', 'Zakat', $id, "Saved zakat assessment: Rs. " . number_format($zakatAmount, 2), $request->getClientIp());

        $resultPayload = [
            'id'                   => $id,
            'net_zakatable_amount' => $netWealth,
            'calculated_zakat'     => $zakatAmount,
            'zakat_amount'         => $zakatAmount,
        ];
        Idempotency::complete($pdo, $idempotencyRecordId, 'zakat_record', $id, $resultPayload);
        Database::commit();
        $resultPayload['idempotent_replay'] = false;
        Response::success($resultPayload, 'Zakat assessment saved successfully', 201);
        } catch (\Throwable $e) {
            Database::rollBack();
            if (Idempotency::isUniqueViolation($e)) {
                $record = Idempotency::findRecord($pdo, 'zakat_save', $idempotencyKey, $idempotencyHash);
                if ($record !== null) {
                    Idempotency::replayRecord($record, 'Zakat assessment already saved. Returning the original record.');
                }
            }
            error_log('Failed to save zakat assessment: ' . $e->getMessage());
            Response::error('Unable to save zakat assessment. Please try again.', 500);
        }
    }

    /**
     * DELETE /api/zakat/records/{id}
     */
    public function destroy(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);

        $pdo = Database::getConnection();
        Database::beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'SELECT fiscal_year, calculated_zakat FROM zakat_records WHERE id = ? FOR UPDATE'
            );
            $stmt->execute([$id]);
            $record = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$record) {
                Database::rollBack();
                Response::error('Zakat record not found.', 404);
                return;
            }
            $pdo->prepare("DELETE FROM zakat_records WHERE id = ?")->execute([$id]);
            $pdo->prepare(
                'INSERT INTO audit_logs (user_id, action, module, record_id, details, ip_address)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([
                (int)$session['userId'], 'DELETE_ZAKAT_RECORD', 'Zakat', $id,
                "Deleted zakat record ID: {$id} ({$record['fiscal_year']}, Rs. "
                    . number_format((float)$record['calculated_zakat'], 2) . ')',
                substr($request->getClientIp(), 0, 45),
            ]);
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            error_log('Failed to delete zakat record: ' . $e->getMessage());
            Response::error('Unable to delete zakat record. Please try again.', 500);
            return;
        }

        Response::success(null, 'Zakat record deleted successfully');
    }
}
