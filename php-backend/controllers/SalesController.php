<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\CustomerPaymentException;
use App\Core\CustomerPaymentService;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Idempotency;
use App\Core\InputValidation;
use App\Core\InvoiceHelper;
use App\Core\Policy;
use App\Core\Quantity;
use App\Core\InventoryBatchHelper;
use App\Core\PhoneNumber;
use App\Core\SearchHelper;
use PDO;

class SalesController
{
    /**
     * F-05: keep products.weighted_avg_cost maintained after stock
     * movements (purchases already did; sales/returns/voids did not,
     * so WAC went stale as cheap/expensive batches left or came
     * back). FIFO: derive from remaining batches, valuing legacy
     * stock beyond batch cover at purchase_price (same fallback as
     * inventory valuation). AVCO/WEIGHTED_AVERAGE: a sale leaves the
     * moving average unchanged by definition, so only an inward
     * restore blends (caller passes the pre-restore global stock and
     * the restored qty/value). No stock left: keep the last WAC so
     * the next inward blends against a sane figure.
     */
    private static function refreshWeightedAvgCost(
        PDO $pdo, int $productId,
        ?float $avcoStockBefore = null, float $avcoInQty = 0.0, float $avcoInValue = 0.0
    ): void {
        $methodStmt = $pdo->query(
            "SELECT `value` FROM settings WHERE `key` = 'inventory_costing_method' LIMIT 1"
        );
        $method = strtoupper(trim((string)($methodStmt ? $methodStmt->fetchColumn() : 'FIFO')));
        $isAvco = in_array($method, ['WEIGHTED_AVERAGE', 'AVCO'], true);

        $prodStmt = $pdo->prepare(
            'SELECT current_stock, purchase_price, weighted_avg_cost FROM products WHERE id = ?'
        );
        $prodStmt->execute([$productId]);
        $prod = $prodStmt->fetch(PDO::FETCH_ASSOC);
        if (!$prod) {
            return;
        }
        // M-21: WAC derives from positive batch layers only, so a
        // negative-stock branch never distorts the average (global
        // current_stock is not the denominator). Legacy stock with
        // no batch cover keeps the purchase-price fallback.
        $batchWac = InventoryBatchHelper::batchWeightedAvgCost($pdo, $productId);
        if ($batchWac !== null) {
            $newWac = $batchWac;
        } elseif ((float)$prod['current_stock'] > 0.001) {
            $newWac = round((float)$prod['purchase_price'], 4);
        } else {
            return; // No stock left: keep last WAC.
        }
        if ($newWac >= 0) {
            $pdo->prepare('UPDATE products SET weighted_avg_cost = ? WHERE id = ?')
                ->execute([$newWac, $productId]);
        }
    }

