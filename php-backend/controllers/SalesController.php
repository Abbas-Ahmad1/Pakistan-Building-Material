<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\CustomerPaymentException;
use App\Core\CustomerPaymentService;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\InvoiceHelper;
use App\Core\InventoryBatchHelper;
use App\Core\PhoneNumber;
use PDO;

class SalesController
{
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
        $branchId = $request->query('branch_id');
        $limit = (int)($request->query('limit', 100));
        $offset = (int)($request->query('offset', 0));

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
                " . ($isAdmin ? "s.cogs_total, s.gross_profit," : "0.00 as cogs_total, 0.00 as gross_profit,") . "
                s.created_at,
                (SELECT COUNT(*) FROM sale_items WHERE sale_id = s.id) as items_count
            FROM sales s
            LEFT JOIN customers c ON s.customer_id = c.id
            LEFT JOIN users u ON s.cashier_id = u.id
            LEFT JOIN branches b ON s.branch_id = b.id
            WHERE 1=1
        ";

        $bindings = [];

        if ($search !== '') {
            $query .= " AND (s.invoice_number LIKE :search_1 OR c.name LIKE :search_2 OR c.phone LIKE :search_3)";
            $bindings[':search_1'] = "%{$search}%";
            $bindings[':search_2'] = "%{$search}%";
            $bindings[':search_3'] = "%{$search}%";
        }

        if ($paymentStatus && $paymentStatus !== 'all') {
            $query .= " AND s.payment_status = :status";
            $bindings[':status'] = $paymentStatus;
        }

        if ($saleStatus && $saleStatus !== 'all') {
            $query .= " AND s.status = :sale_status";
            $bindings[':sale_status'] = strtoupper((string)$saleStatus);
        }

        if ($paymentMethod && $paymentMethod !== 'all') {
            $query .= " AND s.payment_method = :method";
            $bindings[':method'] = $paymentMethod;
        }

        if ($customerId) {
            $query .= " AND s.customer_id = :cust_id";
            $bindings[':cust_id'] = (int)$customerId;
        }

        if (!$isAdmin) {
            // Cashiers only ever see their session branch.
            $query .= " AND s.branch_id = :branch_id";
            $bindings[':branch_id'] = (int)$session['branchId'];
        } elseif ($branchId && $branchId !== 'all') {
            $query .= " AND s.branch_id = :branch_id";
            $bindings[':branch_id'] = (int)$branchId;
        }

        if ($dateFrom) {
            $query .= " AND DATE(s.sale_date) >= :date_from";
            $bindings[':date_from'] = $dateFrom;
        }

        if ($dateTo) {
            $query .= " AND DATE(s.sale_date) <= :date_to";
            $bindings[':date_to'] = $dateTo;
        }

        $query .= " ORDER BY s.sale_date DESC, s.id DESC LIMIT :limit OFFSET :offset";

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