    /**
     * GET /api/sales
     */
    public function index(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';

        $search = trim((string)$request->query('search', ''));
        $paymentStatus = $request->query('payment_status');
        $saleStatus = $request->query('status');
        $paymentMethod = $request->query('payment_method');
        $dateFrom = $request->query('date_from');
        $dateTo = $request->query('date_to');
        $customerId = $request->query('customer_id');
        // B-07: strict branch_id ('1abc' used to filter branch 1);
        // 'all' keeps the ADMIN unfiltered list.
        [$branchOk, $branchId] = InputValidation::branchId($request->query('branch_id'), true);
        if (!$branchOk) {
            Response::error('branch_id must be a valid branch number or all.', 422);
            return;
        }
        $limit = max(1, min(1000, (int)($request->query('limit', 100))));
        $offset = max(0, (int)($request->query('offset', 0)));

        $pdo = Database::getConnection();

        $query = "
            SELECT 
                s.id,
                s.invoice_number,
                s.customer_id,
                c.name as customer_name,
                c.phone as customer_phone,
                s.sale_date,
                s.subtotal,
                s.tax_amount,
                s.discount_amount,
                s.grand_total,
                COALESCE(s.original_grand_total, s.grand_total) as original_grand_total,
                COALESCE(s.net_total, s.grand_total) as net_total,
                COALESCE(s.returned_amount, 0.00) as returned_amount,
                s.paid_amount,
                s.tendered_amount,
                s.change_amount,
                s.due_amount,
                s.payment_method,
                s.payment_status,
                s.cashier_id,
                u.name as cashier_name,
                s.branch_id,
                b.name as branch_name,
                b.address as branch_address,
                b.phone as branch_phone,
                s.shift_id,
                s.delivery_status,
                s.loading_fee,
                s.status,
                s.voided_at,
                s.voided_by,
                s.void_reason,
                s.void_shift_id,
                s.void_checkout_refund,
                s.void_cash_refund,
                s.void_advance_restored,
                s.void_due_cancelled,
                s.void_refund_reference,
                " . ($isAdmin ? "s.cogs_total, (s.gross_profit - COALESCE(s.loading_fee, 0)) as gross_profit," : "0.00 as cogs_total, 0.00 as gross_profit,") . "
                s.created_at,
                (SELECT COUNT(*) FROM sale_items WHERE sale_id = s.id) as items_count
            FROM sales s
            LEFT JOIN customers c ON s.customer_id = c.id
            LEFT JOIN users u ON s.cashier_id = u.id
            LEFT JOIN branches b ON s.branch_id = b.id
        ";

        // One WHERE for list AND summary KPI (re-audit major 14): the
        // totals must describe the filtered set the user is looking
        // at, not every sale ever recorded.
        $where = " WHERE 1=1";
        $bindings = [];

        if ($search !== '') {
            $where .= ' AND (' . SearchHelper::clause('s.invoice_number', ':search_1') . ' OR ' . SearchHelper::clause('c.name', ':search_2') . ' OR ' . SearchHelper::clause('c.phone', ':search_3') . ')';
            $bindings[':search_1'] = SearchHelper::contains($search);
            $bindings[':search_2'] = SearchHelper::contains($search);
            $bindings[':search_3'] = SearchHelper::contains($search);
        }

        if ($paymentStatus && $paymentStatus !== 'all') {
            $where .= " AND s.payment_status = :status";
            $bindings[':status'] = $paymentStatus;
        }

        if ($saleStatus && $saleStatus !== 'all') {
            $where .= " AND s.status = :sale_status";
            $bindings[':sale_status'] = strtoupper((string)$saleStatus);
        }

        if ($paymentMethod && $paymentMethod !== 'all') {
            $where .= " AND s.payment_method = :method";
            $bindings[':method'] = $paymentMethod;
        }

        if ($customerId) {
            $where .= " AND s.customer_id = :cust_id";
            $bindings[':cust_id'] = (int)$customerId;
        }

        if (!$isAdmin) {
            // Cashiers only ever see their session branch.
            $where .= " AND s.branch_id = :branch_id";
            $bindings[':branch_id'] = (int)$session['branchId'];
        } elseif ($branchId !== null) {
            $where .= " AND s.branch_id = :branch_id";
            $bindings[':branch_id'] = $branchId;
        }

        if ($dateFrom) {
            $where .= " AND DATE(s.sale_date) >= :date_from";
            $bindings[':date_from'] = $dateFrom;
        }

        if ($dateTo) {
            $where .= " AND DATE(s.sale_date) <= :date_to";
            $bindings[':date_to'] = $dateTo;
        }

        $query .= $where . " ORDER BY s.sale_date DESC, s.id DESC LIMIT :limit OFFSET :offset";

        $stmt = $pdo->prepare($query);
        foreach ($bindings as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $sales = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Normalize numeric fields
        foreach ($sales as &$s) {
            $s['id'] = (int)$s['id'];
            $s['customer_id'] = (int)$s['customer_id'];
            $s['cashier_id'] = (int)$s['cashier_id'];
            $s['branch_id'] = (int)$s['branch_id'];
            $s['subtotal'] = (float)$s['subtotal'];
            $s['tax_amount'] = (float)$s['tax_amount'];
            $s['discount_amount'] = (float)$s['discount_amount'];
            $s['grand_total'] = (float)$s['grand_total'];
            $s['original_grand_total'] = (float)$s['original_grand_total'];
            $s['net_total'] = (float)$s['net_total'];
            $s['returned_amount'] = (float)$s['returned_amount'];
            $s['paid_amount'] = (float)$s['paid_amount'];
            $s['tendered_amount'] = (float)($s['tendered_amount'] ?? 0);
            $s['change_amount'] = (float)($s['change_amount'] ?? 0);
            $s['due_amount'] = (float)$s['due_amount'];
            $s['loading_fee'] = (float)$s['loading_fee'];
            $s['voided_by'] = $s['voided_by'] !== null ? (int)$s['voided_by'] : null;
            $s['void_shift_id'] = $s['void_shift_id'] !== null ? (int)$s['void_shift_id'] : null;
            $s['void_checkout_refund'] = (float)$s['void_checkout_refund'];
            $s['void_cash_refund'] = (float)$s['void_cash_refund'];
            $s['void_advance_restored'] = (float)$s['void_advance_restored'];
            $s['void_due_cancelled'] = (float)$s['void_due_cancelled'];
            $s['cogs_total'] = (float)$s['cogs_total'];
            $s['gross_profit'] = (float)$s['gross_profit'];
            $s['items_count'] = (int)$s['items_count'];
        }

        // Summary KPI totals for the SAME filtered set as the list
        // (major 14). VOID sales stay out of the money totals unless
        // the user explicitly filtered status=VOID.
        $summaryStmt = $pdo->prepare("
            SELECT
                COUNT(*) as total_invoices,
                COALESCE(SUM(COALESCE(s.net_total, s.grand_total) - COALESCE(s.loading_fee, 0)), 0) as total_sales,
                COALESCE(SUM(s.paid_amount), 0) as total_paid,
                COALESCE(SUM(s.due_amount), 0) as total_due,
                COALESCE(SUM(s.returned_amount), 0) as total_returned,
                " . ($isAdmin ? "COALESCE(SUM(s.gross_profit - COALESCE(s.loading_fee, 0)), 0) as total_profit" : "0 as total_profit") . "
            FROM sales s
            LEFT JOIN customers c ON s.customer_id = c.id
            " . $where . (($saleStatus && $saleStatus !== 'all') ? "" : " AND s.status <> 'VOID'") . "
        ");
        $summaryStmt->execute($bindings);
        $summary = $summaryStmt->fetch(PDO::FETCH_ASSOC);

        // Pagination `total`: filtered list count (VOID rows included,
        // as in the list) — summary.total_invoices excludes VOID and
        // must not be used as the page total.
        $countStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM sales s
             LEFT JOIN customers c ON s.customer_id = c.id" . $where
        );
        $countStmt->execute($bindings);
        $total = (int)$countStmt->fetchColumn();

        Response::success($sales, '', 200, [
            'summary' => $summary,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
        ]);
    }

    /**
     * GET /api/sales/{id}
     */
    public function show(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';
        $id = (int)($params['id'] ?? 0);

        $pdo = Database::getConnection();

        $stmt = $pdo->prepare("
            SELECT 
                s.*,
                c.name as customer_name,
                c.phone as customer_phone,
                c.address as customer_address,
                c.outstanding_balance as customer_current_balance,
                c.is_walk_in,
                u.name as cashier_name,
                vu.name as voided_by_name,
                b.name as branch_name,
                b.address as branch_address,
                b.phone as branch_phone
            FROM sales s
            LEFT JOIN customers c ON s.customer_id = c.id
            LEFT JOIN users u ON s.cashier_id = u.id
            LEFT JOIN users vu ON s.voided_by = vu.id
            LEFT JOIN branches b ON s.branch_id = b.id
            WHERE s.id = ?
        ");
        $stmt->execute([$id]);
        $sale = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$sale) {
            Response::error('Sale invoice not found.', 404);
            return;
        }
        // s.* must not leak the idempotency key/hash to any client:
        // knowing another sale's key would let it be replayed/probed.
        unset($sale['idempotency_key'], $sale['idempotency_request_hash']);

        if (!$isAdmin && (int)($sale['branch_id'] ?? 0) !== (int)$session['branchId']) {
            Response::error('Sale invoice not found.', 404);
            return;
        }

        if (!$isAdmin) {
            $sale['cogs_total'] = 0.00;
            $sale['gross_profit'] = 0.00;
            // BE-04: customer_current_balance is the customer's GLOBAL
            // khata balance (all branches). A cashier only sees this
            // branch's derived balance (branch sale dues + branch
            // opening receivables, the CustomersController branchMoney
            // rule), never other branches' debt.
            $branchBalanceStmt = $pdo->prepare(
                "SELECT
                   (SELECT COALESCE(SUM(due_amount), 0) FROM sales
                     WHERE customer_id = ? AND branch_id = ? AND status = 'COMPLETED')
                 + (SELECT COALESCE(SUM(remaining_amount), 0) FROM customer_opening_receivables
                     WHERE customer_id = ? AND branch_id = ?)"
            );
            $branchBalanceStmt->execute([
                (int)($sale['customer_id'] ?? 0), (int)$session['branchId'],
                (int)($sale['customer_id'] ?? 0), (int)$session['branchId'],
            ]);
            $sale['customer_current_balance'] = (float)$branchBalanceStmt->fetchColumn();
            $sale['customer_balance_scope'] = 'BRANCH';
            // Customer email/address are ADMIN-only (name + phone
            // stay for khata); invoice view must not leak address.
            $sale['customer_address'] = null;
            if (array_key_exists('customer_email', $sale)) {
                $sale['customer_email'] = null;
            }
        }
        foreach (['subtotal','tax_amount','discount_amount','grand_total','paid_amount','tendered_amount','change_amount','due_amount','loading_fee','customer_current_balance','void_checkout_refund','void_cash_refund','void_advance_restored','void_due_cancelled'] as $moneyField) {
            $sale[$moneyField] = (float)($sale[$moneyField] ?? 0);
        }
        $sale['is_walk_in'] = (int)($sale['is_walk_in'] ?? 0);
        $sale['voided_by'] = ($sale['voided_by'] ?? null) !== null ? (int)$sale['voided_by'] : null;
        $sale['void_shift_id'] = ($sale['void_shift_id'] ?? null) !== null ? (int)$sale['void_shift_id'] : null;
        // Receipt identity always comes from settings, never hard-coded UI.
        // Batch 2 (audit item 26): a cashier gets the same masked
        // settings subset as GET /api/settings, never the full table.
        $settingsRows = $pdo->query("SELECT `key`, `value` FROM settings")->fetchAll(PDO::FETCH_ASSOC);
        $sale['settings'] = [];
        $allowedSettings = ['store_name','currency','invoice_prefix','tax_rate','default_discount','invoice_footer','address','phone','phone_primary','phone_secondary','allow_negative_stock'];
        foreach ($settingsRows as $row) {
            if (!$isAdmin && !in_array($row['key'], $allowedSettings, true)) {
                continue;
            }
            $sale['settings'][$row['key']] = $row['value'];
        }

        // Fetch items
        $itemsStmt = $pdo->prepare("
            SELECT 
                si.*,
                p.name as product_name,
                p.sku,
                p.barcode,
                p.unit
            FROM sale_items si
            LEFT JOIN products p ON si.product_id = p.id
            WHERE si.sale_id = ?
            ORDER BY si.id ASC
        ");
        $itemsStmt->execute([$id]);
        $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($items as &$item) {
            $item['id'] = (int)$item['id'];
            $item['product_id'] = (int)$item['product_id'];
            $item['quantity'] = (float)$item['quantity'];
            $item['unit_price'] = (float)$item['unit_price'];
            $item['unit_cost'] = $isAdmin ? (float)$item['unit_cost'] : 0.00;
            $item['discount'] = (float)$item['discount'];
            $item['order_discount_allocated'] = (float)($item['order_discount_allocated'] ?? 0);
            $item['line_total'] = (float)$item['line_total'];
            $item['line_profit'] = $isAdmin ? (float)$item['line_profit'] : 0.00;
            $item['returned_quantity'] = (float)$item['returned_quantity'];
            $item['remaining_quantity'] = $item['remaining_quantity'] !== null ? (float)$item['remaining_quantity'] : 0.00;
            $item['delivered_quantity'] = $item['delivered_quantity'] !== null ? (float)$item['delivered_quantity'] : 0.00;
        }
        $sale['items'] = $items;
        // Loading fee is mazdoor amanat, not shop profit: stored
        // gross_profit includes it (grand_total - cogs), so the
        // presented gross_profit subtracts it and equals
        // SUM(line_profit) on current sales. loading_fee_income is
        // kept as a field name for compatibility; it is the fee
        // held for the mazdoor, not income.
        $sale['loading_fee_income'] = (float)($sale['loading_fee'] ?? 0);
        if ($isAdmin) {
            $sale['gross_profit'] = round(
                (float)($sale['gross_profit'] ?? 0) - $sale['loading_fee_income'], 2);
        }
        $sale['line_profit_total'] = $isAdmin
            ? round(array_sum(array_column($items, 'line_profit')), 2) : 0.00;
        $sale['line_profit_includes_order_discount'] = array_sum(
            array_column($items, 'order_discount_allocated')) > 0.005
            || (float)($sale['discount_amount'] ?? 0) <= 0.005;

        // Fetch returns history
        $returnsStmt = $pdo->prepare("
            SELECT 
                sr.*,
                u.name as processed_by_name
            FROM sales_returns sr
            LEFT JOIN users u ON sr.processed_by = u.id
            WHERE sr.sale_id = ?
            ORDER BY sr.id DESC
            LIMIT 100
        ");
        $returnsStmt->execute([$id]);
        $returns = $returnsStmt->fetchAll(PDO::FETCH_ASSOC);

        // OPS-04: one IN query for all return items (was N+1).
        $itemsByReturn = [];
        if ($returns !== []) {
            $returnIds = array_map(static fn($r) => (int)$r['id'], $returns);
            $placeholders = implode(',', array_fill(0, count($returnIds), '?'));
            $retItemsStmt = $pdo->prepare("
                SELECT sri.*, p.name as product_name, p.unit
                FROM sales_return_items sri
                LEFT JOIN products p ON sri.product_id = p.id
                WHERE sri.return_id IN ({$placeholders})
                ORDER BY sri.return_id ASC, sri.id ASC
            ");
            $retItemsStmt->execute($returnIds);
            foreach ($retItemsStmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
                $itemsByReturn[(int)$item['return_id']][] = $item;
            }
        }
        foreach ($returns as &$ret) {
            $ret['items'] = $itemsByReturn[(int)$ret['id']] ?? [];
        }
        $sale['returns'] = $returns;

        // Fetch delivery logs
        $delStmt = $pdo->prepare("
            SELECT dl.*, p.name as product_name, u.name as recorder_name
            FROM sale_delivery_logs dl
            LEFT JOIN sale_items si ON dl.sale_item_id = si.id
            LEFT JOIN products p ON si.product_id = p.id
            LEFT JOIN users u ON dl.recorded_by = u.id
            WHERE dl.sale_id = ?
            ORDER BY dl.id DESC
            LIMIT 200
        ");
        $delStmt->execute([$id]);
        $sale['delivery_logs'] = $delStmt->fetchAll(PDO::FETCH_ASSOC);

        Response::success($sale);
    }

    /**
     * POST /api/sales (COMPLETE ATOMIC FINANCIAL POS TRANSACTION)
     */
    public function store(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $userId = $session['userId'];
        // Sale branch is always the session branch. A conflicting body
        // branch_id is rejected rather than silently honoured.
        $branchId = (int)$session['branchId'];
        // B-07: strict branch_id (an array used to cast to branch 1).
        [$branchOk, $requestedBranchId] = InputValidation::branchId($request->body('branch_id'));
        if (!$branchOk) {
            Response::error('branch_id must be a valid branch number.', 422);
            return;
        }
        if ($requestedBranchId !== null && $requestedBranchId !== $branchId) {
            Response::error('Sale branch must match your active branch. Switch branch first (ADMIN only).', 422);
            return;
        }

        $items = $request->body('items', []);
        if (empty($items) || !is_array($items)) {
            Response::error('Sale must contain at least one item.', 422);
            return;
        }

        // Client-sent subtotal and tax_amount are ignored: totals are
        // recalculated on the server from database product prices, and
        // prices are tax-included (Stage C). tax_amount stored on the
        // sale is only the included-tax portion for the receipt breakdown.
        $discountAmount = round((float)$request->body('discount_amount', 0), 2);
        $loadingFee = round((float)$request->body('loading_fee', 0), 2);
        $paidAmount = round((float)$request->body('paid_amount', 0), 2);
        $tenderedRaw = $request->body('tendered_amount');
        $tenderedAmount = $tenderedRaw === null ? null : round((float)$tenderedRaw, 2);
        // Payment method validation (Batch 2, audit item 27): only
        // known methods, stored canonically. An unknown value like
        // "cashh" used to pass through untouched and bypass the
        // cash-shift rule; it is now a 422. Aliases match the khata
        // payment services; Credit/Khata canonicalizes to Credit.
        $methodKey = strtolower(trim((string)$request->body('payment_method', 'Cash')));
        $knownMethods = [
            'cash' => 'Cash',
            'card' => 'Card',
            'bank' => 'Bank Transfer',
            'bank transfer' => 'Bank Transfer',
            'bank_transfer' => 'Bank Transfer',
            'bank-transfer' => 'Bank Transfer',
            'cheque' => 'Cheque',
            'check' => 'Cheque',
            'easypaisa' => 'EasyPaisa/JazzCash',
            'jazzcash' => 'EasyPaisa/JazzCash',
            'easypaisa/jazzcash' => 'EasyPaisa/JazzCash',
            'easypaisa / jazzcash' => 'EasyPaisa/JazzCash',
            'credit' => 'Credit',
            'credit/khata' => 'Credit',
            'khata' => 'Credit',
        ];
        if (!isset($knownMethods[$methodKey])) {
            Response::error('Payment method must be Cash, Card, Bank Transfer, EasyPaisa/JazzCash, Cheque, or Credit.', 422);
            return;
        }
        $paymentMethod = $knownMethods[$methodKey];
        if ($paymentMethod === 'Credit' && $paidAmount > 0.005) {
            // Credit means nothing received now; a part-paid khata
            // bill records the received part's real method instead,
            // so the checkout payment row is never labelled Credit.
            Response::error('Credit (khata) sale par paid amount 0 hona chahiye. Kuch paisay mile hain to un ka method (Cash/Bank waghera) chunein. (A Credit sale cannot carry a paid amount.)', 422);
            return;
        }
        // Loading fee is ADMIN-only (Batch 1, audit item 8): there is no
        // configured default fee, so a cashier sale must carry fee 0.
        // The PATCH /loading-fee endpoint is likewise ADMIN-only, so a
        // cashier can neither set the fee at checkout nor change it on
        // the receipt afterwards (print and database cannot diverge).
        if (($session['role'] ?? '') !== 'ADMIN' && $loadingFee > 0.005) {
            Response::error('Forbidden: Only an ADMIN can add a loading fee. Cashier sales must have loading fee 0.', 403);
            return;
        }
        // FE09: Idempotency-Key is REQUIRED for a sale (the POS always
        // sends one); a keyless submit/retry must never double-bill.
        $idempotencyKey = Idempotency::parseKey($request);
        if ($idempotencyKey === null) {
            Response::error('Idempotency-Key header is required to create a sale.', 422);
            return;
        }
        $idempotencyHash = Idempotency::requestHash(
            ['scope' => 'sale', 'user_id' => $userId, 'branch_id' => $branchId],
            $request->body()
        );
        // Requested delivery summary; the stored status is re-derived
        // from the per-line picked quantities below, never trusted.
        $deliveryStatus = strtoupper(trim((string)$request->body('delivery_status', 'DELIVERED')));
        $deliveryStatus = match ($deliveryStatus) {
            'DELIVERED' => 'DELIVERED',
            'PARTIAL', 'PARTIAL_DELIVERY' => 'PARTIAL_DELIVERY',
            'PENDING', 'PENDING_DELIVERY' => 'PENDING_DELIVERY',
            default => null,
        };
        if ($deliveryStatus === null) {
            Response::error('Invalid delivery_status. Use DELIVERED, PARTIAL_DELIVERY or PENDING_DELIVERY.', 422);
            return;
        }
        $requestedShiftId = $request->body('shift_id') ? (int)$request->body('shift_id') : null;
        $creditOverrideReason = trim((string)$request->body('credit_limit_override_reason', ''));

        if ($discountAmount < 0 || $loadingFee < 0 || $paidAmount < 0 || ($tenderedAmount !== null && $tenderedAmount < 0)) {
            Response::error('Discount, loading fee, paid amount and tendered amount cannot be negative.', 422);
            return;
        }
        if ($paymentMethod === 'Cash' && $tenderedAmount !== null && $tenderedAmount + 0.01 < $paidAmount) {
            Response::error('Tendered amount cannot be less than the paid amount.', 422);
            return;
        }

        $pdo = Database::getConnection();

        // Idempotency (audit item 4): a retry / double-click with the
        // same key returns the original invoice instead of a second
        // sale. The unique index on sales.idempotency_key (migration
        // 016) closes the concurrent race; see the catch block.
        if ($idempotencyKey !== null) {
            $existingSale = self::findSaleByIdempotencyKey($pdo, $idempotencyKey);
            if ($existingSale !== null) {
                // Same key, different request: 409, never replay (major 12).
                Idempotency::assertHashMatches($existingSale['idempotency_request_hash'] ?? null, $idempotencyHash);
                if ((int)($existingSale['branch_id'] ?? 0) !== $branchId) {
                    Response::error('Idempotency-Key has already been used for a sale in another branch.', 409);
                    return;
                }
                self::saleReplayResponse($pdo, $existingSale, $session);
                return;
            }
        }

        // Mandatory customer mobile (Abbas, 2026-12-20): every POS bill
        // belongs to a customer khata identified by his mobile number.
        // The frontend sends customer_phone (+ customer_name for a new
        // customer); the backend finds the customer by normalized
        // number or auto-creates him, then attaches the bill. A bare
        // customer_id is accepted only when that customer already has
        // a valid mobile on file. Walk-in bills without a mobile are
        // rejected. (Quotation conversion is a separate endpoint and
        // keeps the quotation's customer; see QuotationsController.)
        $rawPhone = trim((string)$request->body('customer_phone', ''));
        $custName = trim((string)$request->body('customer_name', ''));
        $requestedCustomerId = $request->body('customer_id') ? (int)$request->body('customer_id') : null;
        $canonicalPhone = $rawPhone !== '' ? PhoneNumber::normalizePkMobile($rawPhone) : null;
        if ($rawPhone !== '' && $canonicalPhone === null) {
            Response::error('Mobile number durust likhein, maslan 03001234567. (Enter a valid Pakistani mobile number.)', 422);
            return;
        }
        if ($canonicalPhone === null && $requestedCustomerId === null) {
            Response::error('Customer ka mobile number lazmi hai. Bill customer ke khate mein jayega. (Customer mobile number is required.)', 422);
            return;
        }

        $phoneLock = null;
        $invoiceNumber = null;
        $customerCreated = false;
        $resolvedCustomerName = $custName;
        $resolvedCustomerPhone = $canonicalPhone;

        Database::beginTransaction();

        try {
            // M-25 canonical lock order, shared with quotation
            // conversion (QuotationsController::convertToSale) so the
            // two paths can never wait on each other in a cycle:
            //   1. (conversion only) idempotency claim, quotation row
            //   2. cust_mobile named lock (find-or-create by phone)
            //   3. customer row
            //   4. drawer shift row
            //   5. product rows in ASCENDING product_id, each followed
            //      by its branch_stocks row, then that product set's
            //      FIFO batch rows (ascending product, received_date,
            //      id)
            //   6. invoice-number named lock, allocated LAST, just
            //      before the sales INSERT, and released explicitly
            //      right after commit/rollback below
            //   7. advance payment rows (consumeAdvance, oldest first)
            // Before M-25 this path took the invoice lock before the
            // product rows in cart order, while conversion took
            // product rows (item order) before customer/shift/invoice:
            // a sale and a conversion (or two reversed carts) could
            // deadlock / stall on the named lock.
            //
            // 1. Resolve Customer by mobile identity
            $customerId = null;
            if ($canonicalPhone !== null) {
                // Serialize find-or-create for this number so two
                // simultaneous bills cannot create duplicate customers
                // (phone has no DB unique index; legacy formats vary).
                // The lock is released after commit/rollback below, so
                // a waiting bill sees the committed customer row.
                $phoneLock = 'cust_mobile_' . PhoneNumber::matchKey($canonicalPhone);
                $lockStmt = $pdo->prepare("SELECT GET_LOCK(?, 10)");
                $lockStmt->execute([$phoneLock]);
                if ((int)$lockStmt->fetchColumn() !== 1) {
                    throw new \Exception('MOBILE_LOCK: Customer lookup is busy, please try again.');
                }
                $customerId = PhoneNumber::findCustomerIdByMobile($pdo, $canonicalPhone);
                if ($customerId === null) {
                    if ($custName === '') {
                        throw new \Exception('CUSTOMER_NAME_REQUIRED: Ye number naya hai, customer ka naam bhi likhein taake khata ban jaye. (New number: customer name is required.)');
                    }
                    $insCust = $pdo->prepare("
                        INSERT INTO customers (name, phone, is_walk_in)
                        VALUES (?, ?, 0)
                    ");
                    $insCust->execute([$custName, $canonicalPhone]);
                    $customerId = (int)$pdo->lastInsertId();
                    $customerCreated = true;
                }
            } else {
                // customer_id only: valid only with a mobile on file.
                $idStmt = $pdo->prepare("SELECT name, phone, is_walk_in FROM customers WHERE id = ?");
                $idStmt->execute([$requestedCustomerId]);
                $byId = $idStmt->fetch(PDO::FETCH_ASSOC);
                if (!$byId) {
                    throw new \Exception("Customer ID #{$requestedCustomerId} not found.");
                }
                $resolvedCustomerPhone = PhoneNumber::normalizePkMobile((string)($byId['phone'] ?? ''));
                if ((int)$byId['is_walk_in'] === 1 || $resolvedCustomerPhone === null) {
                    throw new \Exception('MOBILE_REQUIRED: Customer ka mobile number lazmi hai. Bill customer ke khate mein jayega. (Customer mobile number is required.)');
                }
                $customerId = $requestedCustomerId;
                $resolvedCustomerName = (string)$byId['name'];
            }

            // Stage 2D: lock the customer row first (Stage 2B/2C lock
            // order) so advance consumption at the end of this sale cannot
            // race a concurrent khata payment for the same customer.
            $customerLockStmt = $pdo->prepare(
                'SELECT id, name, phone, is_walk_in, outstanding_balance, credit_limit FROM customers WHERE id = ? FOR UPDATE'
            );
            $customerLockStmt->execute([$customerId]);
            $lockedCustomer = $customerLockStmt->fetch(PDO::FETCH_ASSOC);
            if (!$lockedCustomer) {
                throw new \Exception("Customer ID #{$customerId} not found.");
            }
            $isWalkInCustomer = (int)$lockedCustomer['is_walk_in'] === 1;
            $resolvedCustomerName = (string)$lockedCustomer['name'];
            $resolvedCustomerPhone = PhoneNumber::normalizePkMobile((string)($lockedCustomer['phone'] ?? '')) ?? $resolvedCustomerPhone;

            // Stage C shift linkage: a Cash sale with money received
            // requires the cashier's own OPEN shift in the session branch,
            // exactly like a cash khata payment. The shift is resolved
            // server-side; a conflicting body shift_id is rejected.
            // Non-cash / credit sales need no shift, but a supplied shift
            // must still be the cashier's own OPEN shift.
            $shiftId = null;
            $needsShift = $paymentMethod === 'Cash' && $paidAmount > 0;
            if ($needsShift || $requestedShiftId) {
                $shiftStmt = $pdo->prepare(
                    "SELECT id FROM cash_drawer_shifts
                     WHERE cashier_id = ? AND branch_id = ? AND status = 'OPEN'
                     ORDER BY id DESC LIMIT 1
                     FOR UPDATE"
                );
                $shiftStmt->execute([$userId, $branchId]);
                $openShiftId = $shiftStmt->fetchColumn();
                if (!$openShiftId) {
                    if ($needsShift) {
                        throw new \Exception('OPEN_SHIFT_REQUIRED: Open your cash drawer shift before taking a cash sale.');
                    }
                    throw new \Exception('Invalid shift: shift must be your own open shift in the active branch.');
                }
                $shiftId = (int)$openShiftId;
                if ($requestedShiftId && $requestedShiftId !== $shiftId) {
                    throw new \Exception('Invalid shift: shift must be your own open shift in the active branch.');
                }
            }

            // Fetch configurable negative stock policy
            $negSettingStmt = $pdo->query("SELECT `value` FROM settings WHERE `key` = 'allow_negative_stock' LIMIT 1");
            $allowNegativeStock = filter_var($negSettingStmt ? $negSettingStmt->fetchColumn() : false, FILTER_VALIDATE_BOOLEAN);

            // M-25 step 5: lock every distinct product row in
            // ASCENDING product_id (each followed by its branch stock
            // row) BEFORE processing lines, whatever the cart order.
            // The invoice number is deliberately NOT allocated here:
            // it is taken last, just before the sales INSERT below,
            // so the named allocation lock is held only across the
            // insert/commit instead of the whole line processing.
            $lockProductIds = [];
            foreach ($items as $lockItem) {
                $lockPid = is_array($lockItem) ? (int)($lockItem['product_id'] ?? 0) : 0;
                if ($lockPid > 0) {
                    $lockProductIds[$lockPid] = true;
                }
            }
            $lockProductIds = array_keys($lockProductIds);
            sort($lockProductIds);
            $prodStmt = $pdo->prepare("
                SELECT id, name, sku, unit, purchase_price, selling_price, wholesale_price, current_stock, status
                FROM products WHERE id = ? FOR UPDATE
            ");
            $bsStmt = $pdo->prepare("
                SELECT current_stock FROM branch_stocks WHERE branch_id = ? AND product_id = ? FOR UPDATE
            ");
            $lockedProducts = [];
            $lockedBranchStock = [];
            foreach ($lockProductIds as $lockPid) {
                $prodStmt->execute([$lockPid]);
                $lockedProducts[$lockPid] = $prodStmt->fetch(PDO::FETCH_ASSOC) ?: null;
                $bsStmt->execute([$branchId, $lockPid]);
                $lockedBranchStock[$lockPid] = (float)($bsStmt->fetchColumn() ?: 0.00);
            }
            // M-25 step 5b: lock the FIFO batch rows of those
            // products (ascending product, then received_date/id —
            // the order quoteBatchPricing/consumeStockForSale read
            // them) BEFORE the invoice lock. Quotation conversion
            // does the same, so neither path can hold the invoice
            // lock while waiting for a batch the other path holds
            // from its pricing quote.
            $batchLockStmt = $pdo->prepare(
                "SELECT id FROM inventory_batches
                 WHERE product_id = ? AND branch_id = ?
                   AND remaining_quantity > 0
                 ORDER BY received_date ASC, id ASC
                 FOR UPDATE"
            );
            foreach ($lockProductIds as $lockPid) {
                $batchLockStmt->execute([$lockPid, $branchId]);
                $batchLockStmt->fetchAll(PDO::FETCH_COLUMN);
            }

            // 3. Process Items & Calculate COGS / Stock Deductions
            $cogsTotal = 0.00;
            $processedItems = [];
            $reservedByProduct = [];

            foreach ($items as $item) {
                $pId = (int)($item['product_id'] ?? 0);
                // BIZ-11: shared 2dp quantity validator (F-15 rule).
                $qty = Quantity::positive($item['quantity'] ?? null);
                $discount = round((float)($item['discount'] ?? 0), 2);
                if ($pId <= 0 || $qty === null) {
                    throw new \Exception('Each sale item needs a valid product and a positive quantity with at most 2 decimal places.');
                }

                $prod = $lockedProducts[$pId] ?? null;

                if (!$prod) {
                    throw new \Exception("Product ID #{$pId} not found in catalog.");
                }
                // F-17: discontinued/inactive products are not
                // sellable, even by direct API call with a known id
                // (POS search already hides them).
                if (($prod['status'] ?? 'active') !== 'active') {
                    throw new \Exception("'{$prod['name']}' is {$prod['status']} and cannot be sold. Reactivate it first if this is a mistake.");
                }

                $branchStockBefore = $lockedBranchStock[$pId] ?? 0.00;

                // Duplicate cart lines (audit item 3): stock is checked
                // against the AGGREGATE quantity for this product across
                // every line already processed, so 8+8 against stock 10
                // is rejected instead of selling 16 into negative stock.
                $alreadyReserved = $reservedByProduct[$pId] ?? 0.0;
                if (!$allowNegativeStock) {
                    // S-29: branch stock is the quantity authority
                    // for a branch sale. The old global
                    // products.current_stock check blocked a sale
                    // this branch could fulfil whenever the global
                    // figure had desynced below the branch sum
                    // (legacy/manual drift); the global figure is
                    // re-derived from branch stocks after the sale
                    // below instead of gating it.
                    if ($branchStockBefore + 0.001 < $alreadyReserved + $qty) {
                        throw new \Exception("Insufficient branch stock available for '{$prod['name']}'. Requested: " . ($alreadyReserved + $qty) . ", Available: " . max(0, $branchStockBefore) . " {$prod['unit']}.");
                    }
                }

                // Partial delivery (audit item 11): the picked quantity
                // is per line. Absent field keeps the old meaning of
                // the bill-level status (PENDING = nothing picked yet,
                // otherwise fully picked); a sent value must be within
                // 0..quantity and is stored truthfully with its
                // remaining balance, never forced to full delivery.
                if (isset($item['delivered_quantity']) && $item['delivered_quantity'] !== null && $item['delivered_quantity'] !== '') {
                    $deliveredQty = Quantity::nonNegative($item['delivered_quantity']);
                    if ($deliveredQty === null) {
                        throw new \Exception("Invalid delivered quantity for '{$prod['name']}' (at most 2 decimal places).");
                    }
                    if ($deliveredQty < -0.001 || $deliveredQty > $qty + 0.001) {
                        throw new \Exception("Delivered quantity for '{$prod['name']}' must be between 0 and {$qty}.");
                    }
                    $deliveredQty = max(0.00, min($qty, $deliveredQty));
                } else {
                    $deliveredQty = $deliveryStatus === 'PENDING_DELIVERY' ? 0.00 : $qty;
                }
                $remainingQty = round(max(0.00, $qty - $deliveredQty), 2);

                // Stage G server-side batch pricing: revenue comes from
                // the FIFO batches actually consumed, each at its own
                // tier selling price. The client only selects the tier:
                // explicit price_tier, or a unit_price equal to the
                // catalog tier price (tier selector, backward compatible),
                // or a unit_price equal to the batch-weighted price the
                // POS quote endpoint returned. Any other client price is
                // rejected, so a cashier cannot invent a price.
                $sellingPrice = round((float)$prod['selling_price'], 2);
                $wholesalePrice = round((float)($prod['wholesale_price'] ?? 0), 2);
                $clientTier = strtolower(trim((string)($item['price_tier'] ?? '')));
                $clientPrice = isset($item['unit_price']) ? round((float)$item['unit_price'], 2) : null;
                if ($clientTier === 'wholesale' || $clientTier === 'retail') {
                    $tier = $clientTier;
                } elseif ($clientPrice !== null && $wholesalePrice > 0
                    && abs($clientPrice - $wholesalePrice) < 0.005
                    && abs($clientPrice - $sellingPrice) >= 0.005) {
                    $tier = 'wholesale';
                } else {
                    $tier = 'retail';
                }
                // Wholesale tier is ADMIN-only (owner decision, major 1):
                // a cashier cannot select it explicitly or by sending
                // the wholesale price as the unit price.
                if ($tier === 'wholesale' && !Policy::isAdmin($session)) {
                    throw new \Exception('WHOLESALE_FORBIDDEN: Wholesale price sirf ADMIN de sakta hai. Cashier retail price par sale karega. (Wholesale pricing is ADMIN-only.)');
                }
                $quote = InventoryBatchHelper::quoteBatchPricing(
                    $pdo, $pId, $branchId, $qty, $tier,
                    $sellingPrice, $wholesalePrice, $alreadyReserved, true
                );
                $reservedByProduct[$pId] = round($alreadyReserved + $qty, 2);
                $lineRevenue = $quote['revenue'];
                $unitPrice = $quote['weighted_unit_price'];
                // Cart price edit (Abbas, 2026-12-31): edited_unit_price
                // overrides this bill's line price only; the catalog
                // price is untouched. ADMIN may set any non-negative
                // price. A cashier may only raise the price (udhaar
                // rate); reducing stays on the 5% discount-cap path.
                // S-07: the cashier floor is max(catalog retail, this
                // line's batch-quoted weighted price). A batch
                // deliberately priced above catalog must not be
                // undercut down to catalog by an edit.
                $editedPrice = null;
                if (isset($item['edited_unit_price']) && $item['edited_unit_price'] !== null && $item['edited_unit_price'] !== '') {
                    if (!is_numeric($item['edited_unit_price'])) {
                        throw new \Exception("EDITED_PRICE: '{$prod['name']}' ki edited price number honi chahiye. (Edited price must be a number.)");
                    }
                    $editedPrice = round((float)$item['edited_unit_price'], 2);
                    if ($editedPrice < 0) {
                        throw new \Exception("EDITED_PRICE: '{$prod['name']}' ki edited price negative nahi ho sakti. (Edited price cannot be negative.)");
                    }
                    $cashierPriceFloor = max(
                        $sellingPrice,
                        round((float)$quote['weighted_unit_price'], 2)
                    );
                    if (!Policy::isAdmin($session) && $editedPrice < $cashierPriceFloor - 0.005) {
                        throw new \Exception(
                            "EDITED_PRICE_FORBIDDEN: Cashier '{$prod['name']}' ki price Rs. "
                            . number_format($cashierPriceFloor, 2)
                            . " se kam nahi kar sakta (retail Rs. "
                            . number_format($sellingPrice, 2)
                            . ', batch price Rs. '
                            . number_format(round((float)$quote['weighted_unit_price'], 2), 2)
                            . '); sirf zyada kar sakta hai. Kam karne ke liye discount (max 5%) ya ADMIN se kahein. '
                            . '(A cashier can only raise the cart price at or above the higher of retail and the batch price.)'
                        );
                    }
                    $unitPrice = $editedPrice;
                    $lineRevenue = round($editedPrice * $qty, 2);
                }
                // L-17/S-09: per-unit prices are rounded to the
                // paisa on both sides, so a match must be exact
                // (< half a paisa) against the CURRENT batch-quoted
                // weighted price. The old check also accepted the
                // catalog retail/wholesale price, so a stale quote
                // (batch price moved after the cart was priced)
                // passed silently and the bill charged a different
                // price than the customer was shown. A mismatch is
                // now a clear stale-quote rejection: refresh the
                // cart price (quote-price) and confirm again. The
                // tier itself is still selected by price_tier or by
                // sending the wholesale catalog price, but the
                // charged price must equal the fresh batch quote.
                if ($editedPrice === null && $clientPrice !== null
                    && abs($clientPrice - $unitPrice) >= 0.005) {
                    throw new \Exception(
                        "STALE_QUOTE: '{$prod['name']}' ki price badal gayi hai (cart Rs. "
                        . number_format($clientPrice, 2) . ', current batch price Rs. '
                        . number_format($unitPrice, 2)
                        . '). Cart price refresh karke dobara confirm karein. '
                        . '(Stale quote: the batch price changed after this cart was priced; refresh the cart price and confirm again.)'
                    );
                }
                if ($discount < 0 || $discount > $lineRevenue) {
                    throw new \Exception("Invalid discount for '{$prod['name']}'.");
                }
                $lineTotal = round($lineRevenue - $discount, 2);
                // M-26: a zero-revenue line bills stock at Rs. 0 and
                // bypasses the discount cap. Cashiers are refused;
                // ADMIN may still bill a free/zero-price line.
                if ($lineTotal <= 0.005 && !Policy::isAdmin($session)) {
                    throw new \Exception(
                        "ZERO_PRICE: '{$prod['name']}' ki price Rs. 0 hai. Cashier zero-price sale nahi kar sakta; ADMIN se kahein. "
                        . '(Zero-price lines are ADMIN-only.)'
                    );
                }
                $subtotal = round(($subtotal ?? 0) + $lineRevenue, 2);

                // Client-sent unit_cost is ignored; exact COGS is set
                // from batch consumption below.
                $unitCost = (float)$prod['purchase_price'];
                $lineCost = round($qty * $unitCost, 2);
                $lineProfit = round($lineTotal - $lineCost, 2);

                $processedItems[] = [
                    'product_id'          => $pId,
                    'quantity'            => $qty,
                    'unit_cost'           => $unitCost,
                    'unit_price'          => $unitPrice,
                    'discount'            => $discount,
                    'line_total'          => $lineTotal,
                    'line_profit'         => $lineProfit,
                    'returned_quantity'   => 0.00,
                    'remaining_quantity'  => $remainingQty,
                    'delivered_quantity'  => $deliveredQty,
                    'price_tier'          => $tier,
                    'selling_price'       => $sellingPrice,
                    'wholesale_price'     => $wholesalePrice,
                    'quoted_revenue'      => $lineRevenue,
                    // Batch-priced revenue before any cart price edit:
                    // the consumption check below compares batch
                    // revenue against this, so a legitimate edited
                    // price is not mistaken for a batch price change.
                    'batch_quoted_revenue' => $quote['revenue'],
                    'edited_unit_price'   => $editedPrice,
                    'original_unit_price' => $quote['weighted_unit_price'],
                    'global_stock_before' => (float)$prod['current_stock'] - $alreadyReserved,
                    'branch_stock_before' => $branchStockBefore - $alreadyReserved,
                    'product_name'        => $prod['name'],
                ];
            }

            // Stored delivery status is derived from the picked
            // quantities actually saved, so a partial pickup can never
            // be recorded as fully delivered (audit item 11).
            $totalDeliveredQty = 0.00;
            $totalRemainingQty = 0.00;
            foreach ($processedItems as $piDelivery) {
                $totalDeliveredQty += (float)$piDelivery['delivered_quantity'];
                $totalRemainingQty += (float)$piDelivery['remaining_quantity'];
            }
            $deliveryStatus = $totalRemainingQty <= 0.001
                ? 'DELIVERED'
                : ($totalDeliveredQty <= 0.001 ? 'PENDING_DELIVERY' : 'PARTIAL_DELIVERY');

            // Server-calculated totals. Prices are tax-included: tax is
            // never added on top. The stored tax_amount is only the
            // included portion (grand_total * rate / (100 + rate)) shown
            // as a receipt breakdown when settings tax_rate > 0.
            $subtotal = round($subtotal ?? 0, 2);
            $itemDiscountTotal = 0.00;
            foreach ($processedItems as $piCheck) {
                $itemDiscountTotal += (float)$piCheck['discount'];
            }
            $itemDiscountTotal = round($itemDiscountTotal, 2);
            // F-07: the order discount is capped at the NET goods
            // value (subtotal minus line discounts), not the gross
            // subtotal. Before, line discounts of 900 on a 1000 bill
            // plus a 500 order discount passed whenever a loading fee
            // kept the grand total positive — the discount was
            // silently eating the loading fee / going negative on
            // goods, which also broke the return refund factor.
            if ($discountAmount > round($subtotal - $itemDiscountTotal, 2) + 0.005) {
                throw new \Exception('Discount cannot exceed the net goods value (subtotal minus line discounts). Loading fee cannot be discounted.');
            }
            // Cashier total discount (line + order) capped at 5% of
            // the goods subtotal (owner decision, major 1).
            if (!Policy::isAdmin($session)) {
                $totalDiscount = round($itemDiscountTotal + $discountAmount, 2);
                $discountCap = Policy::cashierDiscountCap($subtotal);
                if ($totalDiscount > $discountCap + 0.01) {
                    throw new \Exception(
                        'DISCOUNT_CAP: Cashier discount zyada se zyada 5% (Rs. '
                        . number_format($discountCap, 2)
                        . ') ho sakta hai. Is se zyada discount ke liye ADMIN se kahein. '
                        . '(Cashier discount is capped at 5% of the subtotal.)'
                    );
                }
            }
            $grandTotal = round($subtotal - $itemDiscountTotal - $discountAmount + $loadingFee, 2);
            if ($grandTotal < 0) {
                throw new \Exception('Sale total cannot be negative.');
            }
            // BIZ-18: allocate the ORDER discount to lines (exact
            // cents, largest remainder, proportional to line_total
            // after line discount — the same factor returns use), so
            // line_profit is net of every discount. The loading fee
            // is NOT allocated to lines: it is separate income, and
            // header gross_profit = SUM(line_profit) + loading_fee
            // reconciles exactly.
            {
                $netGoodsCents = 0;
                foreach ($processedItems as $piAlloc) {
                    $netGoodsCents += (int)round((float)$piAlloc['line_total'] * 100);
                }
                $orderDiscountCents = (int)round($discountAmount * 100);
                $allocatedCents = 0;
                $remainders = [];
                foreach ($processedItems as $idx => $piAlloc) {
                    $exact = $netGoodsCents > 0
                        ? $orderDiscountCents * (int)round((float)$piAlloc['line_total'] * 100) / $netGoodsCents
                        : 0.0;
                    $floor = (int)floor($exact);
                    $processedItems[$idx]['order_discount_allocated'] = $floor / 100;
                    $remainders[$idx] = $exact - $floor;
                    $allocatedCents += $floor;
                }
                $order = array_keys($remainders);
                usort($order, static fn($a, $b) => $remainders[$b] <=> $remainders[$a]);
                for ($i = 0; $allocatedCents < $orderDiscountCents && $order !== []; $i++) {
                    $idx = $order[$i % count($order)];
                    $processedItems[$idx]['order_discount_allocated'] = round(
                        $processedItems[$idx]['order_discount_allocated'] + 0.01, 2);
                    $allocatedCents++;
                }
            }
            $taxRateStmt = $pdo->query("SELECT `value` FROM settings WHERE `key` = 'tax_rate' LIMIT 1");
            $taxRate = max(0.00, (float)($taxRateStmt ? $taxRateStmt->fetchColumn() : 0));
            // M-22: the loading fee is mazdoor amanat, never taxed.
            // Included-tax portion is on goods value only.
            $taxBase = max(0.00, round($grandTotal - $loadingFee, 2));
            $taxAmount = $taxRate > 0 ? round($taxBase * $taxRate / (100 + $taxRate), 2) : 0.00;
            if ($paidAmount > $grandTotal + 0.01) {
                throw new \Exception('Paid amount cannot exceed the sale total.');
            }
            $dueAmount = round(max(0.00, $grandTotal - $paidAmount), 2);

            // Tendered/change are record-only: paid_amount stays capped at
            // the bill, so the drawer counts the bill amount, never the
            // tendered note. Non-cash sales record tendered = paid.
            if ($paymentMethod === 'Cash') {
                $tenderedAmount = $tenderedAmount === null ? $paidAmount : $tenderedAmount;
                $changeAmount = round(max(0.00, $tenderedAmount - $paidAmount), 2);
            } else {
                $tenderedAmount = $paidAmount;
                $changeAmount = 0.00;
            }

            // Walk-in customers cannot carry udhaar: any due portion needs
            // a named customer so the money is traceable in the khata.
            if ($isWalkInCustomer && $dueAmount > 0.01) {
                throw new \Exception('Walk-in customers cannot take udhaar (credit). Select or create a named customer, or collect the full bill.');
            }

            // Credit limit: checked on the due that remains AFTER advance
            // consumption, before the sale is written. Advance available
            // is same-branch COMPLETED payments minus net allocations
            // (the customer row is already locked, so this cannot race a
            // concurrent khata payment). Limit 0/unset means no limit.
            $creditLimitOverrideUsed = false;
            $creditLimit = round((float)($lockedCustomer['credit_limit'] ?? 0), 2);
            if (!$isWalkInCustomer && $creditLimit > 0 && $dueAmount > 0.01) {
                $advanceStmt = $pdo->prepare(
                    "SELECT
                        COALESCE((SELECT SUM(amount) FROM customer_payments
                                  WHERE customer_id = ? AND branch_id = ? AND status = 'COMPLETED'), 0)
                        - COALESCE((SELECT SUM(CASE WHEN entry_type = 'REVERSAL' THEN -amount ELSE amount END)
                                    FROM customer_payment_allocations
                                    WHERE customer_id = ? AND branch_id = ?), 0) AS available_advance"
                );
                $advanceStmt->execute([$customerId, $branchId, $customerId, $branchId]);
                $availableAdvance = max(0.00, round((float)$advanceStmt->fetchColumn(), 2));
                $dueAfterAdvance = round(max(0.00, $dueAmount - min($dueAmount, $availableAdvance)), 2);
                $currentBalance = round((float)($lockedCustomer['outstanding_balance'] ?? 0), 2);
                $projectedBalance = round($currentBalance + $dueAfterAdvance, 2);
                if ($projectedBalance > $creditLimit + 0.01) {
                    if ($creditOverrideReason === '') {
                        throw new \Exception(sprintf(
                            'CREDIT_LIMIT_EXCEEDED: Credit limit Rs. %s exceeded. Current balance Rs. %s, this sale adds Rs. %s udhaar (projected Rs. %s). Collect payment or ask an ADMIN to override with a reason.',
                            number_format($creditLimit, 2), number_format($currentBalance, 2),
                            number_format($dueAfterAdvance, 2), number_format($projectedBalance, 2)
                        ));
                    }
                    if (($session['role'] ?? '') !== 'ADMIN') {
                        throw new \Exception('CREDIT_OVERRIDE_FORBIDDEN: Only an ADMIN can override the credit limit.');
                    }
                    $creditLimitOverrideUsed = true;
                }
            }
            $paymentStatus = 'PAID';
            if ($dueAmount > 0 && $paidAmount > 0) {
                $paymentStatus = 'PARTIAL';
            } elseif ($dueAmount > 0 && $paidAmount <= 0) {
                $paymentStatus = 'DUE';
            }
            $grossProfit = round($grandTotal - $cogsTotal, 2);

            // M-25 step 6: allocate the invoice number LAST, after
            // every row lock and every validation, immediately before
            // the INSERT that uses it. The named lock must still be
            // held until commit (allocation is MAX(sequence)+1, so
            // releasing earlier could hand the same number to a
            // concurrent bill); it is released explicitly right after
            // commit/rollback below instead of at connection close.
            $invoiceNumber = InvoiceHelper::generateInvoiceNumber($pdo);

            // 4. Insert Sale Master Record (with placeholder cogs, updated after precise batch consumption)
            $saleInsert = $pdo->prepare("
                INSERT INTO sales (
                    invoice_number, customer_id, sale_date, subtotal, tax_amount, discount_amount,
                    grand_total, original_grand_total, net_total, returned_amount, cogs_total,
                    gross_profit, paid_amount, tendered_amount, change_amount, due_amount, payment_method, payment_status,
                    cashier_id, cashier_name, branch_id, shift_id, delivery_status, loading_fee, idempotency_key, idempotency_request_hash
                ) VALUES (
                    ?, ?, NOW(), ?, ?, ?,
                    ?, ?, ?, 0.00, 0.00,
                    ?, ?, ?, ?, ?, ?, ?,
                    ?, ?, ?, ?, ?, ?, ?, ?
                )
            ");

            $saleInsert->execute([
                $invoiceNumber, $customerId, $subtotal, $taxAmount, $discountAmount,
                $grandTotal, $grandTotal, $grandTotal,
                $grandTotal, $paidAmount, $tenderedAmount, $changeAmount, $dueAmount, $paymentMethod, $paymentStatus,
                $userId, $session['name'], $branchId, $shiftId, $deliveryStatus, $loadingFee, $idempotencyKey,
                $idempotencyKey !== null ? $idempotencyHash : null
            ]);

            $saleId = (int)$pdo->lastInsertId();

            // 5. Insert Sale Items, Consume Stock from Batches (FIFO / AVCO), Update Stock & Ledger
            $itemInsert = $pdo->prepare("
                INSERT INTO sale_items (
                    sale_id, product_id, quantity, unit_cost, unit_price, discount,
                    order_discount_allocated,
                    line_total, line_profit, returned_quantity, remaining_quantity, delivered_quantity
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            // S-29: global stock re-derived from branch stocks
            // after each branch deduction (see stock check above).
            $stockUpdateGlobal = $pdo->prepare("
                UPDATE products SET current_stock = COALESCE((
                    SELECT SUM(current_stock) FROM branch_stocks WHERE product_id = ?
                ), 0) WHERE id = ?
            ");

            $stockUpdateBranch = $pdo->prepare("
                INSERT INTO branch_stocks (branch_id, product_id, current_stock, minimum_stock)
                VALUES (?, ?, -?, 5.00)
                ON DUPLICATE KEY UPDATE current_stock = current_stock + VALUES(current_stock) /* VALUES is -qty on sale */
            ");

            $invTxInsert = $pdo->prepare("
                INSERT INTO inventory_transactions (
                    product_id, transaction_type, reference_type, reference_id,
                    quantity, unit_cost, stock_before, stock_after, notes, created_by, branch_id
                ) VALUES (?, 'SALE', 'INVOICE', ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            // Initial pickup log for a not-fully-delivered bill: each
            // picked line is recorded so the remaining balance has an
            // audit trail. A fully delivered bill needs no pickup log
            // (existing behaviour); sale_items still carries the truth.
            $deliveryLogInsert = $totalRemainingQty > 0.001 ? $pdo->prepare("
                INSERT INTO sale_delivery_logs (
                    sale_id, sale_item_id, delivered_quantity, total_delivered_after,
                    remaining_after, notes, recorded_by
                ) VALUES (?, ?, ?, ?, ?, ?, ?)
            ") : null;

            $saleItemSummaries = [];
            foreach ($processedItems as $pi) {
                // Insert the line first so batch allocations can record
                // the sale_item_id they belong to (Stage G returns).
                $itemInsert->execute([
                    $saleId, $pi['product_id'], $pi['quantity'], $pi['unit_cost'], $pi['unit_price'],
                    $pi['discount'], $pi['order_discount_allocated'] ?? 0.00,
                    $pi['line_total'], $pi['line_profit'],
                    $pi['returned_quantity'], $pi['remaining_quantity'], $pi['delivered_quantity']
                ]);
                $saleItemId = (int)$pdo->lastInsertId();
                if ($deliveryLogInsert !== null && (float)$pi['delivered_quantity'] > 0.001) {
                    $deliveryLogInsert->execute([
                        $saleId, $saleItemId, $pi['delivered_quantity'],
                        $pi['delivered_quantity'], $pi['remaining_quantity'],
                        'Picked up at checkout (partial delivery)', $userId,
                    ]);
                }

                // Consume inventory batches FIFO: revenue from each
                // batch's own tier price, COGS from each batch's cost.
                $consumption = InventoryBatchHelper::consumeStockForSale(
                    $pdo,
                    $pi['product_id'],
                    $branchId,
                    $pi['quantity'],
                    $saleId,
                    $saleItemId,
                    $pi['price_tier'],
                    $pi['selling_price'],
                    $pi['wholesale_price']
                );
                if (abs($consumption['revenue'] - ($pi['batch_quoted_revenue'] ?? $pi['quoted_revenue'])) > 0.01) {
                    throw new \Exception("Price mismatch for '{$pi['product_name']}': batch prices changed during checkout. Please retry.");
                }

                // M-27: COGS comes from the actual consumed layers
                // only. A zero-cost/unknown-cost batch has COGS 0;
                // never invent cost at the catalog purchase price
                // (that understated profit and disagreed with the
                // batch quote).
                $actualUnitCost = (float)$consumption['effective_unit_cost'];
                $actualLineCost = round((float)$consumption['cogs'], 2);
                // BIZ-18: net of the allocated order discount.
                $actualLineProfit = round(
                    $pi['line_total'] - ($pi['order_discount_allocated'] ?? 0.00) - $actualLineCost, 2);
                $cogsTotal += $actualLineCost;
                $pdo->prepare(
                    "UPDATE sale_items SET unit_cost = ?, line_profit = ? WHERE id = ?"
                )->execute([$actualUnitCost, $actualLineProfit, $saleItemId]);
                // H-01 masking: exact COGS/batch costs are ADMIN-only.
                // A cashier gets the same shape with every cost/profit
                // figure zeroed (selling prices and quantities stay),
                // so the response can never leak purchase cost.
                $isAdminActor = (($session['role'] ?? '') === 'ADMIN');
                $presentedLayers = $consumption['consumed_layers'];
                if (!$isAdminActor) {
                    foreach ($presentedLayers as &$layer) {
                        foreach (['cost', 'batch_unit_cost', 'cogs_unit_cost',
                                  'subtotal_cost'] as $costKey) {
                            if (array_key_exists($costKey, $layer)) {
                                $layer[$costKey] = 0.0;
                            }
                        }
                    }
                    unset($layer);
                }
                $saleItemSummaries[] = [
                    'sale_item_id' => $saleItemId,
                    'product_id' => $pi['product_id'],
                    'quantity' => $pi['quantity'],
                    'price_tier' => $pi['price_tier'],
                    'unit_price' => $pi['unit_price'],
                    'line_revenue' => $pi['quoted_revenue'],
                    'order_discount_allocated' => $pi['order_discount_allocated'] ?? 0.00,
                    'line_profit' => $isAdminActor ? $actualLineProfit : 0.0,
                    'line_cogs' => $isAdminActor ? $actualLineCost : 0.0,
                    'batch_layers' => $presentedLayers,
                ];

                // Deduct branch stock, then re-derive the global
                // figure from the branch sum.
                $stockUpdateBranch->execute([$branchId, $pi['product_id'], $pi['quantity']]);
                $stockUpdateGlobal->execute([$pi['product_id'], $pi['product_id']]);

                // Inventory transaction audit: global before/after
                // derived from the branch sum so a pre-existing
                // global desync is not written into the audit row.
                $globalSumStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(current_stock), 0) FROM branch_stocks WHERE product_id = ?"
                );
                $globalSumStmt->execute([$pi['product_id']]);
                $stockAfterGlobal = round((float)$globalSumStmt->fetchColumn(), 2);
                $pi['global_stock_before'] = round($stockAfterGlobal + $pi['quantity'], 2);
                $invTxInsert->execute([
                    $pi['product_id'], $saleId, -$pi['quantity'], $actualUnitCost,
                    $pi['global_stock_before'], $stockAfterGlobal,
                    "Sale invoice #{$invoiceNumber} (Method: {$consumption['costing_method']})",
                    $userId, $branchId
                ]);
            }
            // F-05: WAC follows the batches that remain (FIFO);
            // AVCO average is unchanged by a sale (helper no-ops).
            foreach (array_unique(array_column($processedItems, 'product_id')) as $wacPid) {
                self::refreshWeightedAvgCost($pdo, (int)$wacPid);
            }

            $grossProfit = round($grandTotal - $cogsTotal, 2);

            // Update master sale with exact calculated batch COGS & gross profit
            $pdo->prepare("
                UPDATE sales SET cogs_total = ?, gross_profit = ? WHERE id = ?
            ")->execute([$cogsTotal, $grossProfit, $saleId]);

            // 6. Stage 2D: consume existing advance (same branch only,
            // never walk-in) against the due portion. Advance allocation
            // raises sales.paid_amount and lowers due_amount, but it is not
            // new cash and was already counted in total_paid when received,
            // so only the uncovered due increases outstanding_balance.
            $advanceApplied = 0.00;
            $advanceRemaining = 0.00;
            if ($dueAmount > 0 && !$isWalkInCustomer) {
                $advance = CustomerPaymentService::consumeAdvance($pdo, $customerId, $branchId, [
                    'type' => 'sale',
                    'id' => $saleId,
                    'invoice_number' => $invoiceNumber,
                    'paid_cents' => (int)round($paidAmount * 100),
                    'remaining_cents' => (int)round($dueAmount * 100),
                ], $userId);
                $advanceApplied = (float)$advance['advance_applied'];
                $advanceRemaining = (float)$advance['advance_remaining'];
                if ($advanceApplied > 0) {
                    $paidAmount = round($paidAmount + $advanceApplied, 2);
                    $dueAmount = round($dueAmount - $advanceApplied, 2);
                    $paymentStatus = $dueAmount > 0 ? 'PARTIAL' : 'PAID';
                }
            }

            // 7. Update Customer Ledger Balance (Khata). total_paid grows
            // only by money received at checkout, not by advance applied.
            $checkoutPaidAmount = round($paidAmount - $advanceApplied, 2);
            $custUpdate = $pdo->prepare("
                UPDATE customers SET
                    total_purchases = total_purchases + ?,
                    total_paid = total_paid + ?,
                    outstanding_balance = outstanding_balance + ?
                WHERE id = ?
            ");
            $custUpdate->execute([$grandTotal, $checkoutPaidAmount, $dueAmount, $customerId]);

            // If cash/card received at checkout, record in
            // customer_payments. Advance applied is not a new payment row;
            // it already exists as the original advance payment.
            if ($checkoutPaidAmount > 0) {
                $payInsert = $pdo->prepare("
                    INSERT INTO customer_payments (
                        customer_id, sale_id, amount, payment_method, reference_no, notes, received_by
                    ) VALUES (?, ?, ?, ?, ?, ?, ?)
                ");
                $payInsert->execute([
                    $customerId, $saleId, $checkoutPaidAmount, $paymentMethod, $invoiceNumber,
                    "Payment received at checkout for invoice {$invoiceNumber}", $userId
                ]);
            }

            // 8. Update Cash Drawer Shift metrics if active, by checkout
            // money only. Advance applied is not cash received in this
            // shift; the Stage 2C drawer formula already counts the
            // original advance cash payment in its receiving shift and
            // subtracts this settlement allocation on Cash sales.
            if ($shiftId) {
                if ($paymentMethod === 'Cash') {
                    $pdo->prepare("
                        UPDATE cash_drawer_shifts SET
                            cash_sales_amount = cash_sales_amount + ?,
                            total_sales_amount = total_sales_amount + ?
                        WHERE id = ?
                    ")->execute([$checkoutPaidAmount, $checkoutPaidAmount, $shiftId]);
                } else {
                    $pdo->prepare("
                        UPDATE cash_drawer_shifts SET
                            other_sales_amount = other_sales_amount + ?,
                            total_sales_amount = total_sales_amount + ?
                        WHERE id = ?
                    ")->execute([$checkoutPaidAmount, $checkoutPaidAmount, $shiftId]);
                }
            }

            // 9. Audit Log
            Auth::logAudit(
                $userId,
                'CREATE_SALE',
                'Sales',
                $saleId,
                "Generated invoice #{$invoiceNumber} for Rs. " . number_format($grandTotal, 2) . " ({$paymentStatus})"
                    . ($advanceApplied > 0
                        ? ". Existing advance Rs. " . number_format($advanceApplied, 2) . " applied."
                        : ''),
                $request->getClientIp()
            );

            // Cart price edits are audit-logged in this transaction
            // (direct insert, like the credit override below) so an
            // edited bill price is always traceable to its actor.
            foreach ($processedItems as $piAudit) {
                if (($piAudit['edited_unit_price'] ?? null) !== null
                    && abs((float)$piAudit['edited_unit_price'] - (float)$piAudit['original_unit_price']) > 0.005) {
                    $pdo->prepare(
                        "INSERT INTO audit_logs (user_id, action, module, record_id, details, ip_address)
                         VALUES (?, 'CART_PRICE_EDIT', 'Sales', ?, ?, ?)"
                    )->execute([
                        $userId, $saleId,
                        "Cart price edited on invoice #{$invoiceNumber}: '{$piAudit['product_name']}' Rs. "
                            . number_format((float)$piAudit['original_unit_price'], 2)
                            . ' -> Rs. ' . number_format((float)$piAudit['edited_unit_price'], 2)
                            . ' x ' . $piAudit['quantity'],
                        $request->getClientIp(),
                    ]);
                }
            }

            if ($creditLimitOverrideUsed) {
                // Direct insert (not Auth::logAudit, which swallows
                // failures) so the override audit is part of this
                // transaction and rolls back with the sale.
                $pdo->prepare(
                    "INSERT INTO audit_logs (user_id, action, module, record_id, details, ip_address)
                     VALUES (?, 'CREDIT_LIMIT_OVERRIDE', 'Sales', ?, ?, ?)"
                )->execute([
                    $userId, $saleId,
                    "ADMIN overrode credit limit Rs. " . number_format($creditLimit, 2)
                        . " for invoice #{$invoiceNumber}. Reason: {$creditOverrideReason}",
                    $request->getClientIp(),
                ]);
            }

            Database::commit();
            // M-25: the invoice row is committed and visible, so the
            // next allocator's MAX(sequence)+1 cannot reuse this
            // number; free the named lock now instead of holding it
            // until the connection closes at request end.
            self::releaseInvoiceNumberLock($pdo, $invoiceNumber);
            if ($phoneLock !== null) {
                $pdo->prepare("SELECT RELEASE_LOCK(?)")->execute([$phoneLock]);
                $phoneLock = null;
            }

            // SEC-16: bill header uses the sale branch's own
            // phone/address (settings fallback in the UI).
            $branchContactStmt = $pdo->prepare('SELECT name, address, phone FROM branches WHERE id = ?');
            $branchContactStmt->execute([$branchId]);
            $branchContact = $branchContactStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            Response::success([
                'sale_id'        => $saleId,
                'branch_id'      => $branchId,
                'branch_name'    => $branchContact['name'] ?? null,
                'branch_address' => $branchContact['address'] ?? null,
                'branch_phone'   => $branchContact['phone'] ?? null,
                'customer_id'    => $customerId,
                'customer_name'  => $resolvedCustomerName,
                'customer_phone' => $resolvedCustomerPhone,
                'customer_created' => $customerCreated,
                'invoice_number' => $invoiceNumber,
                'grand_total'    => $grandTotal,
                'paid_amount'    => $paidAmount,
                'tendered_amount' => $tenderedAmount,
                'change_amount'  => $changeAmount,
                'tax_amount'     => $taxAmount,
                'tax_rate'       => $taxRate,
                'due_amount'     => $dueAmount,
                'payment_status' => $paymentStatus,
                'delivery_status' => $deliveryStatus,
                'delivered_quantity' => round($totalDeliveredQty, 2),
                'remaining_quantity' => round($totalRemainingQty, 2),
                'idempotent_replay' => false,
                'advance_applied' => $advanceApplied,
                'advance_remaining' => $advanceRemaining,
                'cogs_total'     => (($session['role'] ?? '') === 'ADMIN') ? round($cogsTotal, 2) : 0.0,
                // Presented gross_profit excludes the loading fee
                // (mazdoor amanat): it equals line_profit_total.
                'gross_profit'   => (($session['role'] ?? '') === 'ADMIN')
                    ? round($grossProfit - $loadingFee, 2) : 0.0,
                'line_profit_total' => (($session['role'] ?? '') === 'ADMIN')
                    ? round($grossProfit - $loadingFee, 2) : 0.0,
                'loading_fee_income' => $loadingFee,
                'items'          => $saleItemSummaries,
            ], "Invoice #{$invoiceNumber} created successfully!", 201);
        } catch (\Throwable $e) {
            Database::rollBack();
            // Rolled back: no sale row carries the number, so freeing
            // the allocation lock lets the next bill reuse the
            // sequence (no gap, no duplicate).
            self::releaseInvoiceNumberLock($pdo, $invoiceNumber);
            if ($phoneLock !== null) {
                try {
                    $pdo->prepare("SELECT RELEASE_LOCK(?)")->execute([$phoneLock]);
                } catch (\Throwable $ignored) {
                }
                $phoneLock = null;
            }
            // Lost idempotency race: the concurrent request with the
            // same key committed first and our insert hit the unique
            // index. Return that original invoice, not an error.
            if ($idempotencyKey !== null && self::isUniqueViolation($e)) {
                $existingSale = self::findSaleByIdempotencyKey($pdo, $idempotencyKey);
                if ($existingSale !== null) {
                    Idempotency::assertHashMatches($existingSale['idempotency_request_hash'] ?? null, $idempotencyHash);
                    if ((int)($existingSale['branch_id'] ?? 0) !== $branchId) {
                        Response::error('Idempotency-Key has already been used for a sale in another branch.', 409);
                        return;
                    }
                    self::saleReplayResponse($pdo, $existingSale, $session);
                    return;
                }
            }
            $msg = $e->getMessage();
            foreach (['MOBILE_REQUIRED:', 'CUSTOMER_NAME_REQUIRED:', 'ZERO_PRICE:', 'EDITED_PRICE:', 'STALE_QUOTE:'] as $prefix) {
                if (str_contains($msg, $prefix)) {
                    Response::error(trim(str_replace($prefix, '', $msg)), 422);
                    return;
                }
            }
            if (str_contains($msg, 'MOBILE_LOCK:')) {
                Response::error(trim(str_replace('MOBILE_LOCK:', '', $msg)), 409);
                return;
            }
            if (str_contains($msg, 'OPEN_SHIFT_REQUIRED:')) {
                Response::error(trim(str_replace('OPEN_SHIFT_REQUIRED:', '', $msg)), 409);
                return;
            }
            if (str_contains($msg, 'CREDIT_OVERRIDE_FORBIDDEN:')) {
                Response::error(trim(str_replace('CREDIT_OVERRIDE_FORBIDDEN:', '', $msg)), 403);
                return;
            }
            // S-07: cashier edited-price floor breach is a 403
            // (permission), unlike a non-numeric/negative edited
            // price above, which stays 422.
            foreach (['WHOLESALE_FORBIDDEN:', 'DISCOUNT_CAP:', 'EDITED_PRICE_FORBIDDEN:'] as $prefix) {
                if (str_contains($msg, $prefix)) {
                    Response::error(trim(str_replace($prefix, '', $msg)), 403);
                    return;
                }
            }
            if (str_contains($msg, 'CREDIT_LIMIT_EXCEEDED:')) {
                Response::error(trim(str_replace('CREDIT_LIMIT_EXCEEDED:', '', $msg)), 422);
                return;
            }
            $known = ['Insufficient stock', 'Insufficient branch stock',
                      'Price mismatch', 'Invalid discount',
                      'Invalid shift', 'Discount cannot',
                      'Paid amount cannot', 'Sale total cannot', 'valid product',
                      'Walk-in customers cannot', 'not found in catalog', 'not found.',
                      'Delivered quantity', 'Invalid delivered quantity',
                      'cannot be sold'];
            foreach ($known as $needle) {
                if (str_contains($msg, $needle)) {
                    Response::error($msg, 422);
                    return;
                }
            }
            error_log('Failed to create sale: ' . $msg);
            Response::error('Failed to create sale. Please try again.', 500);
        }
    }


    /**
     * POST /api/sales/quote-price — Stage G expected batch price for the
     * POS cart. Read-only: prices each line from the FIFO batches that
     * would be consumed (each batch at its own tier price) without
     * consuming stock. Cost is never exposed to cashiers.
     */
    public function quotePrice(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $branchId = (int)$session['branchId'];
        $items = $request->body('items', []);
        if (empty($items) || !is_array($items)) {
            Response::error('At least one item is required.', 422);
            return;
        }
        $pdo = Database::getConnection();
        $prodStmt = $pdo->prepare(
            "SELECT id, name, selling_price, wholesale_price, status FROM products WHERE id = ?"
        );
        $reservedByProduct = [];
        $quoted = [];
        foreach ($items as $item) {
            $pId = (int)($item['product_id'] ?? 0);
            $qtyRaw = $item['quantity'] ?? 0;
            $qty = is_numeric($qtyRaw) ? (float)$qtyRaw : 0.0;
            if ($pId <= 0 || $qty <= 0
                || abs($qty - round($qty, 2)) > 0.0000001) {
                Response::error('Each item needs a valid product and positive quantity with at most 2 decimal places.', 422);
                return;
            }
            $qty = round($qty, 2);
            $prodStmt->execute([$pId]);
            $prod = $prodStmt->fetch(PDO::FETCH_ASSOC);
            if (!$prod) {
                Response::error("Product ID #{$pId} not found in catalog.", 422);
                return;
            }
            if (($prod['status'] ?? 'active') !== 'active') {
                Response::error("'{$prod['name']}' is {$prod['status']} and cannot be sold.", 422);
                return;
            }
            $tier = strtolower(trim((string)($item['price_tier'] ?? 'retail'))) === 'wholesale'
                ? 'wholesale' : 'retail';
            if ($tier === 'wholesale' && !Policy::isAdmin($session)) {
                Response::error('Wholesale price sirf ADMIN de sakta hai. (Wholesale pricing is ADMIN-only.)', 403);
                return;
            }
            $reservedQty = $reservedByProduct[$pId] ?? 0.0;
            $quote = InventoryBatchHelper::quoteBatchPricing(
                $pdo, $pId, $branchId, $qty, $tier,
                round((float)$prod['selling_price'], 2),
                round((float)($prod['wholesale_price'] ?? 0), 2),
                $reservedQty, false
            );
            $reservedByProduct[$pId] = round($reservedQty + $qty, 2);
            $quoted[] = [
                'product_id' => $pId,
                'quantity' => $qty,
                'price_tier' => $tier,
                'unit_price' => $quote['weighted_unit_price'],
                'line_revenue' => $quote['revenue'],
                'layers' => array_map(static fn($l) => [
                    'batch_id' => $l['batch_id'],
                    'quantity' => $l['quantity'],
                    'unit_price' => $l['unit_price'],
                ], $quote['layers']),
            ];
        }
        Response::success(['items' => $quoted]);
    }

    /**
     * GET /api/sales/lookup/{code} — find invoice by invoice_number or numeric id.
     * Branch isolation identical to show().
     */
    public function lookup(Request $request, array $params = []): void
    {
        Auth::requireAuth($request);
        $code = trim(urldecode((string)($params['code'] ?? '')));
        if ($code === '') {
            Response::error('Invoice code is required.', 422);
            return;
        }
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("SELECT id FROM sales WHERE invoice_number = ? OR id = ? ORDER BY (invoice_number = ?) DESC LIMIT 1");
        $stmt->execute([$code, ctype_digit($code) ? (int)$code : 0, $code]);
        $id = $stmt->fetchColumn();
        if (!$id) {
            Response::error('Sale invoice not found.', 404);
            return;
        }
        $this->show($request, ['id' => (int)$id]);
    }



    /**
     * M-25: release the invoice-number named lock taken by
     * InvoiceHelper::generateInvoiceNumber(), whose name is
     * doc_number_<lowercase prefix>_<YYYYMMDD> (see InvoiceHelper).
     * The name is derived from the allocated number itself, so a
     * mid-request invoice_prefix setting change cannot make us
     * release the wrong lock. Call ONLY after commit (number is
     * visible, MAX+1 cannot reuse it) or after rollback (no row
     * carries it) — never while the insert is uncommitted. Failure
     * is harmless: MySQL frees named locks at connection close,
     * which was the pre-M-25 behaviour.
     */
    private static function releaseInvoiceNumberLock(PDO $pdo, ?string $invoiceNumber): void
    {
        if ($invoiceNumber === null
            || preg_match('/^(.+)-(\d{8})-\d+$/', $invoiceNumber, $m) !== 1) {
            return;
        }
        try {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')
                ->execute(['doc_number_' . strtolower($m[1]) . '_' . $m[2]]);
        } catch (\Throwable $ignored) {
        }
    }

    private static function isUniqueViolation(\Throwable $e): bool
    {
        if ((string)$e->getCode() === '23000') {
            return true;
        }
        return $e instanceof \PDOException
            && isset($e->errorInfo[1]) && (int)$e->errorInfo[1] === 1062;
    }

    private static function findSaleByIdempotencyKey(PDO $pdo, string $key): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM sales WHERE idempotency_key = ? LIMIT 1');
        $stmt->execute([$key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Replay response for a double-submitted sale create. */
    private static function saleReplayResponse(PDO $pdo, array $sale, array $session): void
    {
        $custStmt = $pdo->prepare('SELECT name, phone FROM customers WHERE id = ?');
        $custStmt->execute([(int)$sale['customer_id']]);
        $customer = $custStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';
        $itemsStmt = $pdo->prepare(
            'SELECT id, product_id, quantity, unit_cost, unit_price, order_discount_allocated,
                    line_total, line_profit, delivered_quantity, remaining_quantity
             FROM sale_items WHERE sale_id = ? ORDER BY id ASC'
        );
        $itemsStmt->execute([(int)$sale['id']]);
        $items = [];
        $totalDeliveredQty = 0.0;
        $totalRemainingQty = 0.0;
        foreach ($itemsStmt->fetchAll(PDO::FETCH_ASSOC) as $it) {
            $totalDeliveredQty += (float)($it['delivered_quantity'] ?? 0);
            $totalRemainingQty += (float)($it['remaining_quantity'] ?? 0);
            // L-17 receipt/replay reconciliation: same per-item
            // fields the original 201 response carried (profit/
            // COGS ADMIN-only, as there), so a replayed receipt
            // prints the same breakdown as the first attempt.
            $items[] = [
                'sale_item_id' => (int)$it['id'],
                'product_id' => (int)$it['product_id'],
                'quantity' => (float)$it['quantity'],
                'unit_price' => (float)$it['unit_price'],
                'line_revenue' => (float)$it['line_total'],
                'order_discount_allocated' => (float)($it['order_discount_allocated'] ?? 0),
                'line_profit' => $isAdmin ? (float)$it['line_profit'] : 0.0,
                'line_cogs' => $isAdmin ? round((float)$it['quantity'] * (float)$it['unit_cost'], 2) : 0.0,
                'delivered_quantity' => $it['delivered_quantity'] !== null ? (float)$it['delivered_quantity'] : null,
                'remaining_quantity' => $it['remaining_quantity'] !== null ? (float)$it['remaining_quantity'] : null,
            ];
        }
        $branchStmt = $pdo->prepare('SELECT name, address, phone FROM branches WHERE id = ?');
        $branchStmt->execute([(int)($sale['branch_id'] ?? 0)]);
        $branchContact = $branchStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        Response::success([
            'sale_id' => (int)$sale['id'],
            'branch_id' => (int)($sale['branch_id'] ?? 0),
            'branch_name' => $branchContact['name'] ?? null,
            'branch_address' => $branchContact['address'] ?? null,
            'branch_phone' => $branchContact['phone'] ?? null,
            'customer_id' => (int)$sale['customer_id'],
            'customer_name' => (string)($customer['name'] ?? ''),
            'customer_phone' => PhoneNumber::normalizePkMobile((string)($customer['phone'] ?? '')),
            'customer_created' => false,
            'invoice_number' => (string)$sale['invoice_number'],
            'status' => (string)($sale['status'] ?? 'COMPLETED'),
            'grand_total' => (float)$sale['grand_total'],
            'net_total' => (float)($sale['net_total'] ?? $sale['grand_total']),
            'paid_amount' => (float)$sale['paid_amount'],
            'tendered_amount' => (float)($sale['tendered_amount'] ?? 0),
            'change_amount' => (float)($sale['change_amount'] ?? 0),
            'tax_amount' => (float)($sale['tax_amount'] ?? 0),
            'due_amount' => (float)$sale['due_amount'],
            'payment_status' => (string)$sale['payment_status'],
            'delivery_status' => (string)($sale['delivery_status'] ?? 'DELIVERED'),
            'delivered_quantity' => round($totalDeliveredQty, 2),
            'remaining_quantity' => round($totalRemainingQty, 2),
            // Not stored per sale and not safely separable from
            // later khata allocations to this invoice, so a replay
            // cannot reconstruct the advance split; totals above
            // (paid/due) already include it.
            'advance_applied' => 0.0,
            'advance_remaining' => 0.0,
            'cogs_total' => $isAdmin ? (float)($sale['cogs_total'] ?? 0) : 0.0,
            'gross_profit' => $isAdmin ? round((float)($sale['gross_profit'] ?? 0) - (float)($sale['loading_fee'] ?? 0), 2) : 0.0,
            'line_profit_total' => $isAdmin ? round((float)($sale['gross_profit'] ?? 0) - (float)($sale['loading_fee'] ?? 0), 2) : 0.0,
            'loading_fee_income' => (float)($sale['loading_fee'] ?? 0),
            'items' => $items,
            'idempotent_replay' => true,
        ], "Invoice #{$sale['invoice_number']} already recorded. Returning the original invoice.", 200);
    }

    private static function findReturnByIdempotencyKey(PDO $pdo, string $key): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM sales_returns WHERE idempotency_key = ? LIMIT 1');
        $stmt->execute([$key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Replay response for a double-submitted sales return. */
    private static function returnReplayResponse(array $ret): void
    {
        Response::success([
            'return_id' => (int)$ret['id'],
            'return_number' => (string)$ret['return_number'],
            'sale_id' => (int)$ret['sale_id'],
            'total_refund_amount' => (float)$ret['total_refund_amount'],
            'cash_refund_amount' => (float)$ret['cash_refund_amount'],
            'external_refund_amount' => (float)($ret['external_refund_amount'] ?? 0),
            'external_refund_reference' => $ret['external_refund_reference'] ?? null,
            'ledger_credit' => (float)$ret['ledger_credit_amount'],
            'refund_type' => (string)$ret['refund_type'],
            'refund_shift_id' => isset($ret['shift_id']) && $ret['shift_id'] !== null ? (int)$ret['shift_id'] : null,
            'idempotent_replay' => true,
        ], "Return #{$ret['return_number']} already recorded. Returning the original return.", 200);
    }

    /** Parse a signed DECIMAL string into integer cents (void money). */
    private static function voidCents(mixed $value): int
    {
        $value = trim((string)($value ?? '0'));
        $negative = str_starts_with($value, '-');
        if ($negative || str_starts_with($value, '+')) {
            $value = substr($value, 1);
        }
        $parts = explode('.', $value, 2);
        $cents = ((int)($parts[0] === '' ? '0' : $parts[0])) * 100;
        if (isset($parts[1])) {
            $cents += (int)str_pad(substr($parts[1], 0, 2), 2, '0');
        }
        return $negative ? -$cents : $cents;
    }

    private static function voidDecimal(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $abs = abs($cents);
        return $sign . intdiv($abs, 100) . '.' . str_pad((string)($abs % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * BIZ-01: how much of this sale was actually handed over.
     *
     * Voiding restores the FULL sold quantity to stock, so goods that
     * left the shop must be confirmed back before voiding — otherwise
     * the void invents phantom stock. Confirmation is therefore
     * required when any delivered quantity is > 0 (a partial delivery
     * confirms the delivered portion; the undelivered remainder never
     * left), and not required for a purely pending sale.
     *
     * Per line: stored delivered_quantity wins; a legacy NULL derives
     * from sold - returned - remaining, and when remaining is also
     * NULL the line is assumed delivered (fail-safe: an extra
     * confirmation, never phantom stock). A DELIVERED status also
     * requires confirmation even if the recorded quantities say 0, so
     * a stale quantity can never bypass the guard.
     *
     * @return array{delivered_quantity: float, total_quantity: float,
     *               requires_goods_received: bool}
     */
    private static function saleVoidDelivery(PDO $pdo, array $sale, bool $lockRows): array
    {
        $stmt = $pdo->prepare(
            'SELECT quantity, returned_quantity, remaining_quantity, delivered_quantity
             FROM sale_items WHERE sale_id = ? ORDER BY id ASC'
            . ($lockRows ? ' FOR UPDATE' : '')
        );
        $stmt->execute([(int)$sale['id']]);
        $deliveredQty = 0.00;
        $totalQty = 0.00;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
            $sold = max(0.00, (float)$item['quantity']);
            $returned = max(0.00, (float)($item['returned_quantity'] ?? 0));
            if ($item['delivered_quantity'] !== null) {
                $delivered = (float)$item['delivered_quantity'];
            } elseif ($item['remaining_quantity'] !== null) {
                $delivered = $sold - $returned - (float)$item['remaining_quantity'];
            } else {
                $delivered = $sold - $returned;
            }
            $totalQty = round($totalQty + $sold, 2);
            $deliveredQty = round($deliveredQty + max(0.00, min($sold, $delivered)), 2);
        }
        return [
            'delivered_quantity' => $deliveredQty,
            'total_quantity' => $totalQty,
            'requires_goods_received' => $deliveredQty > 0.001
                || strtoupper(trim((string)($sale['delivery_status'] ?? ''))) === 'DELIVERED',
        ];
    }

    /**
     * Sale-void money breakdown (Stage 2). Identity, in cents:
     *   grand_total = C + A + D
     *   C = checkout money: customer_payments with branch_id NULL linked
     *       to this sale (written at checkout; advance applied at
     *       checkout is NOT here, it is an allocation from an earlier
     *       khata payment). Refunded to the customer on void; the cash
     *       part leaves the void shift's drawer, the rest is an external
     *       (bank/card/cheque/wallet) refund with a reference.
     *   A = net khata allocations targeting this sale (each ALLOCATION
     *       amount minus the SUM of REVERSAL amounts pointing at it; a
     *       partially reversed allocation counts only its remaining
     *       net). Covers advance consumed at checkout and later
     *       settlements. On void each remaining net gets a REVERSAL
     *       row, so the payments stay COMPLETED and the money becomes
     *       customer advance again.
     *   D = sales.due_amount still unpaid; cancelled on void.
     * paid_amount must equal C + A. Any mismatch over 1 cent, any
     * sales_returns row, an unknown branch, a reversed/credit-method
     * checkout payment, or customer totals too small to unwind is a
     * blocker (409) for manual review. Legacy exception: quotation
     * conversions before the checkout-payment fix recorded paid_amount
     * with no checkout payment row; when NO checkout row exists, the
     * paid_amount not covered by allocations is treated as checkout
     * money (refund by sales.payment_method), so those bills can void.
     * Conversions now write a real checkout payment row.
     */
    private static function saleVoidBreakdown(PDO $pdo, array $sale, bool $lockRows): array
    {
        $saleId = (int)$sale['id'];
        $blockers = [];
        $addBlocker = static function (string $code, string $message) use (&$blockers): void {
            $blockers[] = ['code' => $code, 'message' => $message];
        };

        $retStmt = $pdo->prepare('SELECT COUNT(*) FROM sales_returns WHERE sale_id = ?');
        $retStmt->execute([$saleId]);
        $returnsCount = (int)$retStmt->fetchColumn();
        if ($returnsCount > 0) {
            $addBlocker('returns_exist', 'This sale has sales returns and cannot be voided. Use the returns process instead.');
        }
        if (($sale['branch_id'] ?? null) === null) {
            $addBlocker('branch_unknown', 'This sale has no branch recorded, so its stock and cash cannot be restored safely. Correct the branch first.');
        }

        if (($sale['status'] ?? 'COMPLETED') === 'VOID') {
            $addBlocker('already_void', 'This sale has already been voided.');
            return [
                'grand_cents' => self::voidCents($sale['grand_total'] ?? '0'),
                'checkout_cents' => self::voidCents($sale['void_checkout_refund'] ?? '0'),
                'cash_cents' => self::voidCents($sale['void_cash_refund'] ?? '0'),
                'external_cents' => self::voidCents($sale['void_checkout_refund'] ?? '0')
                    - self::voidCents($sale['void_cash_refund'] ?? '0'),
                'advance_cents' => self::voidCents($sale['void_advance_restored'] ?? '0'),
                'due_cents' => self::voidCents($sale['void_due_cancelled'] ?? '0'),
                'allocations' => [],
                'returns_count' => $returnsCount,
                'blockers' => $blockers,
            ];
        }

        // C: checkout payments (branch NULL, linked to this sale).
        $checkoutStmt = $pdo->prepare(
            'SELECT id, customer_id, amount, payment_method, status
             FROM customer_payments
             WHERE sale_id = ? AND branch_id IS NULL
             ORDER BY id ASC' . ($lockRows ? ' FOR UPDATE' : '')
        );
        $checkoutStmt->execute([$saleId]);
        $checkoutCents = 0;
        $cashCents = 0;
        $checkoutRows = $checkoutStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($checkoutRows as $payment) {
            if (($payment['status'] ?? '') !== 'COMPLETED') {
                $addBlocker('checkout_payment_reversed', 'A checkout payment for this sale is not COMPLETED, so the sale cannot be voided automatically.');
                continue;
            }
            if ((int)$payment['customer_id'] !== (int)$sale['customer_id']) {
                $addBlocker('checkout_customer_mismatch', 'A checkout payment for this sale belongs to another customer. Please review manually.');
                continue;
            }
            $cents = self::voidCents($payment['amount']);
            $method = trim((string)$payment['payment_method']);
            if (strcasecmp($method, 'Cash') === 0) {
                $cashCents += $cents;
            } elseif (in_array(strtolower($method), ['card', 'bank', 'bank transfer', 'easypaisa/jazzcash', 'easypaisa', 'jazzcash', 'cheque', 'check'], true)) {
                // External refund, reference required at void time.
            } else {
                $addBlocker('checkout_method_not_refundable', "Checkout payment method '{$method}' is not refundable money, so this sale cannot be voided automatically.");
                continue;
            }
            $checkoutCents += $cents;
        }

        // A: net allocations (ALLOCATION amount minus the SUM of
        // REVERSAL amounts pointing at it; a partially reversed
        // allocation contributes only its remaining net).
        $allocStmt = $pdo->prepare(
            "SELECT a.id, a.payment_id, a.customer_id, a.branch_id,
                    a.amount - COALESCE(r.reversed_amount, 0) AS net_amount,
                    cp.status AS payment_status
             FROM customer_payment_allocations a
             INNER JOIN customer_payments cp ON cp.id = a.payment_id
             LEFT JOIN (
                 SELECT reversal_of_allocation_id, SUM(amount) AS reversed_amount
                 FROM customer_payment_allocations
                 WHERE entry_type = 'REVERSAL'
                 GROUP BY reversal_of_allocation_id
             ) r ON r.reversal_of_allocation_id = a.id
             WHERE a.sale_id = ? AND a.entry_type = 'ALLOCATION'
             ORDER BY a.id ASC"
        );
        $allocStmt->execute([$saleId]);
        $allocations = [];
        $advanceCents = 0;
        $paymentIds = [];
        foreach ($allocStmt->fetchAll(PDO::FETCH_ASSOC) as $allocation) {
            $netCents = self::voidCents($allocation['net_amount']);
            if ($netCents < 0) {
                $addBlocker('allocation_over_reversed', 'An allocation on this sale has been reversed by more than its amount. Please review the customer ledger manually.');
                continue;
            }
            if ($netCents === 0) {
                continue; // Fully reversed already; no advance left in it.
            }
            // The void REVERSAL row reverses only this remaining net.
            $allocation['amount'] = self::voidDecimal($netCents);
            $allocations[] = $allocation;
            $advanceCents += $netCents;
            $paymentIds[(int)$allocation['payment_id']] = true;
            if (($allocation['payment_status'] ?? '') !== 'COMPLETED') {
                $addBlocker('allocation_payment_not_completed', 'A payment allocated to this sale is not COMPLETED. Please review the customer ledger manually.');
            }
            if ((int)$allocation['customer_id'] !== (int)$sale['customer_id']
                || ($sale['branch_id'] !== null && (int)$allocation['branch_id'] !== (int)$sale['branch_id'])) {
                $addBlocker('allocation_scope_mismatch', 'An allocation on this sale belongs to another customer or branch. Please review manually.');
            }
        }
        if ($lockRows && $paymentIds !== []) {
            $ids = array_keys($paymentIds);
            sort($ids);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $lockStmt = $pdo->prepare(
                "SELECT id FROM customer_payments WHERE id IN ({$placeholders}) ORDER BY id ASC FOR UPDATE"
            );
            $lockStmt->execute($ids);
            $lockStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        $grandCents = self::voidCents($sale['grand_total']);
        $dueCents = self::voidCents($sale['due_amount']);
        $paidCents = self::voidCents($sale['paid_amount']);

        // Legacy quotation-converted sales: paid_amount was recorded
        // with no checkout customer_payments row. Only when no checkout
        // row exists at all, treat the paid portion not covered by
        // khata allocations as checkout money, refunded by the sale's
        // payment_method exactly like a checkout payment. If a checkout
        // row exists, it alone is C and any shortfall stays a 409.
        if ($checkoutRows === [] && $paidCents > $advanceCents) {
            $legacyCents = $paidCents - $advanceCents;
            $method = trim((string)($sale['payment_method'] ?? ''));
            if (strcasecmp($method, 'Cash') === 0) {
                $cashCents += $legacyCents;
                $checkoutCents += $legacyCents;
            } elseif (in_array(strtolower($method), ['card', 'bank', 'bank transfer', 'easypaisa/jazzcash', 'easypaisa', 'jazzcash', 'cheque', 'check'], true)) {
                $checkoutCents += $legacyCents;
            } else {
                $addBlocker('checkout_method_not_refundable', "Sale payment method '{$method}' is not refundable money, so this sale cannot be voided automatically.");
            }
        }
        if (abs($grandCents - ($checkoutCents + $advanceCents + $dueCents)) > 1
            || abs($paidCents - ($checkoutCents + $advanceCents)) > 1) {
            $addBlocker('money_identity_mismatch', sprintf(
                'Sale money does not reconcile (bill Rs. %s, checkout Rs. %s, khata allocations Rs. %s, due Rs. %s), so it cannot be voided automatically. Please review manually.',
                number_format($grandCents / 100, 2), number_format($checkoutCents / 100, 2),
                number_format($advanceCents / 100, 2), number_format($dueCents / 100, 2)
            ));
        }

        // Stored customer totals must be large enough to unwind:
        // total_purchases -= grand, total_paid -= C (advance money stays
        // paid), outstanding_balance -= D (A becomes advance, it does
        // not reopen as due because the debt itself is cancelled).
        $custStmt = $pdo->prepare(
            'SELECT total_purchases, total_paid, outstanding_balance FROM customers WHERE id = ?'
        );
        $custStmt->execute([(int)$sale['customer_id']]);
        $customer = $custStmt->fetch(PDO::FETCH_ASSOC);
        if (!$customer
            || self::voidCents($customer['total_purchases']) < $grandCents - 1
            || self::voidCents($customer['total_paid']) < $checkoutCents - 1
            || self::voidCents($customer['outstanding_balance']) < $dueCents - 1) {
            $addBlocker('customer_totals_inconsistent', 'Customer totals are smaller than this sale, so the ledger is inconsistent. Please review the customer ledger manually before voiding.');
        }

        return [
            'grand_cents' => $grandCents,
            'checkout_cents' => $checkoutCents,
            'cash_cents' => $cashCents,
            'external_cents' => $checkoutCents - $cashCents,
            'advance_cents' => $advanceCents,
            'due_cents' => $dueCents,
            'allocations' => $allocations,
            'returns_count' => $returnsCount,
            'blockers' => $blockers,
        ];
    }

    /**
     * M-02: Balance Payable (billed fees on non-void bills minus
     * ACTIVE mazdoor payments, billed basis per owner decision)
     * must never go negative silently. Returns a clear error
     * message when removing $reduction of billed fee from the
     * branch would drive it below zero — i.e. the mazdoor has
     * already been paid against fees that would disappear — or
     * null when the change is safe. Locks the branch row so a
     * concurrent mazdoor payment cannot race the check (the
     * payment endpoint locks the same row).
     */
    private static function loadingPayableBlocker(
        PDO $pdo, ?int $branchId, float $reduction, string $action
    ): ?string {
        if ($branchId === null || $reduction <= 0.005) {
            return null;
        }
        $branchStmt = $pdo->prepare('SELECT id FROM branches WHERE id = ? FOR UPDATE');
        $branchStmt->execute([$branchId]);
        if (!$branchStmt->fetchColumn()) {
            return null;
        }
        $billedStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(COALESCE(loading_fee, 0)), 0) FROM sales
             WHERE branch_id = ? AND status <> 'VOID'"
        );
        $billedStmt->execute([$branchId]);
        $billed = round((float)$billedStmt->fetchColumn(), 2);
        $paid = 0.00;
        $tableExists = (bool)$pdo->query(
            "SHOW TABLES LIKE 'loading_fee_payments'"
        )->fetchColumn();
        if ($tableExists) {
            $paidStmt = $pdo->prepare(
                "SELECT COALESCE(SUM(amount), 0) FROM loading_fee_payments
                 WHERE branch_id = ? AND status = 'ACTIVE'"
            );
            $paidStmt->execute([$branchId]);
            $paid = round((float)$paidStmt->fetchColumn(), 2);
        }
        $payableAfter = round($billed - $paid - $reduction, 2);
        if ($payableAfter >= -0.005) {
            return null;
        }
        return 'Cannot ' . $action . ': mazdoor ko pehle hi Rs. '
            . number_format($paid, 2)
            . ' loading fee di ja chuki hai, aur is change ke baad Balance Payable Rs. '
            . number_format($payableAfter, 2)
            . ' (negative) ho jayega. Pehle Loading/Unloading section mein mazdoor payment void karein (ADMIN, shift open ho to), ya fee utni hi rakhein jitni mazdoor ko di ja chuki hai. '
            . '(The mazdoor has already been paid Rs. ' . number_format($paid, 2)
            . ' against billed loading fees of Rs. ' . number_format($billed, 2)
            . '; this change would make Balance Payable negative. Void the mazdoor payment first, or keep the fee.)';
    }

    /** Shift blockers for a cash void refund, shared by preview/void. */
    private static function saleVoidShiftBlockers(PDO $pdo, array $session, array $sale, int $cashCents): array
    {
        if ($cashCents <= 0 || ($sale['branch_id'] ?? null) === null) {
            return [];
        }
        if ((int)$session['branchId'] !== (int)$sale['branch_id']) {
            return [[
                'code' => 'session_branch_mismatch',
                'message' => 'Cash refund must be paid from the sale branch. Switch to that branch first.',
            ]];
        }
        $stmt = $pdo->prepare(
            "SELECT id FROM cash_drawer_shifts
             WHERE status = 'OPEN' AND branch_id = ? AND cashier_id = ?
             ORDER BY opened_at DESC, id DESC LIMIT 1"
        );
        $stmt->execute([(int)$sale['branch_id'], (int)$session['userId']]);
        if (!$stmt->fetchColumn()) {
            return [[
                'code' => 'no_open_shift',
                'message' => 'Open your cash drawer shift in the sale branch before voiding: the cash refund is paid out of that shift.',
            ]];
        }
        return [];
    }

    /**
     * GET /api/sales/{id}/void-preview (ADMIN only)
     * Breakdown + blockers for the void confirmation screen.
     */
    public function voidPreview(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $saleId = (int)($params['id'] ?? 0);
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT * FROM sales WHERE id = ?');
        $stmt->execute([$saleId]);
        $sale = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$sale) {
            Response::error('Sale invoice not found.', 404);
            return;
        }
        $b = self::saleVoidBreakdown($pdo, $sale, false);
        $delivery = self::saleVoidDelivery($pdo, $sale, false);
        $blockers = array_merge(
            $b['blockers'],
            self::saleVoidShiftBlockers($pdo, $session, $sale, $b['cash_cents'])
        );
        // M-02: surface the mazdoor-paid blocker in preview too.
        if (($sale['status'] ?? 'COMPLETED') !== 'VOID') {
            $loadingBlocker = self::loadingPayableBlocker(
                $pdo,
                ($sale['branch_id'] ?? null) !== null ? (int)$sale['branch_id'] : null,
                round((float)($sale['loading_fee'] ?? 0), 2),
                'void this sale'
            );
            if ($loadingBlocker !== null) {
                $blockers[] = ['code' => 'loading_fee_paid', 'message' => $loadingBlocker];
            }
        }
        Response::success([
            'sale_id' => $saleId,
            'invoice_number' => (string)$sale['invoice_number'],
            'status' => (string)($sale['status'] ?? 'COMPLETED'),
            'branch_id' => $sale['branch_id'] !== null ? (int)$sale['branch_id'] : null,
            'delivery_status' => (string)$sale['delivery_status'],
            'grand_total' => $b['grand_cents'] / 100,
            'checkout_refund' => $b['checkout_cents'] / 100,
            'cash_refund' => $b['cash_cents'] / 100,
            'external_refund' => $b['external_cents'] / 100,
            'advance_restored' => $b['advance_cents'] / 100,
            'due_cancelled' => $b['due_cents'] / 100,
            'returns_count' => $b['returns_count'],
            // BIZ-01: confirmation is required when goods were handed
            // over (delivered qty > 0), not when delivery is pending.
            'delivered_quantity' => $delivery['delivered_quantity'],
            'total_quantity' => $delivery['total_quantity'],
            'requires_goods_received' => $delivery['requires_goods_received'],
            'requires_refund_reference' => $b['external_cents'] > 0,
            'requires_open_shift' => $b['cash_cents'] > 0,
            'session_branch_matches' => $sale['branch_id'] !== null
                && (int)$session['branchId'] === (int)$sale['branch_id'],
            'blockers' => $blockers,
            'can_void' => $blockers === [],
        ]);
    }

    /**
     * POST /api/sales/{id}/void (ADMIN only, single transaction)
     *
     * Body: reason (mandatory, <=500), goods_received (must be true when
     * any quantity was delivered — BIZ-01; a partial delivery confirms
     * the delivered portion, a purely pending sale needs no
     * confirmation), refund_reference (mandatory when part of the
     * checkout refund is non-cash).
     *
     * Unwind: checkout money C refunded (cash part out of the ADMIN's
     * current OPEN shift in the sale branch — session branch must equal
     * the sale branch for a cash refund — recorded on void_shift_id and
     * in that shift's cash_refunds; the original sale shift is never
     * rewritten), allocations A reversed back to advance (payments stay
     * COMPLETED), due D cancelled. Customer totals: purchases -= grand,
     * total_paid -= C, outstanding -= D. Stock returns to the original
     * batches at original cost/price (SALE_VOID audit rows), branch and
     * global stock restored. The sale row keeps grand_total/paid_amount/
     * COGS/profit as snapshot with status VOID, due_amount and net_total
     * zeroed; aggregations exclude VOID. A linked quotation stays
     * CONVERTED. Any failure rolls the whole void back.
     */
    public function voidSale(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $saleId = (int)($params['id'] ?? 0);
        $userId = (int)$session['userId'];

        $reason = trim((string)$request->body('reason', ''));
        if ($reason === '' || (function_exists('mb_strlen') ? mb_strlen($reason) : strlen($reason)) > 500) {
            Response::error('A void reason is required (at most 500 characters).', 422);
            return;
        }
        $refundReference = trim((string)$request->body('refund_reference', ''));
        if ((function_exists('mb_strlen') ? mb_strlen($refundReference) : strlen($refundReference)) > 100) {
            Response::error('Refund reference must be at most 100 characters.', 422);
            return;
        }
        $goodsReceivedRaw = $request->body('goods_received');
        $goodsReceived = $goodsReceivedRaw === true || $goodsReceivedRaw === 1
            || $goodsReceivedRaw === '1' || $goodsReceivedRaw === 'true';

        $pdo = Database::getConnection();
        // Customer row locks first (Stage 2B/2C lock order), so resolve
        // the sale's customer before the transaction, then re-read the
        // sale under lock inside it.
        $lookup = $pdo->prepare('SELECT customer_id FROM sales WHERE id = ?');
        $lookup->execute([$saleId]);
        $customerIdValue = $lookup->fetchColumn();
        if ($customerIdValue === false) {
            Response::error('Sale invoice not found.', 404);
            return;
        }
        $customerId = (int)$customerIdValue;

        Database::beginTransaction();
        try {
            $custLock = $pdo->prepare('SELECT id FROM customers WHERE id = ? FOR UPDATE');
            $custLock->execute([$customerId]);
            if (!$custLock->fetchColumn()) {
                throw new CustomerPaymentException('Customer not found.', 404);
            }
            $saleStmt = $pdo->prepare('SELECT * FROM sales WHERE id = ? FOR UPDATE');
            $saleStmt->execute([$saleId]);
            $sale = $saleStmt->fetch(PDO::FETCH_ASSOC);
            if (!$sale || (int)$sale['customer_id'] !== $customerId) {
                throw new CustomerPaymentException('Sale invoice not found.', 404);
            }
            if (($sale['status'] ?? 'COMPLETED') === 'VOID') {
                throw new CustomerPaymentException('This sale has already been voided.', 409);
            }
            $retCheck = $pdo->prepare('SELECT COUNT(*) FROM sales_returns WHERE sale_id = ?');
            $retCheck->execute([$saleId]);
            if ((int)$retCheck->fetchColumn() > 0) {
                throw new CustomerPaymentException(
                    'This sale has sales returns and cannot be voided. Use the returns process instead.',
                    409
                );
            }
            // BIZ-01: the void restores the full sold quantity to
            // stock, so any handed-over goods must be confirmed back
            // first. Checked under the sale/item locks inside the
            // transaction, so a delivery recorded concurrently cannot
            // slip past the guard.
            $delivery = self::saleVoidDelivery($pdo, $sale, true);
            if ($delivery['requires_goods_received'] && !$goodsReceived) {
                $partial = $delivery['delivered_quantity'] > 0.001
                    && $delivery['delivered_quantity'] + 0.001 < $delivery['total_quantity'];
                throw new CustomerPaymentException(
                    $partial
                        ? 'Confirm goods received: part of this sale was delivered ('
                            . rtrim(rtrim(number_format($delivery['delivered_quantity'], 2, '.', ''), '0'), '.')
                            . ' of '
                            . rtrim(rtrim(number_format($delivery['total_quantity'], 2, '.', ''), '0'), '.')
                            . '), so the delivered goods must be back in the shop before voiding. '
                            . 'Tick "Goods received back" and try again.'
                        : 'Confirm goods received: this sale was delivered, so the goods must be back in the shop before voiding. '
                            . 'Tick "Goods received back" and try again.',
                    422
                );
            }

            $b = self::saleVoidBreakdown($pdo, $sale, true);
            if ($b['blockers'] !== []) {
                throw new CustomerPaymentException($b['blockers'][0]['message'], 409);
            }
            // M-02: voiding removes this bill's loading fee from
            // billed fees; refuse if the mazdoor was already paid
            // against it (Balance Payable would go negative).
            $loadingBlocker = self::loadingPayableBlocker(
                $pdo,
                ($sale['branch_id'] ?? null) !== null ? (int)$sale['branch_id'] : null,
                round((float)($sale['loading_fee'] ?? 0), 2),
                'void this sale'
            );
            if ($loadingBlocker !== null) {
                throw new CustomerPaymentException($loadingBlocker, 409);
            }
            if ($b['external_cents'] > 0 && $refundReference === '') {
                throw new CustomerPaymentException(
                    'A refund_reference is required for the non-cash (bank/card/cheque/wallet) part of the checkout refund.',
                    422
                );
            }

            $branchId = (int)$sale['branch_id'];
            $voidShiftId = null;
            if ($b['cash_cents'] > 0) {
                if ((int)$session['branchId'] !== $branchId) {
                    throw new CustomerPaymentException(
                        'Forbidden: Cash refund must be paid from the sale branch. Switch to that branch first.',
                        403
                    );
                }
                $shiftStmt = $pdo->prepare(
                    "SELECT id FROM cash_drawer_shifts
                     WHERE status = 'OPEN' AND branch_id = ? AND cashier_id = ?
                     ORDER BY opened_at DESC, id DESC LIMIT 1 FOR UPDATE"
                );
                $shiftStmt->execute([$branchId, $userId]);
                $shiftIdValue = $shiftStmt->fetchColumn();
                if (!$shiftIdValue) {
                    throw new CustomerPaymentException(
                        'Open your cash drawer shift in the sale branch before voiding: the cash refund is paid out of that shift.',
                        409
                    );
                }
                $voidShiftId = (int)$shiftIdValue;
            }

            // Restore stock: original batch allocations per sale item at
            // full quantity, original cost/price, SALE_VOID audit rows.
            $itemsStmt = $pdo->prepare(
                'SELECT * FROM sale_items WHERE sale_id = ? ORDER BY id ASC FOR UPDATE'
            );
            $itemsStmt->execute([$saleId]);
            $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);
            // S-15 canonical lock order: product rows (then their
            // branch stock rows) in ASCENDING product_id, matching
            // sale store, before any batch restore. Locking in
            // sale-item order let a void and a sale/return with
            // reversed product order deadlock.
            $voidProductIds = array_values(array_unique(array_map(
                static fn($i) => (int)$i['product_id'], $items
            )));
            sort($voidProductIds);
            foreach ($voidProductIds as $voidPid) {
                $pdo->prepare('SELECT id FROM products WHERE id = ? FOR UPDATE')
                    ->execute([$voidPid]);
                $bsLock = $pdo->prepare(
                    'SELECT id FROM branch_stocks WHERE branch_id = ? AND product_id = ? FOR UPDATE'
                );
                $bsLock->execute([$branchId, $voidPid]);
                $bsLock->fetchColumn();
            }
            $cogsReversed = 0.0;
            $stockRestored = [];
            $wacRestore = []; // F-05
            foreach ($items as $item) {
                $productId = (int)$item['product_id'];
                $qty = (float)$item['quantity'];
                $prodStmt = $pdo->prepare(
                    'SELECT current_stock FROM products WHERE id = ? FOR UPDATE'
                );
                $prodStmt->execute([$productId]);
                $stockBefore = (float)($prodStmt->fetchColumn() ?: 0);

                $restore = InventoryBatchHelper::restoreStockForReturn(
                    $pdo, $productId, $branchId, $qty, $saleId,
                    (float)$item['unit_cost'], (int)$item['id'],
                    (float)$item['unit_price'],
                    'SALE_VOID', 'SALE_VOID', 'Sale Void'
                );
                $cogsReversed += $restore['cogs_reversed'];

                $pdo->prepare(
                    'INSERT INTO branch_stocks (branch_id, product_id, current_stock, minimum_stock)
                     VALUES (?, ?, ?, 5.00)
                     ON DUPLICATE KEY UPDATE current_stock = current_stock + VALUES(current_stock)'
                )->execute([$branchId, $productId, $qty]);
                // S-29: global re-derived from branch sum.
                $pdo->prepare(
                    'UPDATE products SET current_stock = COALESCE((
                         SELECT SUM(current_stock) FROM branch_stocks WHERE product_id = ?
                     ), 0) WHERE id = ?'
                )->execute([$productId, $productId]);
                $pdo->prepare(
                    "INSERT INTO inventory_transactions (
                        product_id, transaction_type, reference_type, reference_id,
                        quantity, unit_cost, stock_before, stock_after, notes, created_by, branch_id
                     ) VALUES (?, 'SALE_VOID', 'SALE_VOID', ?, ?, ?, ?, ?, ?, ?, ?)"
                )->execute([
                    $productId, $saleId, $qty, (float)$item['unit_cost'],
                    $stockBefore, $stockBefore + $qty,
                    "Sale void of invoice #{$sale['invoice_number']}. Reason: {$reason}",
                    $userId, $branchId,
                ]);
                $pdo->prepare(
                    'UPDATE sale_items SET remaining_quantity = 0 WHERE id = ?'
                )->execute([(int)$item['id']]);
                $stockRestored[] = [
                    'sale_item_id' => (int)$item['id'],
                    'product_id' => $productId,
                    'quantity' => $qty,
                    'cogs_reversed' => $restore['cogs_reversed'],
                    'layers' => $restore['layers'],
                ];
                if (!isset($wacRestore[$productId])) {
                    $wacRestore[$productId] = [
                        'stock_before' => $stockBefore, 'qty' => 0.0, 'value' => 0.0,
                    ];
                }
                $wacRestore[$productId]['qty'] += $qty;
                $wacRestore[$productId]['value'] += (float)$restore['cogs_reversed'];
            }
            foreach ($wacRestore as $wacPid => $wacData) {
                self::refreshWeightedAvgCost(
                    $pdo, (int)$wacPid,
                    $wacData['stock_before'], $wacData['qty'], $wacData['value']
                );
            }

            // A becomes advance again: REVERSAL rows, payments untouched.
            // The SALE_VOID marker lets the drawer formula keep the
            // original sale shift's settlement term unchanged.
            $reversalReason = function_exists('mb_substr')
                ? mb_substr('SALE_VOID: ' . $reason, 0, 255)
                : substr('SALE_VOID: ' . $reason, 0, 255);
            foreach ($b['allocations'] as $allocation) {
                $pdo->prepare(
                    "INSERT INTO customer_payment_allocations (
                        payment_id, customer_id, branch_id, sale_id, opening_receivable_id,
                        entry_type, amount, reversal_of_allocation_id, reversal_reason, created_by
                     ) VALUES (?, ?, ?, ?, NULL, 'REVERSAL', ?, ?, ?, ?)"
                )->execute([
                    (int)$allocation['payment_id'], $customerId,
                    (int)$allocation['branch_id'], $saleId,
                    self::voidDecimal(self::voidCents($allocation['amount'])),
                    (int)$allocation['id'], $reversalReason, $userId,
                ]);
            }

            // S-16: restored advance nets against other same-branch
            // due immediately instead of coexisting with it. The
            // voiding sale is excluded (its due is being cancelled,
            // not settled). Netted money reduces outstanding just
            // like a payment allocation would.
            $netting = CustomerPaymentService::netAdvanceAgainstDue(
                $pdo, $customerId, $branchId, $userId, $saleId
            );
            $advanceNettedCents = (int)$netting['advance_applied_cents'];

            $pdo->prepare(
                'UPDATE customers SET
                    total_purchases = total_purchases - ?,
                    total_paid = total_paid - ?,
                    outstanding_balance = outstanding_balance - ?
                 WHERE id = ?'
            )->execute([
                self::voidDecimal($b['grand_cents']),
                self::voidDecimal($b['checkout_cents']),
                self::voidDecimal($b['due_cents'] + $advanceNettedCents),
                $customerId,
            ]);

            if ($voidShiftId !== null) {
                $pdo->prepare(
                    'UPDATE cash_drawer_shifts
                     SET cash_refunds_amount = cash_refunds_amount + ?
                     WHERE id = ?'
                )->execute([self::voidDecimal($b['cash_cents']), $voidShiftId]);
            }

            $pdo->prepare(
                "UPDATE sales SET
                    status = 'VOID', voided_at = NOW(), voided_by = ?,
                    void_reason = ?, void_shift_id = ?,
                    void_checkout_refund = ?, void_cash_refund = ?,
                    void_advance_restored = ?, void_due_cancelled = ?,
                    void_refund_reference = ?,
                    due_amount = 0.00, net_total = 0.00
                 WHERE id = ?"
            )->execute([
                $userId, $reason, $voidShiftId,
                self::voidDecimal($b['checkout_cents']),
                self::voidDecimal($b['cash_cents']),
                self::voidDecimal($b['advance_cents']),
                self::voidDecimal($b['due_cents']),
                $refundReference !== '' ? $refundReference : null,
                $saleId,
            ]);

            // Direct audit insert in the same transaction (Auth::logAudit
            // swallows failures, which would lose the void record).
            $pdo->prepare(
                "INSERT INTO audit_logs (user_id, action, module, record_id, details, ip_address)
                 VALUES (?, 'SALE_VOID', 'Sales', ?, ?, ?)"
            )->execute([
                $userId, $saleId,
                sprintf(
                    'Voided invoice #%s (bill Rs. %s): checkout refund Rs. %s (cash Rs. %s%s%s), advance restored Rs. %s, due cancelled Rs. %s, stock restored (COGS Rs. %s). Reason: %s',
                    (string)$sale['invoice_number'],
                    number_format($b['grand_cents'] / 100, 2),
                    number_format($b['checkout_cents'] / 100, 2),
                    number_format($b['cash_cents'] / 100, 2),
                    $voidShiftId !== null ? ' from shift #' . $voidShiftId : '',
                    $refundReference !== '' ? ', refund reference ' . $refundReference : '',
                    number_format($b['advance_cents'] / 100, 2),
                    number_format($b['due_cents'] / 100, 2),
                    number_format($cogsReversed, 2),
                    $reason
                ),
                $request->getClientIp(),
            ]);

            Database::commit();

            Response::success([
                'sale_id' => $saleId,
                'id' => $saleId,
                'invoice_number' => (string)$sale['invoice_number'],
                'status' => 'VOID',
                'grand_total' => $b['grand_cents'] / 100,
                'checkout_refund' => $b['checkout_cents'] / 100,
                'cash_refund' => $b['cash_cents'] / 100,
                'external_refund' => $b['external_cents'] / 100,
                'advance_restored' => $b['advance_cents'] / 100,
                'advance_netted_against_due' => $advanceNettedCents / 100,
                'due_cancelled' => $b['due_cents'] / 100,
                'void_shift_id' => $voidShiftId,
                'refund_reference' => $refundReference !== '' ? $refundReference : null,
                'cogs_reversed' => round($cogsReversed, 2),
                'stock_restored' => $stockRestored,
            ], "Invoice #{$sale['invoice_number']} voided successfully.");
        } catch (CustomerPaymentException $e) {
            Database::rollBack();
            Response::error($e->getMessage(), $e->status());
        } catch (\Throwable $e) {
            Database::rollBack();
            error_log('Failed to void sale: ' . $e->getMessage());
            Response::error('Failed to void sale. Please try again.', 500);
        }
    }

    /**
     * POST /api/sales/{id}/returns (ATOMIC SALES RETURN & REFUND TRANSACTION)
     * ADMIN only.
     *
     * Money rules (Batch 1, audit item 1):
     * - Return value V is the DISCOUNTED value of the goods: each line
     *   contributes returnQty x (line_total / quantity), scaled by the
     *   order-discount factor (goods after line discounts minus order
     *   discount) / (goods after line discounts). The loading fee is a
     *   service already performed and is not refunded, so returning
     *   everything brings net_total down to the loading fee, not below.
     * - V first cancels the bill's due (udhaar): a credit bill gets NO
     *   cash back. Only the excess over due, capped at the amount
     *   actually paid, can leave as cash or stay as khata credit.
     *   cash + ledger = V, refund never exceeds paid_amount.
     * - refund_type CASH_REFUND/AUTO: excess in cash. LEDGER_ADJUSTMENT:
     *   excess stays in the khata as usable advance (allocations to
     *   this sale are reversed first; any checkout-money remainder is
     *   recorded as a Store Credit customer payment in the sale
     *   branch). MIXED: cash_refund_amount of the excess in cash
     *   (clamped to the excess), the rest as khata credit.
     * - Sale paid/due/net/payment_status and customer
     *   total_purchases/total_paid/outstanding_balance are updated in
     *   the same transaction, keeping paid + due = net_total.
     * - Cash leaves the processor's current OPEN shift in the SALE
     *   branch (session branch must match, OPEN shift required) and is
     *   recorded on sales_returns.branch_id/shift_id (migration 016)
     *   plus that shift's cash_refunds_amount. A closed shift (the
     *   original sale shift included) is never rewritten.
     * - Duplicate return lines are aggregated per sale item (and per
     *   product when only product_id is sent, allocated across that
     *   product's lines); total returned per line never exceeds
     *   sold - already returned.
     * - Idempotency-Key (audit item 4): a retry returns the original
     *   return; the unique index closes the concurrent race.
     */
    public function returns(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $saleId = (int)($params['id'] ?? 0);
        $userId = (int)$session['userId'];

        // FE09: Idempotency-Key is REQUIRED for a sales return.
        $idempotencyKey = Idempotency::parseKey($request);
        if ($idempotencyKey === null) {
            Response::error('Idempotency-Key header is required to process a sales return.', 422);
            return;
        }
        $idempotencyHash = Idempotency::requestHash(
            ['scope' => 'sale_return', 'sale_id' => $saleId, 'user_id' => $userId],
            $request->body()
        );

        $returnItems = $request->body('items', []);
        if (empty($returnItems) || !is_array($returnItems)) {
            Response::error('At least one item must be specified for return.', 422);
            return;
        }
        $rawRefund = strtoupper(trim((string)$request->body('refund_type', 'CASH_REFUND')));
        $refundMode = match ($rawRefund) {
            'AUTO', 'CASH', 'CASH_REFUND' => 'CASH_REFUND',
            'CREDIT', 'LEDGER', 'LEDGER_ADJUSTMENT', 'STORE_CREDIT' => 'LEDGER_ADJUSTMENT',
            'MIXED' => 'MIXED',
            default => null,
        };
        if ($refundMode === null) {
            Response::error('Invalid refund_type. Use CASH_REFUND, LEDGER_ADJUSTMENT or MIXED.', 422);
            return;
        }
        $cashRequestedRaw = $request->body('cash_refund_amount', 0);
        if (!is_numeric($cashRequestedRaw) || (float)$cashRequestedRaw < 0) {
            Response::error('cash_refund_amount cannot be negative.', 422);
            return;
        }
        $cashRequested = round((float)$cashRequestedRaw, 2);
        // External (bank/card/wallet) refund reference: required and
        // recorded whenever part of the excess leaves outside the
        // drawer (major 8). Accept both field names.
        $externalRefundReference = trim((string)(
            $request->body('external_refund_reference') ?? $request->body('refund_reference') ?? ''
        ));
        if (strlen($externalRefundReference) > 100) {
            Response::error('external_refund_reference must be 100 characters or less.', 422);
            return;
        }
        $reason = trim((string)$request->body('reason', 'Customer return'));
        if ($reason === '') {
            $reason = 'Customer return';
        }
        // S-14 goods-received flag: default true keeps the existing
        // return screen's behaviour (goods handed back, restocked).
        // Explicit false (top-level, or per item) records the refund
        // WITHOUT restocking or reversing COGS — damaged/scrapped or
        // never-received goods must not reappear as sellable stock.
        // No migration: the flag is persisted as a marker in the
        // return reason + audit log and returned in the response;
        // a structured column is deferred (see report).
        $parseGoodsReceived = static function (mixed $raw): ?bool {
            if ($raw === null) {
                return null;
            }
            if (is_bool($raw)) {
                return $raw;
            }
            if ($raw === 1 || $raw === '1') {
                return true;
            }
            if ($raw === 0 || $raw === '0') {
                return false;
            }
            if (is_string($raw)) {
                $v = strtolower(trim($raw));
                if (in_array($v, ['true', 'yes'], true)) {
                    return true;
                }
                if (in_array($v, ['false', 'no'], true)) {
                    return false;
                }
            }
            return null;
        };
        $goodsReceivedRaw = $request->body('goods_received');
        $goodsReceivedDefault = $parseGoodsReceived($goodsReceivedRaw);
        if ($goodsReceivedRaw !== null && $goodsReceivedDefault === null) {
            Response::error('goods_received must be true or false.', 422);
            return;
        }
        $goodsReceivedDefault = $goodsReceivedDefault ?? true;

        $pdo = Database::getConnection();

        if ($idempotencyKey !== null) {
            $existingReturn = self::findReturnByIdempotencyKey($pdo, $idempotencyKey);
            if ($existingReturn !== null) {
                Idempotency::assertHashMatches($existingReturn['idempotency_request_hash'] ?? null, $idempotencyHash);
                if ((int)$existingReturn['sale_id'] !== $saleId) {
                    Response::error('Idempotency-Key has already been used for a return on another invoice.', 409);
                    return;
                }
                self::returnReplayResponse($existingReturn);
                return;
            }
        }

        $saleStmt = $pdo->prepare('SELECT customer_id, branch_id, status, invoice_number FROM sales WHERE id = ?');
        $saleStmt->execute([$saleId]);
        $saleLookup = $saleStmt->fetch(PDO::FETCH_ASSOC);
        if (!$saleLookup) {
            Response::error('Original sale invoice not found.', 404);
            return;
        }
        if (($saleLookup['status'] ?? 'COMPLETED') === 'VOID') {
            Response::error('This sale has been voided; returns cannot be processed against it.', 409);
            return;
        }
        $customerId = (int)$saleLookup['customer_id'];

        $returnNumberLock = null;
        Database::beginTransaction();
        try {
            // Customer row first (Stage 2B/2C lock order), then the sale.
            $custLock = $pdo->prepare('SELECT id, is_walk_in FROM customers WHERE id = ? FOR UPDATE');
            $custLock->execute([$customerId]);
            $lockedCustomer = $custLock->fetch(PDO::FETCH_ASSOC);
            if (!$lockedCustomer) {
                throw new CustomerPaymentException('Customer not found.', 404);
            }
            $isWalkInCustomer = (int)$lockedCustomer['is_walk_in'] === 1;
            $lockStmt = $pdo->prepare('SELECT * FROM sales WHERE id = ? FOR UPDATE');
            $lockStmt->execute([$saleId]);
            $sale = $lockStmt->fetch(PDO::FETCH_ASSOC);
            if (!$sale || (int)$sale['customer_id'] !== $customerId) {
                throw new CustomerPaymentException('Original sale invoice not found.', 404);
            }
            if (($sale['status'] ?? 'COMPLETED') === 'VOID') {
                throw new CustomerPaymentException('This sale has been voided; returns cannot be processed against it.', 409);
            }
            $branchId = isset($sale['branch_id']) && $sale['branch_id'] !== null ? (int)$sale['branch_id'] : 0;
            if ($branchId <= 0) {
                throw new CustomerPaymentException('This sale has no branch recorded, so its stock and refund cannot be processed safely. Correct the branch first.', 409);
            }
            // Lock the processor's current OPEN shift in the sale branch
            // now (customer -> sale -> shift -> items, the void/store
            // lock order) even though the cash amount is only known
            // after the return value is calculated; it is required
            // below only when cash actually leaves the drawer.
            $openShiftId = null;
            if ((int)$session['branchId'] === $branchId) {
                $shiftStmt = $pdo->prepare(
                    "SELECT id FROM cash_drawer_shifts
                     WHERE status = 'OPEN' AND branch_id = ? AND cashier_id = ?
                     ORDER BY opened_at DESC, id DESC LIMIT 1 FOR UPDATE"
                );
                $shiftStmt->execute([$branchId, $userId]);
                $shiftValue = $shiftStmt->fetchColumn();
                $openShiftId = $shiftValue ? (int)$shiftValue : null;
            }

            // All lines of the bill, locked, for aggregation, the
            // discount factor and the all-returned check.
            $itemsStmt = $pdo->prepare(
                'SELECT si.*, p.name AS product_name
                 FROM sale_items si
                 LEFT JOIN products p ON p.id = si.product_id
                 WHERE si.sale_id = ? ORDER BY si.id ASC FOR UPDATE'
            );
            $itemsStmt->execute([$saleId]);
            $saleItems = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);
            $itemsById = [];
            $itemsByProduct = [];
            foreach ($saleItems as $si) {
                $itemsById[(int)$si['id']] = $si;
                $itemsByProduct[(int)$si['product_id']][] = $si;
            }

            // Aggregate duplicate lines: explicit sale_item_id lines
            // first, then product-only quantities allocated across that
            // product's lines up to each line's returnable balance.
            $qtyByItem = [];
            $receivedQtyByItem = [];
            $qtyByProduct = [];
            $receivedQtyByProduct = [];
            foreach ($returnItems as $ri) {
                if (!is_array($ri)) {
                    throw new CustomerPaymentException('Each return item must be an object with quantity.', 422);
                }
                // BIZ-11: shared 2dp quantity validator.
                $returnQty = Quantity::nonNegative($ri['quantity'] ?? $ri['return_quantity'] ?? null);
                if ($returnQty === null) {
                    throw new CustomerPaymentException('Each return item needs a numeric quantity with at most 2 decimal places.', 422);
                }
                if ($returnQty < 0) {
                    throw new CustomerPaymentException('Return quantity cannot be negative.', 422);
                }
                if ($returnQty <= 0.001) {
                    continue;
                }
                $saleItemId = (int)($ri['sale_item_id'] ?? 0);
                $productId = (int)($ri['product_id'] ?? 0);
                $itemGoodsRaw = $ri['goods_received'] ?? null;
                $itemGoodsReceived = $parseGoodsReceived($itemGoodsRaw);
                if ($itemGoodsRaw !== null && $itemGoodsReceived === null) {
                    throw new CustomerPaymentException('goods_received must be true or false for each return item.', 422);
                }
                $itemGoodsReceived = $itemGoodsReceived ?? $goodsReceivedDefault;
                if ($saleItemId > 0) {
                    if (!isset($itemsById[$saleItemId])) {
                        throw new CustomerPaymentException("Sale item #{$saleItemId} does not belong to invoice #{$sale['invoice_number']}.", 422);
                    }
                    $qtyByItem[$saleItemId] = round(($qtyByItem[$saleItemId] ?? 0) + $returnQty, 2);
                    if ($itemGoodsReceived) {
                        $receivedQtyByItem[$saleItemId] =
                            round(($receivedQtyByItem[$saleItemId] ?? 0) + $returnQty, 2);
                    }
                } elseif ($productId > 0) {
                    $qtyByProduct[$productId] = round(($qtyByProduct[$productId] ?? 0) + $returnQty, 2);
                    if ($itemGoodsReceived) {
                        $receivedQtyByProduct[$productId] =
                            round(($receivedQtyByProduct[$productId] ?? 0) + $returnQty, 2);
                    }
                } else {
                    throw new CustomerPaymentException('Each return item needs a sale_item_id or product_id.', 422);
                }
            }
            foreach ($qtyByProduct as $productId => $poolQty) {
                if (!isset($itemsByProduct[$productId])) {
                    throw new CustomerPaymentException("Product #{$productId} does not belong to invoice #{$sale['invoice_number']}.", 422);
                }
                $poolLeft = $poolQty;
                foreach ($itemsByProduct[$productId] as $si) {
                    if ($poolLeft <= 0.001) {
                        break;
                    }
                    $itemId = (int)$si['id'];
                    $capacity = round((float)$si['quantity'] - (float)$si['returned_quantity'] - ($qtyByItem[$itemId] ?? 0), 2);
                    if ($capacity <= 0.001) {
                        continue;
                    }
                    $take = min($capacity, $poolLeft);
                    $qtyByItem[$itemId] = round(($qtyByItem[$itemId] ?? 0) + $take, 2);
                    $receivedTake = min($take, $receivedQtyByProduct[$productId] ?? 0.0);
                    if ($receivedTake > 0.001) {
                        $receivedQtyByItem[$itemId] =
                            round(($receivedQtyByItem[$itemId] ?? 0) + $receivedTake, 2);
                        $receivedQtyByProduct[$productId] =
                            round($receivedQtyByProduct[$productId] - $receivedTake, 2);
                    }
                    $poolLeft = round($poolLeft - $take, 2);
                }
                if ($poolLeft > 0.001) {
                    $soldTotal = 0.00;
                    $returnedTotal = 0.00;
                    foreach ($itemsByProduct[$productId] as $si) {
                        $soldTotal += (float)$si['quantity'];
                        $returnedTotal += (float)$si['returned_quantity'];
                    }
                    throw new CustomerPaymentException(
                        "Cannot return {$poolQty} units of '{$itemsByProduct[$productId][0]['product_name']}'. Maximum remaining returnable quantity is " . max(0, $soldTotal - $returnedTotal) . '.',
                        422
                    );
                }
            }
            if ($qtyByItem === []) {
                throw new CustomerPaymentException('At least one item with a positive quantity must be specified for return.', 422);
            }
            foreach ($qtyByItem as $itemId => $returnQty) {
                $si = $itemsById[$itemId];
                $maxReturnable = round((float)$si['quantity'] - (float)$si['returned_quantity'], 2);
                if ($returnQty > $maxReturnable + 0.001) {
                    throw new CustomerPaymentException(
                        "Cannot return {$returnQty} units of '{$si['product_name']}'. Maximum remaining returnable quantity is {$maxReturnable}.",
                        422
                    );
                }
            }

            // Discounted return value (see docblock).
            // S-12: use the per-line order-discount allocation stored
            // at checkout (sale_items.order_discount_allocated, exact
            // cents) instead of re-spreading the order discount by a
            // global factor over line totals. The factor only remains
            // as the legacy fallback for bills written before the
            // allocation column was populated (allocations all zero
            // while an order discount exists). Returning the last
            // remaining quantity of a line absorbs the rounding
            // residual: line refund = line net - refunds already
            // given for that line, so partial returns can never
            // over/under-refund the line by accumulated paisa.
            $sumLineTotal = 0.00;
            $sumAllocated = 0.00;
            foreach ($saleItems as $si) {
                $sumLineTotal += (float)$si['line_total'];
                $sumAllocated += (float)($si['order_discount_allocated'] ?? 0);
            }
            $sumLineTotal = round($sumLineTotal, 2);
            $sumAllocated = round($sumAllocated, 2);
            $orderDiscount = round((float)($sale['discount_amount'] ?? 0), 2);
            $useAllocated = abs($sumAllocated - $orderDiscount) <= 0.01;
            $discountFactor = $sumLineTotal > 0.005
                ? max(0.00, min(1.00, ($sumLineTotal - $orderDiscount) / $sumLineTotal))
                : 0.00;
            $loadingFee = round((float)($sale['loading_fee'] ?? 0), 2);
            $netBefore = round((float)($sale['net_total'] ?? ((float)$sale['grand_total'] - (float)($sale['returned_amount'] ?? 0))), 2);
            $paidBefore = round((float)$sale['paid_amount'], 2);
            $dueBefore = round((float)$sale['due_amount'], 2);

            $priorRefundByItem = [];
            if ($qtyByItem !== []) {
                $priorItemIds = array_keys($qtyByItem);
                $priorPlaceholders = implode(',', array_fill(0, count($priorItemIds), '?'));
                $priorRefundStmt = $pdo->prepare(
                    "SELECT sale_item_id, COALESCE(SUM(refund_line_total), 0) AS refunded
                     FROM sales_return_items
                     WHERE sale_item_id IN ({$priorPlaceholders})
                     GROUP BY sale_item_id"
                );
                $priorRefundStmt->execute($priorItemIds);
                foreach ($priorRefundStmt->fetchAll(PDO::FETCH_ASSOC) as $priorRow) {
                    $priorRefundByItem[(int)$priorRow['sale_item_id']] =
                        round((float)$priorRow['refunded'], 2);
                }
            }

            $processedReturns = [];
            $totalRefund = 0.00;
            $goodsNotReceivedQty = 0.00;
            foreach ($qtyByItem as $itemId => $returnQty) {
                $si = $itemsById[$itemId];
                $soldQty = (float)$si['quantity'];
                $lineNet = $useAllocated
                    ? round((float)$si['line_total']
                        - (float)($si['order_discount_allocated'] ?? 0), 2)
                    : round((float)$si['line_total'] * $discountFactor, 2);
                $lineNet = max(0.00, $lineNet);
                $priorRefund = $priorRefundByItem[$itemId] ?? 0.00;
                $maxReturnableQty = round($soldQty - (float)$si['returned_quantity'], 2);
                if ($returnQty >= $maxReturnableQty - 0.001) {
                    // Last piece of the line: exact residual.
                    $lineRefund = max(0.00, round($lineNet - $priorRefund, 2));
                } else {
                    $effectiveUnit = $soldQty > 0 ? $lineNet / $soldQty : 0.00;
                    $lineRefund = round($returnQty * $effectiveUnit, 2);
                    $lineRefund = min($lineRefund, max(0.00, round($lineNet - $priorRefund, 2)));
                }
                $totalRefund = round($totalRefund + $lineRefund, 2);
                // S-14: split received / not-received parts of the
                // same line; refund splits proportionally, residual
                // paisa stays with the last part.
                $receivedQty = min($returnQty, $receivedQtyByItem[$itemId] ?? 0.00);
                $notReceivedQty = round($returnQty - $receivedQty, 2);
                $goodsNotReceivedQty = round($goodsNotReceivedQty + $notReceivedQty, 2);
                $parts = [];
                if ($receivedQty > 0.001) {
                    $parts[] = [$receivedQty, true];
                }
                if ($notReceivedQty > 0.001) {
                    $parts[] = [$notReceivedQty, false];
                }
                if ($parts === []) {
                    $parts[] = [$returnQty, true];
                }
                $assignedRefund = 0.00;
                foreach ($parts as $partIdx => [$partQty, $partReceived]) {
                    if ($partIdx === count($parts) - 1) {
                        $partRefund = round($lineRefund - $assignedRefund, 2);
                    } else {
                        $partRefund = $returnQty > 0
                            ? round($lineRefund * $partQty / $returnQty, 2) : 0.00;
                        $assignedRefund = round($assignedRefund + $partRefund, 2);
                    }
                    $processedReturns[] = [
                        'sale_item_id' => $itemId,
                        'product_id' => (int)$si['product_id'],
                        'product_name' => (string)($si['product_name'] ?? ''),
                        'returned_quantity' => $partQty,
                        'goods_received' => $partReceived,
                        'unit_price' => (float)$si['unit_price'],
                        'line_refund' => $partRefund,
                        'unit_cost' => (float)($si['unit_cost'] ?? 0),
                        'sold_quantity' => $soldQty,
                        'returned_before' => (float)$si['returned_quantity'],
                        'delivered_before' => $si['delivered_quantity'] !== null
                            ? (float)$si['delivered_quantity']
                            : max(0.00, $soldQty - (float)$si['returned_quantity'] - (float)($si['remaining_quantity'] ?? 0)),
                        'remaining_before' => $si['remaining_quantity'] !== null
                            ? (float)$si['remaining_quantity']
                            : max(0.00, $soldQty - (float)$si['returned_quantity'] - (float)($si['delivered_quantity'] ?? 0)),
                    ];
                }
            }

            // Returning the last goods closes the bill at the loading
            // fee exactly (absorbs rounding); a partial return can
            // never exceed the goods value still on the bill.
            $goodsNetRemaining = max(0.00, round($netBefore - $loadingFee, 2));
            $allReturnedAfter = true;
            foreach ($saleItems as $si) {
                $after = (float)$si['returned_quantity'] + ($qtyByItem[(int)$si['id']] ?? 0);
                if ($after < (float)$si['quantity'] - 0.001) {
                    $allReturnedAfter = false;
                    break;
                }
            }
            $targetRefund = $allReturnedAfter ? $goodsNetRemaining : min($totalRefund, $goodsNetRemaining);
            if (abs($targetRefund - $totalRefund) > 0.004) {
                $adjustment = round($targetRefund - $totalRefund, 2);
                for ($i = count($processedReturns) - 1; $i >= 0 && abs($adjustment) > 0.004; $i--) {
                    $newLine = round($processedReturns[$i]['line_refund'] + $adjustment, 2);
                    if ($newLine < 0) {
                        $adjustment = round($adjustment + $processedReturns[$i]['line_refund'], 2);
                        $processedReturns[$i]['line_refund'] = 0.00;
                    } else {
                        $processedReturns[$i]['line_refund'] = $newLine;
                        $adjustment = 0.00;
                    }
                }
                $totalRefund = 0.00;
                foreach ($processedReturns as $pr) {
                    $totalRefund = round($totalRefund + $pr['line_refund'], 2);
                }
            }

            // Due first, excess capped at actually paid (see docblock).
            $dueOffset = round(min($dueBefore, $totalRefund), 2);
            $excess = round(min(max(0.00, $totalRefund - $dueOffset), $paidBefore), 2);

            // How was this bill actually paid? (major 8) Cash capacity
            // is money received in cash (checkout row + net khata
            // allocations from cash payments) minus cash already
            // refunded on earlier returns; external capacity is the
            // same for bank/card/wallet/cheque money. Store-credit
            // allocations are neither: that part can only go back to
            // the khata. A bank/card bill's excess therefore leaves
            // as an external refund with a reference, never as drawer
            // cash the shop never received in cash.
            $cashCapacity = 0.00;
            $externalCapacity = 0.00;
            $methodRows = [];
            $checkoutStmt = $pdo->prepare(
                "SELECT payment_method, SUM(amount) AS total FROM customer_payments
                 WHERE sale_id = ? AND branch_id IS NULL AND status = 'COMPLETED'
                 GROUP BY payment_method"
            );
            $checkoutStmt->execute([$saleId]);
            foreach ($checkoutStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $methodRows[] = [(string)$row['payment_method'], (float)$row['total']];
            }
            $allocStmt = $pdo->prepare(
                "SELECT cp.payment_method,
                        SUM(CASE WHEN a.entry_type = 'REVERSAL' THEN -a.amount ELSE a.amount END) AS total
                 FROM customer_payment_allocations a
                 INNER JOIN customer_payments cp ON cp.id = a.payment_id
                 WHERE a.sale_id = ?
                 GROUP BY cp.payment_method"
            );
            $allocStmt->execute([$saleId]);
            foreach ($allocStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $methodRows[] = [(string)$row['payment_method'], (float)$row['total']];
            }
            foreach ($methodRows as [$method, $amount]) {
                if (strcasecmp($method, 'Cash') === 0) {
                    $cashCapacity += $amount;
                } elseif (!in_array(strtolower($method), ['store credit', 'credit'], true)) {
                    $externalCapacity += $amount;
                }
            }
            if ($methodRows === [] && $paidBefore > 0.005) {
                // Legacy bill with no payment rows: trust its method.
                if (strcasecmp((string)$sale['payment_method'], 'Cash') === 0) {
                    $cashCapacity = $paidBefore;
                } elseif (strcasecmp((string)$sale['payment_method'], 'Credit') !== 0) {
                    $externalCapacity = $paidBefore;
                }
            }
            $priorStmt = $pdo->prepare(
                "SELECT COALESCE(SUM(cash_refund_amount), 0) AS cash_prior,
                        COALESCE(SUM(external_refund_amount), 0) AS external_prior
                 FROM sales_returns WHERE sale_id = ?"
            );
            $priorStmt->execute([$saleId]);
            $prior = $priorStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $cashCapacity = round(max(0.00, min($paidBefore, $cashCapacity - (float)($prior['cash_prior'] ?? 0))), 2);
            $externalCapacity = round(max(0.00, min($paidBefore - $cashCapacity, $externalCapacity - (float)($prior['external_prior'] ?? 0))), 2);

            $externalRefund = 0.00;
            if ($refundMode === 'LEDGER_ADJUSTMENT') {
                $cashRefund = 0.00;
                $ledgerExcess = $excess;
            } else {
                $desiredCash = $refundMode === 'CASH_REFUND'
                    ? $excess
                    : round(min($cashRequested, $excess), 2);
                $ledgerExcess = round($excess - $desiredCash, 2);
                $cashRefund = round(min($desiredCash, $cashCapacity), 2);
                $shortfall = round($desiredCash - $cashRefund, 2);
                if ($shortfall > 0.005) {
                    $externalRefund = round(min($shortfall, $externalCapacity), 2);
                    $ledgerExcess = round($ledgerExcess + ($shortfall - $externalRefund), 2);
                }
            }
            // Walk-in has no khata: the shared walk-in account must
            // never receive store credit. Money beyond cancelling an
            // actual due (dueOffset, impossible on new walk-in sales)
            // must leave as cash or external refund only.
            if ($isWalkInCustomer && $ledgerExcess > 0.005) {
                throw new CustomerPaymentException(
                    'Walk-in customer ka khata nahi hota, is liye Rs. '
                    . number_format($ledgerExcess, 2)
                    . ' khate mein credit nahi ho sakta. Customer ko cash wapas karein, ya bank/card se external refund karke reference likhein. '
                    . '(Walk-in customers have no khata account, so this amount cannot be credited to a ledger. Refund it in cash, or externally by bank/card with a reference.)',
                    422
                );
            }
            if ($externalRefund > 0.005 && $externalRefundReference === '') {
                throw new CustomerPaymentException(
                    'Is bill ki payment bank/card se hui thi, is liye Rs. '
                    . number_format($externalRefund, 2)
                    . ' external refund hoga. External refund reference (bank/card transaction id) lazmi likhein. '
                    . '(This bill was paid by bank/card, so part of the refund is external; an external refund reference is required.)',
                    422
                );
            }
            $ledgerCredit = round($dueOffset + $ledgerExcess, 2);
            $refundParts = ($cashRefund > 0.005 ? 1 : 0)
                + ($externalRefund > 0.005 ? 1 : 0)
                + ($ledgerCredit > 0.005 ? 1 : 0);
            $storedRefundType = $refundParts > 1
                ? 'MIXED'
                : ($cashRefund > 0.005 ? 'CASH_REFUND'
                    : ($externalRefund > 0.005 ? 'EXTERNAL_REFUND' : 'LEDGER_ADJUSTMENT'));

            // Cash refund: current OPEN shift of the sale branch only.
            $refundShiftId = null;
            if ($cashRefund > 0.005) {
                if ((int)$session['branchId'] !== $branchId) {
                    throw new CustomerPaymentException('Forbidden: Cash refund must be paid from the sale branch. Switch to that branch first.', 403);
                }
                if ($openShiftId === null) {
                    throw new CustomerPaymentException('Open your cash drawer shift in the sale branch before processing a cash refund: the refund is paid out of that shift.', 409);
                }
                $refundShiftId = $openShiftId;
            }

            // Serialize return-number allocation across concurrent
            // returns on different invoices.
            $returnNumberLock = 'sales_return_number';
            $lockStmt2 = $pdo->prepare('SELECT GET_LOCK(?, 10)');
            $lockStmt2->execute([$returnNumberLock]);
            if ((int)$lockStmt2->fetchColumn() !== 1) {
                throw new CustomerPaymentException('Return processing is busy, please try again.', 409);
            }
            $datePrefix = date('Ymd');
            $seqStmt = $pdo->prepare(
                "SELECT COALESCE(MAX(CAST(SUBSTRING(return_number, 14) AS UNSIGNED)), 0)
                 FROM sales_returns WHERE return_number LIKE ?"
            );
            $seqStmt->execute(["RET-{$datePrefix}-%"]);
            $returnNumber = sprintf('RET-%s-%04d', $datePrefix, (int)$seqStmt->fetchColumn() + 1);

            $retInsert = $pdo->prepare("
                INSERT INTO sales_returns (
                    return_number, sale_id, customer_id, branch_id, shift_id, total_refund_amount, refund_type,
                    cash_refund_amount, external_refund_amount, external_refund_reference,
                    ledger_credit_amount, excess_amount, reason, processed_by, idempotency_key, idempotency_request_hash
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $retInsert->execute([
                $returnNumber, $saleId, $customerId, $branchId, $refundShiftId, $totalRefund, $storedRefundType,
                $cashRefund, $externalRefund,
                $externalRefund > 0.005 ? $externalRefundReference : null,
                $ledgerCredit, $excess,
                $reason . ($goodsNotReceivedQty > 0.001
                    ? " [GOODS_NOT_RECEIVED qty {$goodsNotReceivedQty}: refund without restock]"
                    : ''),
                $userId, $idempotencyKey,
                $idempotencyKey !== null ? $idempotencyHash : null,
            ]);
            $returnId = (int)$pdo->lastInsertId();

            // Restock each aggregated line; restore original batches at
            // original cost/price and reverse COGS/profit by the
            // discounted refund value (Stage G).
            $retItemInsert = $pdo->prepare("
                INSERT INTO sales_return_items (
                    return_id, sale_item_id, product_id, returned_quantity, unit_price, refund_line_total
                ) VALUES (?, ?, ?, ?, ?, ?)
            ");
            $updateSaleItem = $pdo->prepare(
                'UPDATE sale_items
                 SET returned_quantity = returned_quantity + ?,
                     remaining_quantity = ?,
                     line_profit = line_profit - ?
                 WHERE id = ?'
            );
            // S-15 canonical lock order: product rows (then branch
            // stock rows) ascending product_id before any batch
            // restore, matching sale store / void.
            $returnProductIds = array_values(array_unique(array_map(
                static fn($pr) => (int)$pr['product_id'], $processedReturns
            )));
            sort($returnProductIds);
            foreach ($returnProductIds as $returnPid) {
                $pdo->prepare('SELECT id FROM products WHERE id = ? FOR UPDATE')
                    ->execute([$returnPid]);
                $bsLock = $pdo->prepare(
                    'SELECT id FROM branch_stocks WHERE branch_id = ? AND product_id = ? FOR UPDATE'
                );
                $bsLock->execute([$branchId, $returnPid]);
                $bsLock->fetchColumn();
            }
            $prodLock = $pdo->prepare('SELECT current_stock FROM products WHERE id = ? FOR UPDATE');
            // S-29: global re-derived from branch sum after restock.
            $restockGlobal = $pdo->prepare(
                'UPDATE products SET current_stock = COALESCE((
                     SELECT SUM(current_stock) FROM branch_stocks WHERE product_id = ?
                 ), 0) WHERE id = ?'
            );
            $restockBranch = $pdo->prepare(
                'INSERT INTO branch_stocks (branch_id, product_id, current_stock, minimum_stock)
                 VALUES (?, ?, ?, 5.00)
                 ON DUPLICATE KEY UPDATE current_stock = current_stock + VALUES(current_stock)'
            );
            $invTxStmt = $pdo->prepare("
                INSERT INTO inventory_transactions (
                    product_id, transaction_type, reference_type, reference_id,
                    quantity, unit_cost, stock_before, stock_after, notes, created_by, branch_id
                ) VALUES (?, 'SALE_RETURN', 'RETURN_NOTE', ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $cogsReversedTotal = 0.00;
            $profitReversedTotal = 0.00;
            $wacRestore = []; // F-05: per-product restore for WAC refresh
            $remainingAfterTotal = 0.00;
            $deliveredTotal = 0.00;
            foreach ($saleItems as $si) {
                $deliveredTotal += $si['delivered_quantity'] !== null
                    ? (float)$si['delivered_quantity']
                    : max(0.00, (float)$si['quantity'] - (float)$si['returned_quantity'] - (float)($si['remaining_quantity'] ?? 0));
                if (!isset($qtyByItem[(int)$si['id']])) {
                    $remainingAfterTotal += $si['remaining_quantity'] !== null
                        ? (float)$si['remaining_quantity']
                        : max(0.00, (float)$si['quantity'] - (float)$si['returned_quantity'] - (float)($si['delivered_quantity'] ?? 0));
                }
            }
            $cumulativeReturnedByItem = [];
            $lastPartIndexByItem = [];
            foreach ($processedReturns as $partIdx => $prPart) {
                $lastPartIndexByItem[(int)$prPart['sale_item_id']] = $partIdx;
            }
            foreach ($processedReturns as $partIdx => $pr) {
                $effectiveUnitPrice = $pr['returned_quantity'] > 0
                    ? round($pr['line_refund'] / $pr['returned_quantity'], 2)
                    : 0.00;
                $retItemInsert->execute([
                    $returnId, $pr['sale_item_id'], $pr['product_id'], $pr['returned_quantity'],
                    $effectiveUnitPrice, $pr['line_refund'],
                ]);

                $prodLock->execute([$pr['product_id']]);
                $stockBefore = (float)($prodLock->fetchColumn() ?: 0);
                $goodsReceivedPart = ($pr['goods_received'] ?? true) === true;

                // S-14: goods not received => no batch restore, no
                // restock, no COGS reversal (the cost stays expensed;
                // profit reverses by the full refund). The refund,
                // returned_quantity and pickup-remaining still move.
                $restore = $goodsReceivedPart
                    ? InventoryBatchHelper::restoreStockForReturn(
                        $pdo,
                        $pr['product_id'],
                        $branchId,
                        $pr['returned_quantity'],
                        $returnId,
                        $pr['unit_cost'],
                        $pr['sale_item_id'],
                        $pr['unit_price']
                    )
                    : ['cogs_reversed' => 0.0, 'layers' => []];
                $cogsReversedTotal = round($cogsReversedTotal + $restore['cogs_reversed'], 2);
                $profitReversed = round($pr['line_refund'] - $restore['cogs_reversed'], 2);
                $profitReversedTotal = round($profitReversedTotal + $profitReversed, 2);

                // Returned goods can no longer be picked up: remaining
                // pickup = sold - returned - already delivered.
                // Cumulative across received/not-received parts of
                // the same line (S-14 split).
                $cumulativeReturnedByItem[(int)$pr['sale_item_id']] = round(
                    ($cumulativeReturnedByItem[(int)$pr['sale_item_id']] ?? 0)
                        + $pr['returned_quantity'], 2
                );
                $remainingAfter = max(0.00, min(
                    $pr['remaining_before'],
                    round($pr['sold_quantity'] - $pr['returned_before']
                        - $cumulativeReturnedByItem[(int)$pr['sale_item_id']]
                        - $pr['delivered_before'], 2)
                ));
                if (($lastPartIndexByItem[(int)$pr['sale_item_id']] ?? -1) === $partIdx) {
                    $remainingAfterTotal += $remainingAfter;
                }
                $updateSaleItem->execute([
                    $pr['returned_quantity'], $remainingAfter, $profitReversed, $pr['sale_item_id'],
                ]);
                if ($goodsReceivedPart) {
                    $restockBranch->execute([$branchId, $pr['product_id'], $pr['returned_quantity']]);
                    $restockGlobal->execute([$pr['product_id'], $pr['product_id']]);
                    $globalSumStmt = $pdo->prepare(
                        "SELECT COALESCE(SUM(current_stock), 0) FROM branch_stocks WHERE product_id = ?"
                    );
                    $globalSumStmt->execute([$pr['product_id']]);
                    $stockAfterGlobal = round((float)$globalSumStmt->fetchColumn(), 2);
                    $invTxStmt->execute([
                        $pr['product_id'], $returnId, $pr['returned_quantity'], $pr['unit_cost'],
                        round($stockAfterGlobal - $pr['returned_quantity'], 2), $stockAfterGlobal,
                        "Sale return #{$returnNumber} on Invoice #{$sale['invoice_number']}",
                        $userId, $branchId,
                    ]);
                    if (!isset($wacRestore[$pr['product_id']])) {
                        $wacRestore[$pr['product_id']] = [
                            'stock_before' => $stockBefore, 'qty' => 0.0, 'value' => 0.0,
                        ];
                    }
                    $wacRestore[$pr['product_id']]['qty'] += (float)$pr['returned_quantity'];
                    $wacRestore[$pr['product_id']]['value'] += (float)$restore['cogs_reversed'];
                } else {
                    // Audit row with zero stock movement so the
                    // not-received decision is visible in the stock
                    // ledger, not only in the return reason.
                    $invTxStmt->execute([
                        $pr['product_id'], $returnId, 0, $pr['unit_cost'],
                        $stockBefore, $stockBefore,
                        "Sale return #{$returnNumber} on Invoice #{$sale['invoice_number']}"
                            . " [GOODS_NOT_RECEIVED qty {$pr['returned_quantity']}: no restock]",
                        $userId, $branchId,
                    ]);
                }
            }
            foreach ($wacRestore as $wacPid => $wacData) {
                self::refreshWeightedAvgCost(
                    $pdo, (int)$wacPid,
                    $wacData['stock_before'], $wacData['qty'], $wacData['value']
                );
            }

            // Record the exact COGS/profit this return reversed
            // (migration 021): profit & loss attributes the return to
            // the month it is recorded in, so the reversal amounts
            // must live on the return row, not only as reductions of
            // the original sale's totals.
            $pdo->prepare(
                'UPDATE sales_returns
                 SET cogs_reversed_amount = ?, profit_reversed_amount = ?
                 WHERE id = ?'
            )->execute([$cogsReversedTotal, $profitReversedTotal, $returnId]);

            // Khata credit excess becomes usable advance: reverse net
            // allocations to this sale first (newest first), then record
            // any checkout-money remainder as a Store Credit payment in
            // the sale branch. Net is ALLOCATION amount minus the SUM of
            // REVERSAL amounts pointing at it, so a second return can
            // reverse the remainder of an allocation an earlier return
            // only partially reversed (migration 019 allows several
            // REVERSAL rows per allocation). The SALES_RETURN marker
            // mirrors SALE_VOID so drawer settlement terms can exclude
            // these reversals.
            $advanceRestored = 0.00;
            $storeCredit = 0.00;
            if ($ledgerExcess > 0.005) {
                $allocStmt = $pdo->prepare(
                    "SELECT a.id, a.payment_id, a.branch_id,
                            a.amount - COALESCE(r.reversed_amount, 0) AS net_amount
                     FROM customer_payment_allocations a
                     LEFT JOIN (
                         SELECT reversal_of_allocation_id, SUM(amount) AS reversed_amount
                         FROM customer_payment_allocations
                         WHERE entry_type = 'REVERSAL'
                         GROUP BY reversal_of_allocation_id
                     ) r ON r.reversal_of_allocation_id = a.id
                     WHERE a.sale_id = ? AND a.entry_type = 'ALLOCATION'
                     ORDER BY a.id DESC"
                );
                $allocStmt->execute([$saleId]);
                $ledgerLeft = $ledgerExcess;
                $reversalReason = function_exists('mb_substr')
                    ? mb_substr("SALES_RETURN: {$returnNumber} on invoice #{$sale['invoice_number']}", 0, 255)
                    : substr("SALES_RETURN: {$returnNumber} on invoice #{$sale['invoice_number']}", 0, 255);
                foreach ($allocStmt->fetchAll(PDO::FETCH_ASSOC) as $allocation) {
                    if ($ledgerLeft <= 0.005) {
                        break;
                    }
                    $netAmount = round((float)$allocation['net_amount'], 2);
                    if ($netAmount < -0.005) {
                        throw new CustomerPaymentException(
                            'An allocation on this sale has been reversed by more than its amount. '
                            . 'Please review the customer ledger manually before processing this return.',
                            409
                        );
                    }
                    $reverseAmount = round(min($ledgerLeft, max(0.00, $netAmount)), 2);
                    if ($reverseAmount <= 0.005) {
                        continue;
                    }
                    $pdo->prepare(
                        "INSERT INTO customer_payment_allocations (
                            payment_id, customer_id, branch_id, sale_id, opening_receivable_id,
                            entry_type, amount, reversal_of_allocation_id, reversal_reason, created_by
                         ) VALUES (?, ?, ?, ?, NULL, 'REVERSAL', ?, ?, ?, ?)"
                    )->execute([
                        (int)$allocation['payment_id'], $customerId,
                        (int)$allocation['branch_id'], $saleId,
                        $reverseAmount, (int)$allocation['id'], $reversalReason, $userId,
                    ]);
                    $advanceRestored = round($advanceRestored + $reverseAmount, 2);
                    $ledgerLeft = round($ledgerLeft - $reverseAmount, 2);
                }
                if ($ledgerLeft > 0.005) {
                    $storeCredit = $ledgerLeft;
                    $pdo->prepare(
                        "INSERT INTO customer_payments (
                            customer_id, branch_id, shift_id, sale_id, amount, payment_method,
                            status, reference_no, notes, received_by
                         ) VALUES (?, ?, NULL, NULL, ?, 'Store Credit', 'COMPLETED', ?, ?, ?)"
                    )->execute([
                        $customerId, $branchId, $storeCredit, $returnNumber,
                        "Khata credit from sales return #{$returnNumber} on invoice #{$sale['invoice_number']}",
                        $userId,
                    ]);
                }
            }

            // Sale + customer money, one identity: paid + due = net.
            $netAfter = round($netBefore - $totalRefund, 2);
            $paidAfter = round($paidBefore - $excess, 2);
            $dueAfter = round($dueBefore - $dueOffset, 2);
            $paymentStatusAfter = $dueAfter > 0.005
                ? ($paidAfter > 0.005 ? 'PARTIAL' : 'DUE')
                : 'PAID';
            $taxBefore = round((float)($sale['tax_amount'] ?? 0), 2);
            // S-08: tax was charged on goods only (loading fee is
            // mazdoor amanat, never taxed — M-22 at checkout), so it
            // rescales with the GOODS net, not the bill net. Scaling
            // by netBefore/netAfter (which include the fee) left
            // tax > 0 after a full return that closed the bill at
            // the loading fee.
            $goodsBeforeTax = max(0.00, round($netBefore - $loadingFee, 2));
            $goodsAfterTax = max(0.00, round($netAfter - $loadingFee, 2));
            $taxAfter = $goodsBeforeTax > 0.005
                ? round($taxBefore * $goodsAfterTax / $goodsBeforeTax, 2) : 0.00;
            $deliveryStatusAfter = $remainingAfterTotal <= 0.001
                ? 'DELIVERED'
                : ($deliveredTotal <= 0.001 ? 'PENDING_DELIVERY' : 'PARTIAL_DELIVERY');
            $pdo->prepare(
                'UPDATE sales SET
                    net_total = ?,
                    returned_amount = returned_amount + ?,
                    paid_amount = ?,
                    due_amount = ?,
                    payment_status = ?,
                    tax_amount = ?,
                    delivery_status = ?,
                    cogs_total = cogs_total - ?,
                    gross_profit = gross_profit - ?
                 WHERE id = ?'
            )->execute([
                $netAfter, $totalRefund, $paidAfter, $dueAfter, $paymentStatusAfter,
                $taxAfter, $deliveryStatusAfter,
                $cogsReversedTotal, $profitReversedTotal, $saleId,
            ]);

            // S-16: khata credit created by this return nets against
            // other same-branch due immediately (this sale excluded;
            // its remaining due, if any, already absorbed the refund
            // first). Netted advance reduces outstanding like a
            // payment allocation.
            $advanceNetted = 0.00;
            if ($ledgerExcess > 0.005 && !$isWalkInCustomer) {
                $netting = CustomerPaymentService::netAdvanceAgainstDue(
                    $pdo, $customerId, $branchId, $userId, $saleId
                );
                $advanceNetted = round((float)$netting['advance_applied'], 2);
            }

            // S-17: no GREATEST(0, ...) floors. The subtractions are
            // exact movements of recorded totals; a result below
            // zero means the stored totals are already inconsistent
            // and flooring would silently erase the difference.
            $custTotalsStmt = $pdo->prepare(
                'SELECT total_purchases, total_paid, outstanding_balance
                 FROM customers WHERE id = ? FOR UPDATE'
            );
            $custTotalsStmt->execute([$customerId]);
            $custTotals = $custTotalsStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $newTotalPurchases = round((float)($custTotals['total_purchases'] ?? 0) - $totalRefund, 2);
            $newTotalPaid = round((float)($custTotals['total_paid'] ?? 0)
                - round($cashRefund + $externalRefund, 2), 2);
            $newOutstanding = round((float)($custTotals['outstanding_balance'] ?? 0)
                - $dueOffset - $advanceNetted, 2);
            if ($newTotalPurchases < -0.005 || $newTotalPaid < -0.005 || $newOutstanding < -0.005) {
                throw new CustomerPaymentException(
                    'Customer totals are smaller than this return, so the ledger is inconsistent. '
                    . 'Please review the customer ledger manually before processing this return.',
                    409
                );
            }
            $pdo->prepare(
                'UPDATE customers SET
                    total_purchases = ?, total_paid = ?, outstanding_balance = ?
                 WHERE id = ?'
            )->execute([
                max(0.00, $newTotalPurchases), max(0.00, $newTotalPaid),
                max(0.00, $newOutstanding), $customerId,
            ]);

            if ($refundShiftId !== null && $cashRefund > 0.005) {
                $pdo->prepare(
                    "UPDATE cash_drawer_shifts
                     SET cash_refunds_amount = cash_refunds_amount + ?
                     WHERE id = ? AND status = 'OPEN'"
                )->execute([$cashRefund, $refundShiftId]);
            }

            // Direct audit insert in the same transaction.
            $pdo->prepare(
                "INSERT INTO audit_logs (user_id, action, module, record_id, details, ip_address)
                 VALUES (?, 'SALES_RETURN', 'Sales', ?, ?, ?)"
            )->execute([
                $userId, $saleId,
                sprintf(
                    'Processed return #%s for Rs. %s on invoice #%s: due cancelled Rs. %s, cash refund Rs. %s%s, external refund Rs. %s%s, khata credit Rs. %s (advance restored Rs. %s, store credit Rs. %s). Reason: %s',
                    $returnNumber,
                    number_format($totalRefund, 2),
                    (string)$sale['invoice_number'],
                    number_format($dueOffset, 2),
                    number_format($cashRefund, 2),
                    $refundShiftId !== null ? ' from open shift #' . $refundShiftId : '',
                    number_format($externalRefund, 2),
                    $externalRefund > 0.005 ? ' (reference ' . $externalRefundReference . ')' : '',
                    number_format($ledgerExcess, 2),
                    number_format($advanceRestored, 2),
                    number_format($storeCredit, 2),
                    $reason
                ),
                $request->getClientIp(),
            ]);

            Database::commit();
            if ($returnNumberLock !== null) {
                $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$returnNumberLock]);
                $returnNumberLock = null;
            }

            Response::success([
                'return_id' => $returnId,
                'return_number' => $returnNumber,
                'sale_id' => $saleId,
                'total_refund_amount' => $totalRefund,
                'cash_refund_amount' => $cashRefund,
                'external_refund_amount' => $externalRefund,
                'external_refund_reference' => $externalRefund > 0.005 ? $externalRefundReference : null,
                'ledger_credit' => $ledgerCredit,
                'due_offset_amount' => $dueOffset,
                'ledger_excess_amount' => $ledgerExcess,
                'advance_restored' => $advanceRestored,
                'advance_netted_against_due' => $advanceNetted,
                'store_credit' => $storeCredit,
                'goods_received' => $goodsNotReceivedQty <= 0.001,
                'goods_not_received_quantity' => $goodsNotReceivedQty,
                'refund_type' => $storedRefundType,
                'refund_shift_id' => $refundShiftId,
                'branch_id' => $branchId,
                'net_total' => $netAfter,
                'paid_amount' => $paidAfter,
                'due_amount' => $dueAfter,
                'payment_status' => $paymentStatusAfter,
                'delivery_status' => $deliveryStatusAfter,
                'cogs_reversed' => $cogsReversedTotal,
                'profit_reversed' => $profitReversedTotal,
                'idempotent_replay' => false,
            ], "Return #{$returnNumber} processed successfully!", 201);
        } catch (CustomerPaymentException $e) {
            Database::rollBack();
            if ($returnNumberLock !== null) {
                try {
                    $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$returnNumberLock]);
                } catch (\Throwable $ignored) {
                }
            }
            Response::error($e->getMessage(), $e->status());
        } catch (\Throwable $e) {
            Database::rollBack();
            if ($returnNumberLock !== null) {
                try {
                    $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$returnNumberLock]);
                } catch (\Throwable $ignored) {
                }
            }
            // Lost idempotency race: return the original return.
            if ($idempotencyKey !== null && self::isUniqueViolation($e)) {
                $existingReturn = self::findReturnByIdempotencyKey($pdo, $idempotencyKey);
                if ($existingReturn !== null) {
                    Idempotency::assertHashMatches($existingReturn['idempotency_request_hash'] ?? null, $idempotencyHash);
                }
                if ($existingReturn !== null && (int)$existingReturn['sale_id'] === $saleId) {
                    self::returnReplayResponse($existingReturn);
                    return;
                }
                if ($existingReturn !== null) {
                    Response::error('Idempotency-Key has already been used for a return on another invoice.', 409);
                    return;
                }
            }
            error_log('Failed to process return: ' . $e->getMessage());
            Response::error('Failed to process return. Please try again.', 500);
        }
    }

    /**
     * POST /api/sales/{id}/payments (Khata Payment Settlement against Invoice)
     *
     * Stage 2C: shared CustomerPaymentService allocation. Excess over the
     * invoice due is rejected with 422 instead of being silently capped.
     */
    public function payments(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $saleId = (int)($params['id'] ?? 0);
        if ($saleId <= 0) {
            Response::error('Invalid invoice ID.', 422);
            return;
        }

        // BE-14: required; the frontend sends a stable key and the
        // payment service replays a retry instead of duplicating it.
        $idempotencyKey = Idempotency::requireKey($request, 'record an invoice payment');

        try {
            $result = CustomerPaymentService::recordInvoicePayment($session, $saleId, [
                'amount' => $request->body('amount'),
                'payment_method' => $request->body('payment_method', 'Cash'),
                'reference_no' => $request->body('reference_no'),
                'notes' => $request->body('notes'),
                'idempotency_key' => $idempotencyKey,
            ], $request->getClientIp());
        } catch (CustomerPaymentException $e) {
            Response::error($e->getMessage(), $e->status());
            return;
        } catch (\Throwable $e) {
            error_log('Failed to record invoice payment: ' . $e->getMessage());
            Response::error('Unable to record payment. Please check details and try again.', 500);
            return;
        }

        if (($session['role'] ?? '') !== 'ADMIN' && isset($result['customer_id'])) {
            // BE-04: the service reports the GLOBAL khata balance; a
            // cashier gets the session-branch derived balance instead
            // (same rule as sale detail / CustomersController).
            $branchBalanceStmt = Database::getConnection()->prepare(
                "SELECT
                   (SELECT COALESCE(SUM(due_amount), 0) FROM sales
                     WHERE customer_id = ? AND branch_id = ? AND status = 'COMPLETED')
                 + (SELECT COALESCE(SUM(remaining_amount), 0) FROM customer_opening_receivables
                     WHERE customer_id = ? AND branch_id = ?)"
            );
            $branchBalanceStmt->execute([
                (int)$result['customer_id'], (int)$session['branchId'],
                (int)$result['customer_id'], (int)$session['branchId'],
            ]);
            $result['new_balance'] = round((float)$branchBalanceStmt->fetchColumn(), 2);
            $result['balance_scope'] = 'BRANCH';
        }

        Response::success(
            $result,
            $result['idempotent_replay']
                ? 'Payment already recorded. Returning the original payment.'
                : 'Payment recorded successfully'
        );
    }

    /**
     * POST /api/sales/{id}/delivery (Partial/Full Goods Pickup/Fulfillment)
     *
     * items: [{ sale_item_id, delivered_quantity }] where
     * delivered_quantity is the increment picked up now (a product_id
     * pool is also accepted and allocated across that product's lines).
     * Duplicate lines are aggregated; an increment can never exceed
     * the line's remaining pickup balance (sold - returned - already
     * delivered). sale_items delivered/remaining, a
     * sale_delivery_logs row per aggregated line, and the derived
     * sales.delivery_status (DELIVERED / PARTIAL_DELIVERY /
     * PENDING_DELIVERY) are written in one transaction, so a partial
     * pickup is never recorded as fully delivered (audit item 11).
     */
    public function delivery(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';
        $saleId = (int)($params['id'] ?? 0);
        $items = $request->body('items', []);
        $notes = trim((string)$request->body('notes', ''));

        if (empty($items) || !is_array($items)) {
            Response::error('Delivery items list is required.', 422);
            return;
        }

        $pdo = Database::getConnection();
        $saleStmt = $pdo->prepare('SELECT id, branch_id, status, invoice_number FROM sales WHERE id = ?');
        $saleStmt->execute([$saleId]);
        $saleLookup = $saleStmt->fetch(PDO::FETCH_ASSOC);
        if (!$saleLookup) {
            Response::error('Sale invoice not found.', 404);
            return;
        }
        if (!$isAdmin && (int)($saleLookup['branch_id'] ?? 0) !== (int)$session['branchId']) {
            Response::error('Sale invoice not found.', 404);
            return;
        }
        // Idempotency (major 12): a retried pickup must not deliver
        // the same goods twice.
        $idempotencyKey = Idempotency::requireKey($request, 'record a delivery');
        $idempotencyHash = Idempotency::requestHash(
            ['scope' => 'sale_delivery', 'sale_id' => $saleId, 'user_id' => (int)$session['userId']],
            $request->body()
        );
        if ($idempotencyKey !== null) {
            $record = Idempotency::findRecord($pdo, 'sale_delivery', $idempotencyKey, $idempotencyHash);
            if ($record !== null) {
                Idempotency::replayRecord($record, 'Delivery already recorded. Returning the original delivery.');
            }
        }

        if (($saleLookup['status'] ?? 'COMPLETED') === 'VOID') {
            Response::error('This sale has been voided; delivery cannot be recorded against it.', 409);
            return;
        }

        Database::beginTransaction();
        try {
            $idempotencyRecordId = $idempotencyKey !== null
                ? Idempotency::claim($pdo, 'sale_delivery', $idempotencyKey, $idempotencyHash, (int)$session['userId'])
                : null;
            $lockStmt = $pdo->prepare('SELECT * FROM sales WHERE id = ? FOR UPDATE');
            $lockStmt->execute([$saleId]);
            $sale = $lockStmt->fetch(PDO::FETCH_ASSOC);
            if (!$sale) {
                throw new CustomerPaymentException('Sale invoice not found.', 404);
            }
            if (($sale['status'] ?? 'COMPLETED') === 'VOID') {
                throw new CustomerPaymentException('This sale has been voided; delivery cannot be recorded against it.', 409);
            }

            $itemsStmt = $pdo->prepare(
                'SELECT si.*, p.name AS product_name
                 FROM sale_items si
                 LEFT JOIN products p ON p.id = si.product_id
                 WHERE si.sale_id = ? ORDER BY si.id ASC FOR UPDATE'
            );
            $itemsStmt->execute([$saleId]);
            $saleItems = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

            // Truthful per-line balances, tolerating legacy NULLs:
            // remaining = stored remaining, else sold-returned-delivered;
            // delivered = stored delivered, else sold-returned-remaining.
            $lines = [];
            $linesByProduct = [];
            foreach ($saleItems as $si) {
                $sold = (float)$si['quantity'];
                $returned = (float)$si['returned_quantity'];
                $remaining = $si['remaining_quantity'] !== null
                    ? max(0.00, (float)$si['remaining_quantity'])
                    : max(0.00, $sold - $returned - (float)($si['delivered_quantity'] ?? 0));
                $delivered = $si['delivered_quantity'] !== null
                    ? max(0.00, (float)$si['delivered_quantity'])
                    : max(0.00, $sold - $returned - $remaining);
                // Never let a stale remaining exceed what can still be
                // picked up after returns.
                $remaining = min($remaining, max(0.00, round($sold - $returned - $delivered, 2)));
                $line = [
                    'sale_item_id' => (int)$si['id'],
                    'product_id' => (int)$si['product_id'],
                    'product_name' => (string)($si['product_name'] ?? ''),
                    'sold' => $sold,
                    'returned' => $returned,
                    'delivered_before' => round($delivered, 2),
                    'remaining_before' => round($remaining, 2),
                ];
                $lines[(int)$si['id']] = $line;
                $linesByProduct[(int)$si['product_id']][] = (int)$si['id'];
            }

            // Aggregate duplicate lines (explicit item first, then
            // product pools allocated across remaining balances).
            $qtyByItem = [];
            $qtyByProduct = [];
            foreach ($items as $it) {
                if (!is_array($it)) {
                    throw new CustomerPaymentException('Each delivery item must be an object with delivered_quantity.', 422);
                }
                $qtyRaw = $it['delivered_quantity'] ?? $it['quantity'] ?? null;
                if ($qtyRaw === null || !is_numeric($qtyRaw)
                    || abs((float)$qtyRaw - round((float)$qtyRaw, 2)) > 0.0000001) {
                    throw new CustomerPaymentException('Each delivery item needs a numeric delivered_quantity with at most 2 decimal places.', 422);
                }
                $delQty = round((float)$qtyRaw, 2);
                if ($delQty < 0) {
                    throw new CustomerPaymentException('Delivered quantity cannot be negative.', 422);
                }
                if ($delQty <= 0.001) {
                    continue;
                }
                $saleItemId = (int)($it['sale_item_id'] ?? 0);
                $productId = (int)($it['product_id'] ?? 0);
                if ($saleItemId > 0) {
                    if (!isset($lines[$saleItemId])) {
                        throw new CustomerPaymentException("Sale item #{$saleItemId} does not belong to invoice #{$sale['invoice_number']}.", 422);
                    }
                    $qtyByItem[$saleItemId] = round(($qtyByItem[$saleItemId] ?? 0) + $delQty, 2);
                } elseif ($productId > 0) {
                    $qtyByProduct[$productId] = round(($qtyByProduct[$productId] ?? 0) + $delQty, 2);
                } else {
                    throw new CustomerPaymentException('Each delivery item needs a sale_item_id or product_id.', 422);
                }
            }
            foreach ($qtyByProduct as $productId => $poolQty) {
                if (!isset($linesByProduct[$productId])) {
                    throw new CustomerPaymentException("Product #{$productId} does not belong to invoice #{$sale['invoice_number']}.", 422);
                }
                $poolLeft = $poolQty;
                foreach ($linesByProduct[$productId] as $itemId) {
                    if ($poolLeft <= 0.001) {
                        break;
                    }
                    $capacity = round($lines[$itemId]['remaining_before'] - ($qtyByItem[$itemId] ?? 0), 2);
                    if ($capacity <= 0.001) {
                        continue;
                    }
                    $take = min($capacity, $poolLeft);
                    $qtyByItem[$itemId] = round(($qtyByItem[$itemId] ?? 0) + $take, 2);
                    $poolLeft = round($poolLeft - $take, 2);
                }
                if ($poolLeft > 0.001) {
                    $remainingTotal = 0.00;
                    foreach ($linesByProduct[$productId] as $itemId) {
                        $remainingTotal += $lines[$itemId]['remaining_before'];
                    }
                    throw new CustomerPaymentException(
                        "Cannot deliver {$poolQty} units. Only {$remainingTotal} units remain pending for that product.",
                        422
                    );
                }
            }
            if ($qtyByItem === []) {
                throw new CustomerPaymentException('At least one item with a positive delivered quantity is required.', 422);
            }
            foreach ($qtyByItem as $itemId => $delQty) {
                if ($delQty > $lines[$itemId]['remaining_before'] + 0.001) {
                    throw new CustomerPaymentException(
                        "Cannot deliver {$delQty} units of '{$lines[$itemId]['product_name']}'. Only {$lines[$itemId]['remaining_before']} units remain pending.",
                        422
                    );
                }
            }

            $updateItem = $pdo->prepare(
                'UPDATE sale_items SET delivered_quantity = ?, remaining_quantity = ? WHERE id = ?'
            );
            $logInsert = $pdo->prepare(
                'INSERT INTO sale_delivery_logs (
                    sale_id, sale_item_id, delivered_quantity, total_delivered_after,
                    remaining_after, notes, recorded_by
                 ) VALUES (?, ?, ?, ?, ?, ?, ?)'
            );

            $deliveredAfterTotal = 0.00;
            $remainingAfterTotal = 0.00;
            $resultItems = [];
            foreach ($lines as $itemId => $line) {
                $increment = $qtyByItem[$itemId] ?? 0.00;
                $deliveredAfter = round($line['delivered_before'] + $increment, 2);
                $remainingAfter = round(max(0.00, $line['remaining_before'] - $increment), 2);
                if ($increment > 0.001) {
                    $updateItem->execute([$deliveredAfter, $remainingAfter, $itemId]);
                    $logInsert->execute([
                        $saleId, $itemId, $increment, $deliveredAfter, $remainingAfter,
                        $notes !== '' ? $notes : null, (int)$session['userId'],
                    ]);
                }
                $deliveredAfterTotal += $deliveredAfter;
                $remainingAfterTotal += $remainingAfter;
                $resultItems[] = [
                    'sale_item_id' => $itemId,
                    'product_id' => $line['product_id'],
                    'delivered_now' => $increment,
                    'delivered_quantity' => $deliveredAfter,
                    'remaining_quantity' => $remainingAfter,
                ];
            }

            $newDeliveryStatus = $remainingAfterTotal <= 0.001
                ? 'DELIVERED'
                : ($deliveredAfterTotal <= 0.001 ? 'PENDING_DELIVERY' : 'PARTIAL_DELIVERY');
            $pdo->prepare('UPDATE sales SET delivery_status = ? WHERE id = ?')
                ->execute([$newDeliveryStatus, $saleId]);

            $pdo->prepare(
                "INSERT INTO audit_logs (user_id, action, module, record_id, details, ip_address)
                 VALUES (?, 'DELIVERY_FULFILLMENT', 'Sales', ?, ?, ?)"
            )->execute([
                (int)$session['userId'], $saleId,
                "Recorded goods delivery for invoice #{$sale['invoice_number']} (Status: {$newDeliveryStatus}, remaining: "
                    . round($remainingAfterTotal, 2) . ')',
                $request->getClientIp(),
            ]);

            $deliveryPayload = [
                'sale_id' => $saleId,
                'delivery_status' => $newDeliveryStatus,
                'delivered_total' => round($deliveredAfterTotal, 2),
                'remaining_total' => round($remainingAfterTotal, 2),
                'items' => $resultItems,
            ];
            if ($idempotencyRecordId !== null) {
                Idempotency::complete($pdo, $idempotencyRecordId, 'sale_delivery', $saleId, $deliveryPayload);
            }
            Database::commit();

            $deliveryPayload['idempotent_replay'] = false;
            Response::success($deliveryPayload, 'Delivery updated successfully');
        } catch (CustomerPaymentException $e) {
            Database::rollBack();
            Response::error($e->getMessage(), $e->status());
        } catch (\Throwable $e) {
            Database::rollBack();
            if ($idempotencyKey !== null && Idempotency::isUniqueViolation($e)) {
                $record = Idempotency::findRecord($pdo, 'sale_delivery', $idempotencyKey, $idempotencyHash);
                if ($record !== null) {
                    Idempotency::replayRecord($record, 'Delivery already recorded. Returning the original delivery.');
                }
            }
            error_log('Failed to update delivery: ' . $e->getMessage());
            Response::error('Failed to update delivery. Please try again.', 500);
        }
    }

    /**
     * PATCH /api/sales/{id}/loading-fee (ADMIN only)
     *
     * Batch 2 (audit item 32): reducing the fee on a fully-paid bill
     * used to push the customer's outstanding_balance negative (the
     * full reduction was subtracted from the khata) and left
     * paid_amount above the bill total with no trace of the money
     * owed back. Now, in one transaction with the sale and customer
     * rows locked:
     * - a reduction first cancels the bill's due; only that part
     *   reduces outstanding_balance, so the khata can never go
     *   negative from a fee change;
     * - any excess over the due (money already received) becomes a
     *   traceable Store Credit customer payment in the sale branch
     *   (usable advance on the khata, same record a sales return
     *   creates), and paid_amount drops by the excess so
     *   paid + due = net_total always holds;
     * - an increase adds to due / outstanding as before;
     * - stored gross_profit moves with the fee (grand_total - cogs
     *   reconciliation); profit reads subtract the fee, so the
     *   mazdoor amanat never counts as shop profit, and the
     *   included-tax portion is rescaled like a sales return does.
     */
    public function updateLoadingFee(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $saleId = (int)($params['id'] ?? 0);
        $feeRaw = $request->body('loading_fee', 0);
        if (!is_numeric($feeRaw) || (float)$feeRaw < 0) {
            Response::error('Loading fee cannot be negative.', 422);
            return;
        }
        $newFee = round((float)$feeRaw, 2);

        $pdo = Database::getConnection();
        // S-15 canonical lock order: customer row before sale row,
        // matching sale store / return / void / khata payments.
        // This endpoint used to lock sale -> customer, the reverse
        // of every other khata path.
        $custLookup = $pdo->prepare('SELECT customer_id FROM sales WHERE id = ?');
        $custLookup->execute([$saleId]);
        $lookupCustomerId = $custLookup->fetchColumn();
        Database::beginTransaction();
        try {
            $customerId = $lookupCustomerId !== false && !empty($lookupCustomerId)
                ? (int)$lookupCustomerId : null;
            $isWalkInCustomer = false;
            $custRow = null;
            if ($customerId !== null) {
                $custStmt = $pdo->prepare(
                    "SELECT id, total_purchases, outstanding_balance, is_walk_in
                     FROM customers WHERE id = ? FOR UPDATE"
                );
                $custStmt->execute([$customerId]);
                $custRow = $custStmt->fetch(PDO::FETCH_ASSOC) ?: null;
                if (!$custRow) {
                    $customerId = null;
                } else {
                    $isWalkInCustomer = (int)($custRow['is_walk_in'] ?? 0) === 1;
                }
            }

            $saleStmt = $pdo->prepare("SELECT * FROM sales WHERE id = ? FOR UPDATE");
            $saleStmt->execute([$saleId]);
            $sale = $saleStmt->fetch(PDO::FETCH_ASSOC);

            if (!$sale) {
                Database::rollBack();
                Response::error('Invoice not found.', 404);
                return;
            }
            if (($sale['status'] ?? 'COMPLETED') === 'VOID') {
                Database::rollBack();
                Response::error('This sale has been voided; its loading fee cannot be changed.', 409);
                return;
            }
            if ($customerId !== null
                && (int)($sale['customer_id'] ?? 0) !== $customerId) {
                Database::rollBack();
                Response::error('Invoice customer changed; reload and try again.', 409);
                return;
            }

            $currentFee = round((float)($sale['loading_fee'] ?? 0), 2);
            $diff = round($newFee - $currentFee, 2);
            $paidBefore = round((float)$sale['paid_amount'], 2);
            $dueBefore = round((float)$sale['due_amount'], 2);
            $netBefore = round((float)($sale['net_total'] ?? $sale['grand_total']), 2);

            $newGrandTotal = max(0.0, round(((float)$sale['grand_total'] + $diff), 2));
            $newNetTotal = max(0.0, round(($netBefore + $diff), 2));
            $newOriginalTotal = max(0.0, round(((float)($sale['original_grand_total'] ?? $sale['grand_total']) + $diff), 2));

            $dueOffset = 0.00;    // reduction cancelling udhaar
            $storeCredit = 0.00;  // reduction owed back as khata advance
            if ($diff < 0) {
                $reduction = round(-$diff, 2);
                $dueOffset = round(min($reduction, $dueBefore), 2);
                $storeCredit = round($reduction - $dueOffset, 2);
                // Never credit back more than was actually received.
                $storeCredit = round(min($storeCredit, $paidBefore), 2);
            }
            // F-12: the shared walk-in customer must never gain
            // khata credit or udhaar from a fee change (same rule as
            // walk-in returns). An increase would put due on the
            // shared khata; a reduction past the due would park the
            // excess as shared store credit another walk-in could
            // spend. Both are refused: refund/collect the difference
            // in cash against a named customer bill instead. A
            // reduction that only cancels existing due stays allowed.
            if ($isWalkInCustomer && ($diff > 0.005 || $storeCredit > 0.005)) {
                Database::rollBack();
                Response::error(
                    'Walk-in bill ki loading fee is tarah change nahi ho sakti: farq shared walk-in khate mein credit/udhaar ban jayega. '
                    . '(A loading-fee change on a walk-in bill cannot create shared khata credit or due; settle the difference in cash or use a named customer.)',
                    422
                );
                return;
            }
            // M-02: a fee reduction must not drive Balance Payable
            // negative when the mazdoor was already paid.
            if ($diff < 0) {
                $loadingBlocker = self::loadingPayableBlocker(
                    $pdo,
                    ($sale['branch_id'] ?? null) !== null ? (int)$sale['branch_id'] : null,
                    round(-$diff, 2),
                    'reduce the loading fee'
                );
                if ($loadingBlocker !== null) {
                    Database::rollBack();
                    Response::error($loadingBlocker, 409);
                    return;
                }
            }
            $newPaid = round($paidBefore - $storeCredit, 2);
            $newDue = round(max(0.0, $newNetTotal - $newPaid), 2);
            $newPaymentStatus = $newDue > 0.005
                ? ($newPaid > 0.005 ? 'PARTIAL' : 'DUE')
                : 'PAID';
            $taxBefore = round((float)($sale['tax_amount'] ?? 0), 2);
            // M-22: tax base is goods value (net minus loading
            // fee); a fee change alone never changes the tax.
            $goodsBefore = max(0.00, round($netBefore - $currentFee, 2));
            $goodsAfter = max(0.00, round($newNetTotal - $newFee, 2));
            $taxAfter = $goodsBefore > 0.005
                ? round($taxBefore * $goodsAfter / $goodsBefore, 2) : 0.00;

            $pdo->prepare("
                UPDATE sales
                SET loading_fee = ?,
                    grand_total = ?,
                    original_grand_total = ?,
                    net_total = ?,
                    paid_amount = ?,
                    due_amount = ?,
                    payment_status = ?,
                    tax_amount = ?,
                    gross_profit = gross_profit + ?
                WHERE id = ? AND status <> 'VOID'
            ")->execute([
                $newFee, $newGrandTotal, $newOriginalTotal, $newNetTotal,
                $newPaid, $newDue, $newPaymentStatus, $taxAfter, $diff, $saleId,
            ]);

            // F-08: dated adjustment record so P&L can attribute the
            // diff to this period instead of restating the sale
            // period. Table arrives via migration (coordinator note);
            // until then the audit log below is the only record and
            // P&L keeps the old behaviour.
            if (abs($diff) > 0.005) {
                $adjTable = $pdo->query(
                    "SHOW TABLES LIKE 'sale_loading_fee_adjustments'"
                )->fetchColumn();
                if ($adjTable) {
                    $pdo->prepare(
                        "INSERT INTO sale_loading_fee_adjustments
                            (sale_id, branch_id, old_fee, new_fee, amount_diff, created_by)
                         VALUES (?, ?, ?, ?, ?, ?)"
                    )->execute([
                        $saleId,
                        $sale['branch_id'] !== null ? (int)$sale['branch_id'] : null,
                        $currentFee, $newFee, $diff, (int)$session['userId'],
                    ]);
                }
            }

            $storeCreditPaymentId = null;
            $advanceNetted = 0.00;
            if ($customerId !== null) {
                // total_purchases follows the bill total; outstanding
                // moves only by the due part (increase adds udhaar, a
                // reduction cancels at most the due that existed).
                // S-17: no GREATEST(0, ...) floors — a negative result
                // is a ledger inconsistency to surface, not erase.
                $outstandingDelta = $diff > 0 ? $diff : -$dueOffset;
                $newTotalPurchases = round((float)($custRow['total_purchases'] ?? 0) + $diff, 2);
                $newOutstanding = round((float)($custRow['outstanding_balance'] ?? 0)
                    + $outstandingDelta, 2);
                if ($newTotalPurchases < -0.005 || $newOutstanding < -0.005) {
                    Database::rollBack();
                    Response::error(
                        'Customer totals are smaller than this loading-fee change, so the ledger is inconsistent. '
                        . 'Please review the customer ledger manually first.',
                        409
                    );
                    return;
                }
                $pdo->prepare("
                    UPDATE customers
                    SET total_purchases = ?, outstanding_balance = ?
                    WHERE id = ?
                ")->execute([
                    max(0.00, $newTotalPurchases), max(0.00, $newOutstanding), $customerId,
                ]);

                if ($storeCredit > 0.005) {
                    $pdo->prepare(
                        "INSERT INTO customer_payments (
                            customer_id, branch_id, shift_id, sale_id, amount, payment_method,
                            status, reference_no, notes, received_by
                         ) VALUES (?, ?, NULL, NULL, ?, 'Store Credit', 'COMPLETED', ?, ?, ?)"
                    )->execute([
                        $customerId,
                        $sale['branch_id'] !== null ? (int)$sale['branch_id'] : null,
                        $storeCredit,
                        (string)$sale['invoice_number'],
                        "Khata credit from loading fee reduction on invoice #{$sale['invoice_number']} (fee Rs. "
                            . number_format($currentFee, 2) . " -> Rs. " . number_format($newFee, 2) . ")",
                        (int)$session['userId'],
                    ]);
                    $storeCreditPaymentId = (int)$pdo->lastInsertId();
                    // S-16: store credit nets against other
                    // same-branch due immediately instead of
                    // coexisting with it as advance.
                    if (!$isWalkInCustomer && !empty($sale['branch_id'])) {
                        $netting = CustomerPaymentService::netAdvanceAgainstDue(
                            $pdo, $customerId, (int)$sale['branch_id'],
                            (int)$session['userId'], $saleId
                        );
                        $advanceNetted = round((float)$netting['advance_applied'], 2);
                        if ($advanceNetted > 0.005) {
                            $pdo->prepare(
                                'UPDATE customers
                                 SET outstanding_balance = outstanding_balance - ?
                                 WHERE id = ?'
                            )->execute([$advanceNetted, $customerId]);
                        }
                    }
                }
            }

            $pdo->prepare(
                "INSERT INTO audit_logs (user_id, action, module, record_id, details, ip_address)
                 VALUES (?, 'UPDATE_LOADING_FEE', 'Sales', ?, ?, ?)"
            )->execute([
                (int)$session['userId'], $saleId,
                "Loading fee on invoice #{$sale['invoice_number']} changed Rs. "
                    . number_format($currentFee, 2) . " -> Rs. " . number_format($newFee, 2)
                    . ($dueOffset > 0 ? "; due cancelled Rs. " . number_format($dueOffset, 2) : '')
                    . ($storeCredit > 0 ? "; khata store credit Rs. " . number_format($storeCredit, 2) : ''),
                $request->getClientIp(),
            ]);

            Database::commit();

            Response::success([
                'loading_fee'             => $newFee,
                'grand_total'             => $newGrandTotal,
                'net_total'               => $newNetTotal,
                'paid_amount'             => $newPaid,
                'due_amount'              => $newDue,
                'payment_status'          => $newPaymentStatus,
                'due_cancelled'           => $dueOffset,
                'store_credit'            => $storeCredit,
                'advance_netted_against_due' => $advanceNetted,
                'store_credit_payment_id' => $storeCreditPaymentId,
            ], $storeCredit > 0.005
                ? 'Loading fee updated. Excess amount customer ke khate mein advance (store credit) ban gaya hai.'
                : 'Loading fee updated successfully.');
        } catch (\Throwable $e) {
            Database::rollBack();
            error_log('Failed to update loading fee: ' . $e->getMessage());
            Response::error('Failed to update loading fee. Please try again.', 500);
        }
    }

}