        // Calculate summary KPI totals for the filtered set
        $summaryStmt = $pdo->prepare("
            SELECT 
                COUNT(*) as total_invoices,
                COALESCE(SUM(grand_total), 0) as total_sales,
                COALESCE(SUM(paid_amount), 0) as total_paid,
                COALESCE(SUM(due_amount), 0) as total_due,
                COALESCE(SUM(returned_amount), 0) as total_returned,
                " . ($isAdmin ? "COALESCE(SUM(gross_profit), 0) as total_profit" : "0 as total_profit") . "
            FROM sales s
            WHERE s.status <> 'VOID'" . ($isAdmin ? "" : " AND s.branch_id = :summary_branch_id") . "
        ");
        $summaryStmt->execute($isAdmin ? [] : [':summary_branch_id' => (int)$session['branchId']]);
        $summary = $summaryStmt->fetch(PDO::FETCH_ASSOC);

        Response::success($sales, '', 200, ['summary' => $summary]);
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

        if (!$isAdmin && (int)($sale['branch_id'] ?? 0) !== (int)$session['branchId']) {
            Response::error('Sale invoice not found.', 404);
            return;
        }

        if (!$isAdmin) {
            $sale['cogs_total'] = 0.00;
            $sale['gross_profit'] = 0.00;
        }
        foreach (['subtotal','tax_amount','discount_amount','grand_total','paid_amount','tendered_amount','change_amount','due_amount','loading_fee','customer_current_balance','void_checkout_refund','void_cash_refund','void_advance_restored','void_due_cancelled'] as $moneyField) {
            $sale[$moneyField] = (float)($sale[$moneyField] ?? 0);
        }
        $sale['is_walk_in'] = (int)($sale['is_walk_in'] ?? 0);
        $sale['voided_by'] = ($sale['voided_by'] ?? null) !== null ? (int)$sale['voided_by'] : null;
        $sale['void_shift_id'] = ($sale['void_shift_id'] ?? null) !== null ? (int)$sale['void_shift_id'] : null;
        // Receipt identity always comes from settings, never hard-coded UI.
        $settingsRows = $pdo->query("SELECT `key`, `value` FROM settings")->fetchAll(PDO::FETCH_ASSOC);
        $sale['settings'] = [];
        foreach ($settingsRows as $row) {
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
            $item['line_total'] = (float)$item['line_total'];
            $item['line_profit'] = $isAdmin ? (float)$item['line_profit'] : 0.00;
            $item['returned_quantity'] = (float)$item['returned_quantity'];
            $item['remaining_quantity'] = $item['remaining_quantity'] !== null ? (float)$item['remaining_quantity'] : 0.00;
            $item['delivered_quantity'] = $item['delivered_quantity'] !== null ? (float)$item['delivered_quantity'] : 0.00;
        }
        $sale['items'] = $items;

        // Fetch returns history
        $returnsStmt = $pdo->prepare("
            SELECT 
                sr.*,
                u.name as processed_by_name
            FROM sales_returns sr
            LEFT JOIN users u ON sr.processed_by = u.id
            WHERE sr.sale_id = ?
            ORDER BY sr.id DESC
        ");
        $returnsStmt->execute([$id]);
        $returns = $returnsStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($returns as &$ret) {
            $retItemsStmt = $pdo->prepare("
                SELECT sri.*, p.name as product_name, p.unit
                FROM sales_return_items sri
                LEFT JOIN products p ON sri.product_id = p.id
                WHERE sri.return_id = ?
            ");
            $retItemsStmt->execute([$ret['id']]);
            $ret['items'] = $retItemsStmt->fetchAll(PDO::FETCH_ASSOC);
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
        $requestedBranchId = $request->body('branch_id');
        if ($requestedBranchId !== null && (int)$requestedBranchId !== $branchId) {
            Response::error('Sale branch must match your active branch. Switch branch first (ADMIN only).', 422);
            return;
        }

        $items = $request->body('items', []);
        if (empty($items) || !is_array($items)) {
            Response::error('Sale must contain at least one item.', 400);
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
        $paymentMethod = trim((string)$request->body('payment_method', 'Cash'));
        // Canonical casing so shift/drawer checks cannot be bypassed
        // with e.g. 'cash'.
        foreach (['Cash', 'Card', 'Bank Transfer', 'EasyPaisa/JazzCash', 'Cheque', 'Credit', 'Credit/Khata'] as $knownMethod) {
            if (strcasecmp($paymentMethod, $knownMethod) === 0) {
                $paymentMethod = $knownMethod;
                break;
            }
        }
        $deliveryStatus = trim((string)$request->body('delivery_status', 'DELIVERED'));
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
        $customerCreated = false;
        $resolvedCustomerName = $custName;
        $resolvedCustomerPhone = $canonicalPhone;

        Database::beginTransaction();

        try {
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

            // 2. Generate Sequential Unique Invoice Number via unified InvoiceHelper
            $invoiceNumber = InvoiceHelper::generateInvoiceNumber($pdo);

            // Fetch configurable negative stock policy
            $negSettingStmt = $pdo->query("SELECT `value` FROM settings WHERE `key` = 'allow_negative_stock' LIMIT 1");
            $allowNegativeStock = filter_var($negSettingStmt ? $negSettingStmt->fetchColumn() : false, FILTER_VALIDATE_BOOLEAN);

            // 3. Process Items & Calculate COGS / Stock Deductions
            $cogsTotal = 0.00;
            $processedItems = [];
            $reservedByProduct = [];

            $prodStmt = $pdo->prepare("
                SELECT id, name, sku, unit, purchase_price, selling_price, wholesale_price, current_stock
                FROM products WHERE id = ? FOR UPDATE
            ");

            $bsStmt = $pdo->prepare("
                SELECT current_stock FROM branch_stocks WHERE branch_id = ? AND product_id = ? FOR UPDATE
            ");

            foreach ($items as $item) {
                $pId = (int)($item['product_id'] ?? 0);
                $qty = (float)($item['quantity'] ?? 0);
                $discount = round((float)($item['discount'] ?? 0), 2);

                if ($pId <= 0 || $qty <= 0) {
                    throw new \Exception('Each sale item needs a valid product and positive quantity.');
                }

                $prodStmt->execute([$pId]);
                $prod = $prodStmt->fetch(PDO::FETCH_ASSOC);

                if (!$prod) {
                    throw new \Exception("Product ID #{$pId} not found in catalog.");
                }

                $bsStmt->execute([$branchId, $pId]);
                $branchStockBefore = (float)($bsStmt->fetchColumn() ?: 0.00);

                // Enforce stock availability if allow_negative_stock is disabled
                if (!$allowNegativeStock) {
                    if ((float)$prod['current_stock'] < $qty) {
                        throw new \Exception("Insufficient stock available for '{$prod['name']}'. Requested: {$qty}, Available: " . max(0, (float)$prod['current_stock']) . " {$prod['unit']}.");
                    }
                    if ($branchStockBefore < $qty) {
                        throw new \Exception("Insufficient branch stock available for '{$prod['name']}'. Requested: {$qty}, Available: " . max(0, $branchStockBefore) . " {$prod['unit']}.");
                    }
                }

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
                    && abs($clientPrice - $wholesalePrice) <= 0.01
                    && abs($clientPrice - $sellingPrice) > 0.01) {
                    $tier = 'wholesale';
                } else {
                    $tier = 'retail';
                }
                $reservedQty = $reservedByProduct[$pId] ?? 0.0;
                $quote = InventoryBatchHelper::quoteBatchPricing(
                    $pdo, $pId, $branchId, $qty, $tier,
                    $sellingPrice, $wholesalePrice, $reservedQty, true
                );
                $reservedByProduct[$pId] = round($reservedQty + $qty, 2);
                $lineRevenue = $quote['revenue'];
                $unitPrice = $quote['weighted_unit_price'];
                if ($clientPrice !== null
                    && abs($clientPrice - $unitPrice) > 0.01
                    && abs($clientPrice - $sellingPrice) > 0.01
                    && !($wholesalePrice > 0 && abs($clientPrice - $wholesalePrice) <= 0.01)) {
                    throw new \Exception("Price mismatch for '{$prod['name']}': price must match the batch selling price for the selected tier.");
                }
                if ($discount < 0 || $discount > $lineRevenue) {
                    throw new \Exception("Invalid discount for '{$prod['name']}'.");
                }
                $lineTotal = round($lineRevenue - $discount, 2);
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
                    'remaining_quantity'  => ($deliveryStatus === 'PENDING_DELIVERY') ? $qty : 0.00,
                    'delivered_quantity'  => ($deliveryStatus === 'DELIVERED') ? $qty : 0.00,
                    'price_tier'          => $tier,
                    'selling_price'       => $sellingPrice,
                    'wholesale_price'     => $wholesalePrice,
                    'quoted_revenue'      => $lineRevenue,
                    'global_stock_before' => (float)$prod['current_stock'],
                    'branch_stock_before' => $branchStockBefore,
                    'product_name'        => $prod['name'],
                ];
            }

            // Server-calculated totals. Prices are tax-included: tax is
            // never added on top. The stored tax_amount is only the
            // included portion (grand_total * rate / (100 + rate)) shown
            // as a receipt breakdown when settings tax_rate > 0.
            $subtotal = round($subtotal ?? 0, 2);
            if ($discountAmount > $subtotal) {
                throw new \Exception('Discount cannot exceed the subtotal.');
            }
            $itemDiscountTotal = 0.00;
            foreach ($processedItems as $piCheck) {
                $itemDiscountTotal += (float)$piCheck['discount'];
            }
            $grandTotal = round($subtotal - $itemDiscountTotal - $discountAmount + $loadingFee, 2);
            if ($grandTotal < 0) {
                throw new \Exception('Sale total cannot be negative.');
            }
            $taxRateStmt = $pdo->query("SELECT `value` FROM settings WHERE `key` = 'tax_rate' LIMIT 1");
            $taxRate = max(0.00, (float)($taxRateStmt ? $taxRateStmt->fetchColumn() : 0));
            $taxAmount = $taxRate > 0 ? round($grandTotal * $taxRate / (100 + $taxRate), 2) : 0.00;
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

            // 4. Insert Sale Master Record (with placeholder cogs, updated after precise batch consumption)
            $saleInsert = $pdo->prepare("
                INSERT INTO sales (
                    invoice_number, customer_id, sale_date, subtotal, tax_amount, discount_amount,
                    grand_total, original_grand_total, net_total, returned_amount, cogs_total,
                    gross_profit, paid_amount, tendered_amount, change_amount, due_amount, payment_method, payment_status,
                    cashier_id, cashier_name, branch_id, shift_id, delivery_status, loading_fee
                ) VALUES (
                    ?, ?, NOW(), ?, ?, ?,
                    ?, ?, ?, 0.00, 0.00,
                    ?, ?, ?, ?, ?, ?, ?,
                    ?, ?, ?, ?, ?, ?
                )
            ");

            $saleInsert->execute([
                $invoiceNumber, $customerId, $subtotal, $taxAmount, $discountAmount,
                $grandTotal, $grandTotal, $grandTotal,
                $grandTotal, $paidAmount, $tenderedAmount, $changeAmount, $dueAmount, $paymentMethod, $paymentStatus,
                $userId, $session['name'], $branchId, $shiftId, $deliveryStatus, $loadingFee
            ]);

            $saleId = (int)$pdo->lastInsertId();

            // 5. Insert Sale Items, Consume Stock from Batches (FIFO / AVCO), Update Stock & Ledger
            $itemInsert = $pdo->prepare("
                INSERT INTO sale_items (
                    sale_id, product_id, quantity, unit_cost, unit_price, discount,
                    line_total, line_profit, returned_quantity, remaining_quantity, delivered_quantity
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $stockUpdateGlobal = $pdo->prepare("
                UPDATE products SET current_stock = current_stock - ? WHERE id = ?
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

            $saleItemSummaries = [];
            foreach ($processedItems as $pi) {
                // Insert the line first so batch allocations can record
                // the sale_item_id they belong to (Stage G returns).
                $itemInsert->execute([
                    $saleId, $pi['product_id'], $pi['quantity'], $pi['unit_cost'], $pi['unit_price'],
                    $pi['discount'], $pi['line_total'], $pi['line_profit'],
                    $pi['returned_quantity'], $pi['remaining_quantity'], $pi['delivered_quantity']
                ]);
                $saleItemId = (int)$pdo->lastInsertId();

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
                if (abs($consumption['revenue'] - $pi['quoted_revenue']) > 0.01) {
                    throw new \Exception("Price mismatch for '{$pi['product_name']}': batch prices changed during checkout. Please retry.");
                }

                $actualUnitCost = $consumption['effective_unit_cost'] > 0 ? $consumption['effective_unit_cost'] : $pi['unit_cost'];
                $actualLineCost = $consumption['cogs'] > 0 ? $consumption['cogs'] : round($pi['quantity'] * $actualUnitCost, 2);
                $actualLineProfit = round($pi['line_total'] - $actualLineCost, 2);
                $cogsTotal += $actualLineCost;
                $pdo->prepare(
                    "UPDATE sale_items SET unit_cost = ?, line_profit = ? WHERE id = ?"
                )->execute([$actualUnitCost, $actualLineProfit, $saleItemId]);
                $saleItemSummaries[] = [
                    'sale_item_id' => $saleItemId,
                    'product_id' => $pi['product_id'],
                    'quantity' => $pi['quantity'],
                    'price_tier' => $pi['price_tier'],
                    'unit_price' => $pi['unit_price'],
                    'line_revenue' => $pi['quoted_revenue'],
                    'line_cogs' => $actualLineCost,
                    'batch_layers' => $consumption['consumed_layers'],
                ];

                // Deduct stock from catalog and branch stock
                $stockUpdateGlobal->execute([$pi['quantity'], $pi['product_id']]);
                $stockUpdateBranch->execute([$branchId, $pi['product_id'], $pi['quantity']]);

                // Inventory transaction audit
                $stockAfterGlobal = $pi['global_stock_before'] - $pi['quantity'];
                $invTxInsert->execute([
                    $pi['product_id'], $saleId, -$pi['quantity'], $actualUnitCost,
                    $pi['global_stock_before'], $stockAfterGlobal,
                    "Sale invoice #{$invoiceNumber} (Method: {$consumption['costing_method']})",
                    $userId, $branchId
                ]);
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
            if ($phoneLock !== null) {
                $pdo->prepare("SELECT RELEASE_LOCK(?)")->execute([$phoneLock]);
                $phoneLock = null;
            }

            Response::success([
                'sale_id'        => $saleId,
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
                'advance_applied' => $advanceApplied,
                'advance_remaining' => $advanceRemaining,
                'cogs_total'     => (($session['role'] ?? '') === 'ADMIN') ? round($cogsTotal, 2) : 0.0,
                'gross_profit'   => (($session['role'] ?? '') === 'ADMIN') ? $grossProfit : 0.0,
                'items'          => $saleItemSummaries,
            ], "Invoice #{$invoiceNumber} created successfully!", 201);
        } catch (\Throwable $e) {
            Database::rollBack();
            if ($phoneLock !== null) {
                try {
                    $pdo->prepare("SELECT RELEASE_LOCK(?)")->execute([$phoneLock]);
                } catch (\Throwable $ignored) {
                }
                $phoneLock = null;
            }
            $msg = $e->getMessage();
            foreach (['MOBILE_REQUIRED:', 'CUSTOMER_NAME_REQUIRED:'] as $prefix) {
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
            if (str_contains($msg, 'CREDIT_LIMIT_EXCEEDED:')) {
                Response::error(trim(str_replace('CREDIT_LIMIT_EXCEEDED:', '', $msg)), 422);
                return;
            }
            $known = ['Insufficient stock', 'Price mismatch', 'Invalid discount',
                      'Invalid shift', 'Discount cannot',
                      'Paid amount cannot', 'Sale total cannot', 'valid product',
                      'Walk-in customers cannot', 'not found in catalog', 'not found.'];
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
            "SELECT id, name, selling_price, wholesale_price FROM products WHERE id = ?"
        );
        $reservedByProduct = [];
        $quoted = [];
        foreach ($items as $item) {
            $pId = (int)($item['product_id'] ?? 0);
            $qty = (float)($item['quantity'] ?? 0);
            if ($pId <= 0 || $qty <= 0) {
                Response::error('Each item needs a valid product and positive quantity.', 422);
                return;
            }
            $prodStmt->execute([$pId]);
            $prod = $prodStmt->fetch(PDO::FETCH_ASSOC);
            if (!$prod) {
                Response::error("Product ID #{$pId} not found in catalog.", 422);
                return;
            }
            $tier = strtolower(trim((string)($item['price_tier'] ?? 'retail'))) === 'wholesale'
                ? 'wholesale' : 'retail';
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
     * Sale-void money breakdown (Stage 2). Identity, in cents:
     *   grand_total = C + A + D
     *   C = checkout money: customer_payments with branch_id NULL linked
     *       to this sale (written at checkout; advance applied at
     *       checkout is NOT here, it is an allocation from an earlier
     *       khata payment). Refunded to the customer on void; the cash
     *       part leaves the void shift's drawer, the rest is an external
     *       (bank/card/cheque/wallet) refund with a reference.
     *   A = net khata allocations targeting this sale (ALLOCATION rows
     *       with no REVERSAL row; entry_type is ALLOCATION/REVERSAL).
     *       Covers advance consumed at checkout and later settlements.
     *       On void each gets a REVERSAL row, so the payments stay
     *       COMPLETED and the money becomes customer advance again.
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

        // A: net allocations (ALLOCATION rows not yet reversed).
        $allocStmt = $pdo->prepare(
            "SELECT a.id, a.payment_id, a.customer_id, a.branch_id, a.amount,
                    cp.status AS payment_status
             FROM customer_payment_allocations a
             INNER JOIN customer_payments cp ON cp.id = a.payment_id
             LEFT JOIN customer_payment_allocations r
                    ON r.reversal_of_allocation_id = a.id
             WHERE a.sale_id = ? AND a.entry_type = 'ALLOCATION' AND r.id IS NULL
             ORDER BY a.id ASC"
        );
        $allocStmt->execute([$saleId]);
        $allocations = $allocStmt->fetchAll(PDO::FETCH_ASSOC);
        $advanceCents = 0;
        $paymentIds = [];
        foreach ($allocations as $allocation) {
            $advanceCents += self::voidCents($allocation['amount']);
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
        $blockers = array_merge(
            $b['blockers'],
            self::saleVoidShiftBlockers($pdo, $session, $sale, $b['cash_cents'])
        );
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
            'requires_goods_received' => ($sale['delivery_status'] ?? '') !== 'DELIVERED',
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
     * delivery_status is not DELIVERED), refund_reference (mandatory
     * when part of the checkout refund is non-cash).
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
            if (($sale['delivery_status'] ?? '') !== 'DELIVERED' && !$goodsReceived) {
                throw new CustomerPaymentException(
                    'Confirm goods_received: this sale is not fully delivered, so the goods must be back in the shop before voiding.',
                    422
                );
            }

            $b = self::saleVoidBreakdown($pdo, $sale, true);
            if ($b['blockers'] !== []) {
                throw new CustomerPaymentException($b['blockers'][0]['message'], 409);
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
            $cogsReversed = 0.0;
            $stockRestored = [];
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
                    'UPDATE products SET current_stock = current_stock + ? WHERE id = ?'
                )->execute([$qty, $productId]);
                $pdo->prepare(
                    'INSERT INTO branch_stocks (branch_id, product_id, current_stock, minimum_stock)
                     VALUES (?, ?, ?, 5.00)
                     ON DUPLICATE KEY UPDATE current_stock = current_stock + VALUES(current_stock)'
                )->execute([$branchId, $productId, $qty]);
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

            $pdo->prepare(
                'UPDATE customers SET
                    total_purchases = total_purchases - ?,
                    total_paid = total_paid - ?,
                    outstanding_balance = outstanding_balance - ?
                 WHERE id = ?'
            )->execute([
                self::voidDecimal($b['grand_cents']),
                self::voidDecimal($b['checkout_cents']),
                self::voidDecimal($b['due_cents']),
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
     */
    public function returns(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $saleId = (int)($params['id'] ?? 0);
        $userId = $session['userId'];

        $returnItems = $request->body('items', []);
        $rawRefund = strtoupper(trim((string)$request->body('refund_type', 'CASH_REFUND')));
        if ($rawRefund === 'CASH' || $rawRefund === 'CASH_REFUND') {
            $refundType = 'CASH_REFUND';
        } elseif ($rawRefund === 'CREDIT' || $rawRefund === 'LEDGER' || $rawRefund === 'LEDGER_ADJUSTMENT' || $rawRefund === 'STORE_CREDIT') {
            $refundType = 'LEDGER_ADJUSTMENT';
        } else {
            $refundType = 'MIXED';
        }
        $reason = trim((string)$request->body('reason', 'Customer return'));

        if (empty($returnItems) || !is_array($returnItems)) {
            Response::error('At least one item must be specified for return.', 400);
            return;
        }

        $pdo = Database::getConnection();

        $saleStmt = $pdo->prepare("SELECT * FROM sales WHERE id = ?");
        $saleStmt->execute([$saleId]);
        $sale = $saleStmt->fetch(PDO::FETCH_ASSOC);

        if (!$sale) {
            Response::error('Original sale invoice not found.', 404);
            return;
        }
        if (($sale['status'] ?? 'COMPLETED') === 'VOID') {
            Response::error('This sale has been voided; returns cannot be processed against it.', 409);
            return;
        }

        Database::beginTransaction();

        try {
            // Locked re-check so a concurrent void cannot slip past.
            $lockStmt = $pdo->prepare('SELECT status FROM sales WHERE id = ? FOR UPDATE');
            $lockStmt->execute([$saleId]);
            if (($lockStmt->fetchColumn() ?: 'COMPLETED') === 'VOID') {
                throw new CustomerPaymentException('This sale has been voided; returns cannot be processed against it.', 409);
            }
            // Generate Return Number: RET-YYYYMMDD-XXXX
            $datePrefix = date('Ymd');
            $retCount = (int)$pdo->query("SELECT COUNT(*) FROM sales_returns WHERE return_number LIKE 'RET-{$datePrefix}-%'")->fetchColumn() + 1;
            $returnNumber = sprintf("RET-%s-%04d", $datePrefix, $retCount);

            $totalRefund = 0.00;
            $processedReturns = [];

            $itemStmt = $pdo->prepare("SELECT * FROM sale_items WHERE id = ? AND sale_id = ?");
            $prodStmt = $pdo->prepare("SELECT purchase_price, current_stock FROM products WHERE id = ?");

            foreach ($returnItems as $ri) {
                $saleItemId = (int)($ri['sale_item_id'] ?? 0);
                $productId = (int)($ri['product_id'] ?? 0);
                $returnQty = (float)($ri['quantity'] ?? 0);

                if ($returnQty <= 0) {
                    continue;
                }

                $originalItem = null;
                if ($saleItemId > 0) {
                    $itemStmt->execute([$saleItemId, $saleId]);
                    $originalItem = $itemStmt->fetch(PDO::FETCH_ASSOC);
                } elseif ($productId > 0) {
                    $itemByProd = $pdo->prepare("SELECT * FROM sale_items WHERE sale_id = ? AND product_id = ? LIMIT 1");
                    $itemByProd->execute([$saleId, $productId]);
                    $originalItem = $itemByProd->fetch(PDO::FETCH_ASSOC);
                    if ($originalItem) {
                        $saleItemId = (int)$originalItem['id'];
                    }
                }

                if (!$originalItem) {
                    throw new \Exception("Sale item #" . ($saleItemId ?: $productId) . " does not belong to invoice #{$sale['invoice_number']}.");
                }

                $maxReturnable = (float)$originalItem['quantity'] - (float)$originalItem['returned_quantity'];
                if ($returnQty > $maxReturnable) {
                    throw new \Exception("Cannot return {$returnQty} units. Maximum remaining returnable quantity is {$maxReturnable}.");
                }

                $unitPrice = (float)$originalItem['unit_price'];
                $lineRefund = round($returnQty * $unitPrice, 2);
                $totalRefund += $lineRefund;

                $prodStmt->execute([$originalItem['product_id']]);
                $prod = $prodStmt->fetch(PDO::FETCH_ASSOC);

                $processedReturns[] = [
                    'sale_item_id'      => $saleItemId,
                    'product_id'        => (int)$originalItem['product_id'],
                    'returned_quantity' => $returnQty,
                    'unit_price'        => $unitPrice,
                    'line_refund'       => $lineRefund,
                    // Stage G: original sale line cost, never today's
                    // purchase price.
                    'unit_cost'         => (float)($originalItem['unit_cost'] ?? 0),
                    'stock_before'      => (float)($prod['current_stock'] ?? 0),
                ];
            }

            $cashRefund = 0.00;
            $ledgerCredit = 0.00;

            if ($refundType === 'CASH_REFUND') {
                $cashRefund = $totalRefund;
            } elseif ($refundType === 'LEDGER_ADJUSTMENT') {
                $ledgerCredit = $totalRefund;
            } else {
                $cashRefund = (float)$request->body('cash_refund_amount', 0);
                $ledgerCredit = round($totalRefund - $cashRefund, 2);
            }

            // 1. Insert Sales Return Master
            $retInsert = $pdo->prepare("
                INSERT INTO sales_returns (
                    return_number, sale_id, customer_id, total_refund_amount, refund_type,
                    cash_refund_amount, ledger_credit_amount, reason, processed_by
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $retInsert->execute([
                $returnNumber, $saleId, $sale['customer_id'], $totalRefund, $refundType,
                $cashRefund, $ledgerCredit, $reason, $userId
            ]);
            $returnId = (int)$pdo->lastInsertId();

            // 2. Process Return Items & Restock
            $retItemInsert = $pdo->prepare("
                INSERT INTO sales_return_items (
                    return_id, sale_item_id, product_id, returned_quantity, unit_price, refund_line_total
                ) VALUES (?, ?, ?, ?, ?, ?)
            ");

            $updateSaleItem = $pdo->prepare("
                UPDATE sale_items SET returned_quantity = returned_quantity + ? WHERE id = ?
            ");

            $restockGlobal = $pdo->prepare("
                UPDATE products SET current_stock = current_stock + ? WHERE id = ?
            ");

            $restockBranch = $pdo->prepare("
                UPDATE branch_stocks SET current_stock = current_stock + ? WHERE branch_id = ? AND product_id = ?
            ");

            $invTxStmt = $pdo->prepare("
                INSERT INTO inventory_transactions (
                    product_id, transaction_type, reference_type, reference_id,
                    quantity, unit_cost, stock_before, stock_after, notes, created_by, branch_id
                ) VALUES (?, 'SALE_RETURN', 'RETURN_NOTE', ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $cogsReversedTotal = 0.00;
            $profitReversedTotal = 0.00;
            foreach ($processedReturns as $pr) {
                $retItemInsert->execute([
                    $returnId, $pr['sale_item_id'], $pr['product_id'], $pr['returned_quantity'],
                    $pr['unit_price'], $pr['line_refund']
                ]);

                $updateSaleItem->execute([$pr['returned_quantity'], $pr['sale_item_id']]);
                $restockGlobal->execute([$pr['returned_quantity'], $pr['product_id']]);
                $restockBranch->execute([$pr['returned_quantity'], $sale['branch_id'], $pr['product_id']]);

                // Stage G: restore the original batches at original
                // cost/price and reverse COGS/profit proportionally.
                $restore = InventoryBatchHelper::restoreStockForReturn(
                    $pdo,
                    $pr['product_id'],
                    (int)$sale['branch_id'],
                    $pr['returned_quantity'],
                    $returnId,
                    $pr['unit_cost'],
                    $pr['sale_item_id'],
                    $pr['unit_price']
                );
                $cogsReversedTotal += $restore['cogs_reversed'];
                $profitReversedTotal += round($pr['line_refund'] - $restore['cogs_reversed'], 2);
                $pdo->prepare(
                    "UPDATE sale_items SET line_profit = line_profit - ? WHERE id = ?"
                )->execute([
                    round($pr['line_refund'] - $restore['cogs_reversed'], 2),
                    $pr['sale_item_id'],
                ]);

                $invTxStmt->execute([
                    $pr['product_id'],
                    $returnId,
                    $pr['returned_quantity'],
                    $pr['unit_cost'],
                    $pr['stock_before'],
                    $pr['stock_before'] + $pr['returned_quantity'],
                    "Sale return #{$returnNumber} on Invoice #{$sale['invoice_number']}",
                    $userId,
                    $sale['branch_id']
                ]);
            }

            // 3. Update Sale Net Total, Returned Amount and reversed
            // COGS/profit (Stage G) so reports stay exact after returns.
            $pdo->prepare("
                UPDATE sales SET
                    net_total = grand_total - (returned_amount + ?),
                    returned_amount = returned_amount + ?,
                    cogs_total = cogs_total - ?,
                    gross_profit = gross_profit - ?
                WHERE id = ?
            ")->execute([
                $totalRefund, $totalRefund,
                round($cogsReversedTotal, 2), round($profitReversedTotal, 2),
                $saleId,
            ]);

            // 4. Update Customer Ledger Balance if Ledger Credit
            if ($ledgerCredit > 0) {
                $pdo->prepare("
                    UPDATE customers SET 
                        outstanding_balance = outstanding_balance - ?
                    WHERE id = ?
                ")->execute([$ledgerCredit, $sale['customer_id']]);
            }

            // 5. If Cash Refund and active shift, update drawer cash refunds
            if ($cashRefund > 0 && !empty($sale['shift_id'])) {
                $pdo->prepare("
                    UPDATE cash_drawer_shifts SET 
                        cash_refunds_amount = cash_refunds_amount + ?
                    WHERE id = ?
                ")->execute([$cashRefund, $sale['shift_id']]);
            }

            Auth::logAudit(
                $userId,
                'SALES_RETURN',
                'Sales',
                $saleId,
                "Processed return #{$returnNumber} for Rs. " . number_format($totalRefund, 2) . " on invoice #{$sale['invoice_number']}",
                $request->getClientIp()
            );

            Database::commit();

            Response::success([
                'return_id'           => $returnId,
                'return_number'       => $returnNumber,
                'total_refund_amount' => $totalRefund,
                'cash_refund_amount'  => $cashRefund,
                'ledger_credit'       => $ledgerCredit,
                'cogs_reversed'       => round($cogsReversedTotal, 2),
                'profit_reversed'     => round($profitReversedTotal, 2),
            ], "Return #{$returnNumber} processed successfully!", 201);
        } catch (CustomerPaymentException $e) {
            Database::rollBack();
            Response::error($e->getMessage(), $e->status());
        } catch (\Throwable $e) {
            Database::rollBack();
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

        $headerKey = $request->header('idempotency-key');
        $bodyKey = $request->body('idempotency_key');
        if ($headerKey !== null && $bodyKey !== null
            && (!is_string($bodyKey) || trim($headerKey) !== trim($bodyKey))) {
            Response::error('Idempotency-Key header and idempotency_key field do not match.', 422);
            return;
        }

        try {
            $result = CustomerPaymentService::recordInvoicePayment($session, $saleId, [
                'amount' => $request->body('amount'),
                'payment_method' => $request->body('payment_method', 'Cash'),
                'reference_no' => $request->body('reference_no'),
                'notes' => $request->body('notes'),
                'idempotency_key' => $headerKey ?? $bodyKey,
            ], $request->getClientIp());
        } catch (CustomerPaymentException $e) {
            Response::error($e->getMessage(), $e->status());
            return;
        } catch (\Throwable $e) {
            error_log('Failed to record invoice payment: ' . $e->getMessage());
            Response::error('Unable to record payment. Please check details and try again.', 500);
            return;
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
     */
    public function delivery(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';
        $saleId = (int)($params['id'] ?? 0);
        $items = $request->body('items', []); // [{ sale_item_id, delivered_quantity }]
        $notes = trim((string)$request->body('notes', ''));

        if (empty($items) || !is_array($items)) {
            Response::error('Delivery items list is required.', 400);
            return;
        }

        $pdo = Database::getConnection();

        $saleStmt = $pdo->prepare("SELECT * FROM sales WHERE id = ?");
        $saleStmt->execute([$saleId]);
        $sale = $saleStmt->fetch(PDO::FETCH_ASSOC);

        if (!$sale) {
            Response::error('Sale invoice not found.', 404);
            return;
        }

        if (!$isAdmin && (int)($sale['branch_id'] ?? 0) !== (int)$session['branchId']) {
            Response::error('Sale invoice not found.', 404);
            return;
        }
        if (($sale['status'] ?? 'COMPLETED') === 'VOID') {
            Response::error('This sale has been voided; delivery cannot be recorded against it.', 409);
            return;
        }

        Database::beginTransaction();

        try {
            $lockStmt = $pdo->prepare('SELECT status FROM sales WHERE id = ? FOR UPDATE');
            $lockStmt->execute([$saleId]);
            if (($lockStmt->fetchColumn() ?: 'COMPLETED') === 'VOID') {
                throw new CustomerPaymentException('This sale has been voided; delivery cannot be recorded against it.', 409);
            }
            $itemStmt = $pdo->prepare("SELECT * FROM sale_items WHERE id = ? AND sale_id = ?");
            $updateItem = $pdo->prepare("
                UPDATE sale_items SET 
                    delivered_quantity = delivered_quantity + ?,
                    remaining_quantity = remaining_quantity - ?
                WHERE id = ?
            ");

            $logInsert = $pdo->prepare("
                INSERT INTO sale_delivery_logs (
                    sale_id, sale_item_id, delivered_quantity, total_delivered_after,
                    remaining_after, notes, recorded_by
                ) VALUES (?, ?, ?, ?, ?, ?, ?)
            ");

            foreach ($items as $it) {
                $saleItemId = (int)$it['sale_item_id'];
                $delQty = (float)$it['delivered_quantity'];

                if ($delQty <= 0) {
                    continue;
                }

                $itemStmt->execute([$saleItemId, $saleId]);
                $item = $itemStmt->fetch(PDO::FETCH_ASSOC);

                if (!$item) {
                    throw new \Exception("Sale item #{$saleItemId} not found.");
                }

                $remaining = (float)($item['remaining_quantity'] ?? 0);
                if ($delQty > $remaining) {
                    throw new \Exception("Cannot deliver {$delQty} units. Only {$remaining} units remain pending.");
                }

                $newDelivered = (float)($item['delivered_quantity'] ?? 0) + $delQty;
                $newRemaining = $remaining - $delQty;

                $updateItem->execute([$delQty, $delQty, $saleItemId]);
                $logInsert->execute([
                    $saleId, $saleItemId, $delQty, $newDelivered, $newRemaining, $notes, $session['userId']
                ]);
            }

            // Check if any items still have remaining quantity
            $remainingCheck = $pdo->prepare("SELECT SUM(remaining_quantity) FROM sale_items WHERE sale_id = ?");
            $remainingCheck->execute([$saleId]);
            $totalRemaining = (float)$remainingCheck->fetchColumn();

            $newDeliveryStatus = ($totalRemaining <= 0) ? 'DELIVERED' : 'PARTIAL_DELIVERY';
            $pdo->prepare("UPDATE sales SET delivery_status = ? WHERE id = ?")->execute([$newDeliveryStatus, $saleId]);

            Auth::logAudit(
                $session['userId'],
                'DELIVERY_FULFILLMENT',
                'Sales',
                $saleId,
                "Recorded goods delivery for invoice #{$sale['invoice_number']} (Status: {$newDeliveryStatus})",
                $request->getClientIp()
            );

            Database::commit();

            Response::success([
                'sale_id'         => $saleId,
                'delivery_status' => $newDeliveryStatus,
                'remaining_total' => $totalRemaining,
            ], 'Delivery updated successfully');
        } catch (CustomerPaymentException $e) {
            Database::rollBack();
            Response::error($e->getMessage(), $e->status());
        } catch (\Throwable $e) {
            Database::rollBack();
            error_log('Failed to update delivery: ' . $e->getMessage());
            Response::error('Failed to update delivery. Please try again.', 500);
        }
    }

    /**
     * PATCH /api/sales/{id}/loading-fee
     */
    public function updateLoadingFee(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $saleId = (int)($params['id'] ?? 0);
        $newFee = max(0.0, round((float)$request->body('loading_fee', 0), 2));

        $pdo = Database::getConnection();
        $saleStmt = $pdo->prepare("SELECT * FROM sales WHERE id = ?");
        $saleStmt->execute([$saleId]);
        $sale = $saleStmt->fetch(PDO::FETCH_ASSOC);

        if (!$sale) {
            Response::error('Invoice not found.', 404);
            return;
        }
        if (($sale['status'] ?? 'COMPLETED') === 'VOID') {
            Response::error('This sale has been voided; its loading fee cannot be changed.', 409);
            return;
        }

        $currentFee = (float)($sale['loading_fee'] ?? 0);
        $diff = $newFee - $currentFee;

        $newGrandTotal = max(0.0, round(((float)$sale['grand_total'] + $diff), 2));
        $newNetTotal = max(0.0, round(((float)($sale['net_total'] ?? $sale['grand_total']) + $diff), 2));
        $newOriginalTotal = max(0.0, round(((float)($sale['original_grand_total'] ?? $sale['grand_total']) + $diff), 2));
        $newDue = max(0.0, round(($newGrandTotal - (float)$sale['paid_amount']), 2));

        $newPaymentStatus = $sale['payment_status'];
        if ($newDue <= 0.01) {
            $newPaymentStatus = 'PAID';
        } elseif ((float)$sale['paid_amount'] > 0) {
            $newPaymentStatus = 'PARTIAL';
        } else {
            $newPaymentStatus = 'DUE';
        }

        Database::beginTransaction();

        try {
            $pdo->prepare("
                UPDATE sales
                SET loading_fee = ?,
                    grand_total = ?,
                    original_grand_total = ?,
                    net_total = ?,
                    due_amount = ?,
                    payment_status = ?
                WHERE id = ? AND status <> 'VOID'
            ")->execute([$newFee, $newGrandTotal, $newOriginalTotal, $newNetTotal, $newDue, $newPaymentStatus, $saleId]);

            if (!empty($sale['customer_id'])) {
                $pdo->prepare("
                    UPDATE customers
                    SET total_purchases = total_purchases + ?,
                        outstanding_balance = outstanding_balance + ?
                    WHERE id = ?
                ")->execute([$diff, $diff, $sale['customer_id']]);
            }

            Database::commit();

            Response::success([
                'loading_fee'    => $newFee,
                'grand_total'    => $newGrandTotal,
                'net_total'      => $newNetTotal,
                'due_amount'     => $newDue,
                'payment_status' => $newPaymentStatus,
            ], 'Loading fee updated successfully.');
        } catch (\Throwable $e) {
            Database::rollBack();
            error_log('Failed to update loading fee: ' . $e->getMessage());
            Response::error('Failed to update loading fee. Please try again.', 500);
        }
    }
}
