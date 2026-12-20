<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\PhoneNumber;
use App\Core\Request;
use App\Core\Response;
use App\Core\InvoiceHelper;
use App\Core\InventoryBatchHelper;
use PDO;

class QuotationsController
{
    // Stage 1 cashier branch security (migration 013 adds
    // quotations.branch_id, nullable; legacy rows stay NULL and are never
    // backfilled). A non-admin's effective branch is the session branch:
    // list/detail/status/convert see only that branch, legacy NULL and
    // other-branch quotations are 404, a mismatched client branch_id is
    // 403 on reads and 422 on writes. ADMIN sees all branches including
    // legacy NULL, may create for an explicit branch, and converting a
    // quotation of another branch converts it in the QUOTATION's branch
    // (stock, batches, branch stock and the sale all use that branch, so
    // the sale never lands in a different branch than the estimate);
    // a legacy NULL quotation converts in the admin's session branch.

    private static function isAdmin(array $session): bool
    {
        return (($session['role'] ?? '') === 'ADMIN');
    }

    /** Parse a client branch_id: null = absent, -1 = 'all'/invalid. */
    private static function requestedBranchId(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', trim($value)))) {
            return (int)$value;
        }
        return -1;
    }

    /** Read guard: effective branch scope (null = all, ADMIN only). */
    private static function readBranchScope(array $session, mixed $requested): ?int
    {
        $branchId = self::requestedBranchId($requested);
        if (!self::isAdmin($session)) {
            if ($branchId !== null && $branchId !== (int)$session['branchId']) {
                Response::error('Forbidden: You can only view quotations for your branch.', 403);
            }
            return (int)$session['branchId'];
        }
        return ($branchId !== null && $branchId > 0) ? $branchId : null;
    }

    /** Write guard for a body branch_id (422 on non-admin mismatch). */
    private static function assertWriteBranch(array $session, mixed $requested): void
    {
        $branchId = self::requestedBranchId($requested);
        if (!self::isAdmin($session)
            && $branchId !== null && $branchId !== (int)$session['branchId']) {
            Response::error('Branch mismatch: you can only act in your session branch.', 422);
        }
    }

    /** True when a non-admin may not touch this quotation row. */
    private static function hiddenFromCashier(array $session, array $quote): bool
    {
        return !self::isAdmin($session)
            && (($quote['branch_id'] ?? null) === null
                || (int)$quote['branch_id'] !== (int)$session['branchId']);
    }

    /**
     * GET /api/quotations
     */
    public function index(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $branchScope = self::readBranchScope($session, $request->query('branch_id'));

        $search = trim((string)$request->query('search', ''));
        $status = $request->query('status');

        $pdo = Database::getConnection();

        $query = "
            SELECT 
                q.*,
                c.name as customer_name,
                c.phone as customer_phone,
                u.name as creator_name,
                b.name as branch_name,
                (SELECT COUNT(*) FROM quotation_items WHERE quotation_id = q.id) as items_count
            FROM quotations q
            LEFT JOIN customers c ON q.customer_id = c.id
            LEFT JOIN users u ON q.created_by = u.id
            LEFT JOIN branches b ON q.branch_id = b.id
            WHERE 1=1
        ";

        $bindings = [];

        if ($branchScope !== null) {
            // Cashier scope also hides legacy NULL-branch quotations.
            $query .= " AND q.branch_id = :branch_id";
            $bindings[':branch_id'] = $branchScope;
        }

        if ($search !== '') {
            $query .= " AND (q.quotation_number LIKE :search_1 OR c.name LIKE :search_2 OR c.phone LIKE :search_3)";
            $bindings[':search_1'] = "%{$search}%";
            $bindings[':search_2'] = "%{$search}%";
            $bindings[':search_3'] = "%{$search}%";
        }

        if ($status && $status !== 'all') {
            $query .= " AND q.status = :status";
            $bindings[':status'] = $status;
        }

        // quotations has no quotation_date column (schema: created_at);
        // ordering by it made the list endpoint 500 on every load.
        $query .= " ORDER BY q.created_at DESC, q.id DESC LIMIT 100";

        $stmt = $pdo->prepare($query);
        $stmt->execute($bindings);
        $quotes = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($quotes as &$q) {
            $q['id'] = (int)$q['id'];
            $q['grand_total'] = (float)$q['grand_total'];
            $q['items_count'] = (int)$q['items_count'];
            $q['branch_id'] = $q['branch_id'] !== null ? (int)$q['branch_id'] : null;
        }

        Response::success($quotes);
    }

    /**
     * GET /api/quotations/{id}
     */
    public function show(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        self::readBranchScope($session, $request->query('branch_id'));
        $id = (int)($params['id'] ?? 0);

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("
            SELECT q.*, c.name as customer_name, c.phone as customer_phone, c.address as customer_address, u.name as creator_name, b.name as branch_name
            FROM quotations q
            LEFT JOIN customers c ON q.customer_id = c.id
            LEFT JOIN users u ON q.created_by = u.id
            LEFT JOIN branches b ON q.branch_id = b.id
            WHERE q.id = ?
        ");
        $stmt->execute([$id]);
        $quote = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$quote || self::hiddenFromCashier($session, $quote)) {
            Response::error('Quotation not found.', 404);
            return;
        }
        $quote['branch_id'] = $quote['branch_id'] !== null ? (int)$quote['branch_id'] : null;

        $itemsStmt = $pdo->prepare("
            SELECT qi.*, p.name as product_name, p.sku, p.unit, p.current_stock
            FROM quotation_items qi
            LEFT JOIN products p ON qi.product_id = p.id
            WHERE qi.quotation_id = ?
            ORDER BY qi.id ASC
        ");
        $itemsStmt->execute([$id]);
        $quote['items'] = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

        Response::success($quote);
    }

    /**
     * POST /api/quotations
     */
    public function store(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        self::assertWriteBranch($session, $request->body('branch_id'));
        // New quotations belong to the session branch; an ADMIN may name
        // another branch explicitly (validated below).
        $requestedBranch = self::requestedBranchId($request->body('branch_id'));
        $branchId = (self::isAdmin($session) && $requestedBranch !== null && $requestedBranch > 0)
            ? $requestedBranch
            : (int)$session['branchId'];

        $customerId = $request->body('customer_id') ? (int)$request->body('customer_id') : null;
        $customerName = trim((string)$request->body('customer_name', ''));
        $customerPhone = trim((string)$request->body('customer_phone', '')) ?: null;
        $projectTitle = trim((string)$request->body('project_title', 'General Construction Estimate')) ?: 'General Construction Estimate';
        $items = $request->body('items', []);
        $subtotal = (float)$request->body('subtotal', 0);
        $discountAmount = (float)$request->body('discount_amount', 0);
        $validUntil = $request->body('valid_until') ?: date('Y-m-d', strtotime('+15 days'));
        $notes = trim((string)$request->body('notes', ''));

        if (empty($items) || !is_array($items)) {
            Response::error('Quotation must contain at least one item.', 400);
            return;
        }

        $pdo = Database::getConnection();

        if ($branchId !== (int)$session['branchId']) {
            $branchStmt = $pdo->prepare('SELECT id FROM branches WHERE id = ?');
            $branchStmt->execute([$branchId]);
            if (!$branchStmt->fetch()) {
                Response::error('Selected branch does not exist.', 422);
                return;
            }
        }

        if ($customerName === '' && $customerId) {
            $custStmt = $pdo->prepare("SELECT name, phone FROM customers WHERE id = ?");
            $custStmt->execute([$customerId]);
            $cRow = $custStmt->fetch(PDO::FETCH_ASSOC);
            if ($cRow) {
                $customerName = $cRow['name'];
                if (!$customerPhone) $customerPhone = $cRow['phone'];
            }
        }

        if ($customerName === '') {
            $customerName = 'Walk-in / Project Estimate';
        }

        if ($subtotal <= 0) {
            foreach ($items as $it) {
                $subtotal += (float)($it['quantity'] ?? 0) * (float)($it['unit_price'] ?? 0);
            }
        }

        $grandTotal = max(0, round($subtotal - $discountAmount, 2));

        Database::beginTransaction();

        try {
            $quoteNumber = InvoiceHelper::generateQuotationNumber($pdo);

            $stmt = $pdo->prepare("
                INSERT INTO quotations (
                    quotation_number, customer_id, customer_name, customer_phone,
                    project_title, valid_until, subtotal, discount_amount, grand_total,
                    status, notes, created_by, branch_id
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'SENT', ?, ?, ?)
            ");
            $stmt->execute([
                $quoteNumber, $customerId, $customerName, $customerPhone,
                $projectTitle, $validUntil, $subtotal, $discountAmount, $grandTotal,
                $notes ?: null, $session['userId'], $branchId
            ]);
            $quoteId = (int)$pdo->lastInsertId();

            $itemStmt = $pdo->prepare("
                INSERT INTO quotation_items (quotation_id, product_id, quantity, unit_price, line_total)
                VALUES (?, ?, ?, ?, ?)
            ");

            foreach ($items as $it) {
                $pId = (int)$it['product_id'];
                $qty = (float)$it['quantity'];
                $price = (float)$it['unit_price'];
                $total = round($qty * $price, 2);

                if ($qty <= 0) continue;

                $itemStmt->execute([$quoteId, $pId, $qty, $price, $total]);
            }

            Auth::logAudit($session['userId'], 'CREATE_QUOTATION', 'Quotations', $quoteId, "Created quotation #{$quoteNumber}", $request->getClientIp());

            Database::commit();

            Response::success(['id' => $quoteId, 'quotation_number' => $quoteNumber, 'grand_total' => $grandTotal, 'branch_id' => $branchId], 'Quotation created successfully', 201);
        } catch (\Throwable $e) {
            Database::rollBack();
            error_log('Failed to create quotation: ' . $e->getMessage());
            Response::error('Failed to create quotation. Please try again.', 500);
        }
    }

    /**
     * PUT /api/quotations/{id}/status
     */
    public function updateStatus(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        self::assertWriteBranch($session, $request->body('branch_id'));
        $id = (int)($params['id'] ?? 0);
        $status = strtoupper(trim((string)$request->body('status', '')));

        $validStatuses = ['PENDING', 'ACCEPTED', 'REJECTED', 'EXPIRED'];
        if (!in_array($status, $validStatuses, true)) {
            Response::error('Invalid quotation status.', 400);
            return;
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare('SELECT id, branch_id FROM quotations WHERE id = ?');
        $stmt->execute([$id]);
        $quote = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$quote || self::hiddenFromCashier($session, $quote)) {
            Response::error('Quotation not found.', 404);
            return;
        }
        $pdo->prepare("UPDATE quotations SET status = ? WHERE id = ?")->execute([$status, $id]);

        Response::success(null, "Quotation status updated to {$status}");
    }

    /**
     * POST /api/quotations/{id}/convert-to-sale (ATOMIC CONVERSION TO SALE INVOICE)
     */
    public function convertToSale(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        self::assertWriteBranch($session, $request->body('branch_id'));
        $id = (int)($params['id'] ?? 0);
        $paymentMethod = trim((string)$request->body('payment_method', 'Cash'));

        $pdo = Database::getConnection();

        Database::beginTransaction();

        try {
            // Lock the quotation row so two conversions cannot both pass
            // the CONVERTED check and create two sales.
            $quoteStmt = $pdo->prepare("SELECT * FROM quotations WHERE id = ? FOR UPDATE");
            $quoteStmt->execute([$id]);
            $quote = $quoteStmt->fetch(PDO::FETCH_ASSOC);

            if (!$quote || self::hiddenFromCashier($session, $quote)) {
                Database::rollBack();
                Response::error('Quotation not found.', 404);
                return;
            }

            if ($quote['status'] === 'CONVERTED') {
                Database::rollBack();
                Response::error('This quotation has already been converted into a sale.', 400);
                return;
            }

            // Conversion branch: a cashier converts only own-branch
            // quotations, in the session branch. An ADMIN converting
            // another branch's quotation converts in that quotation's
            // branch (stock checks, batch consumption, branch stock,
            // inventory transactions and the sale all use it); a legacy
            // NULL-branch quotation converts in the admin's session
            // branch. The quotation row itself keeps its branch.
            $branchId = ($quote['branch_id'] !== null)
                ? (int)$quote['branch_id']
                : (int)$session['branchId'];

            // Fetch quotation items
            $itemsStmt = $pdo->prepare("
                SELECT qi.*, p.purchase_price, p.current_stock
                FROM quotation_items qi
                JOIN products p ON qi.product_id = p.id
                WHERE qi.quotation_id = ?
            ");
            $itemsStmt->execute([$id]);
            $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

            if (empty($items)) {
                Database::rollBack();
                Response::error('Quotation has no items to convert.', 400);
                return;
            }

            // Unified Invoice Number generation via InvoiceHelper
            $invoiceNumber = InvoiceHelper::generateInvoiceNumber($pdo);

            // Check configurable negative stock policy
            $negSettingStmt = $pdo->query("SELECT `value` FROM settings WHERE `key` = 'allow_negative_stock' LIMIT 1");
            $allowNegativeStock = filter_var($negSettingStmt ? $negSettingStmt->fetchColumn() : false, FILTER_VALIDATE_BOOLEAN);

            // Stage G: global AND session-branch stock checks, aggregated
            // per product so duplicate quotation lines cannot oversell.
            $qtyByProduct = [];
            foreach ($items as $it) {
                $qtyByProduct[(int)$it['product_id']] =
                    ($qtyByProduct[(int)$it['product_id']] ?? 0) + (float)$it['quantity'];
            }
            if (!$allowNegativeStock) {
                $pLockStmt = $pdo->prepare("SELECT name, unit, current_stock FROM products WHERE id = ? FOR UPDATE");
                $bsLockStmt = $pdo->prepare(
                    "SELECT current_stock FROM branch_stocks WHERE branch_id = ? AND product_id = ? FOR UPDATE"
                );
                foreach ($qtyByProduct as $checkPid => $checkQty) {
                    $pLockStmt->execute([$checkPid]);
                    $pRow = $pLockStmt->fetch(PDO::FETCH_ASSOC);
                    if ($pRow && (float)$pRow['current_stock'] < $checkQty) {
                        throw new \Exception("Insufficient stock available for '{$pRow['name']}'. Requested: {$checkQty}, Available: " . max(0, (float)$pRow['current_stock']) . " {$pRow['unit']}.");
                    }
                    $bsLockStmt->execute([$branchId, $checkPid]);
                    $branchAvailable = (float)($bsLockStmt->fetchColumn() ?: 0);
                    if ($branchAvailable < $checkQty) {
                        throw new \Exception("Insufficient branch stock available for '" . ($pRow['name'] ?? $checkPid) . "'. Requested: {$checkQty}, Available: " . max(0, $branchAvailable) . " " . ($pRow['unit'] ?? '') . ".");
                    }
                }
            }

            // COGS is finalized from FIFO batch consumption below; the
            // sale row starts at 0 and is updated in this transaction.
            $totalCogs = 0.0;

            $grandTotal = round((float)$quote['grand_total'], 2);
            $reqPaid = $request->body('paid_amount');
            $actualPaid = $reqPaid !== null ? round((float)$reqPaid, 2) : $grandTotal;
            if ($actualPaid < 0 || $actualPaid > $grandTotal + 0.01) {
                throw new \Exception('Paid amount cannot exceed the quotation total.');
            }
            $dueAmount = max(0, round($grandTotal - $actualPaid, 2));
            $paymentStatus = $dueAmount <= 0.01 ? 'PAID' : ($actualPaid > 0 ? 'PARTIAL' : 'DUE');

            // Checkout-payment parity with POS sales: money received at
            // conversion is recorded as a checkout customer_payments row
            // (below), so sale void can reconcile and refund it. Cash
            // received requires the converter's own OPEN shift in the
            // conversion branch, exactly like a cash POS sale; the shift
            // is resolved server-side, never from the client.
            $isCashPayment = strcasecmp($paymentMethod, 'Cash') === 0;
            $shiftId = null;
            if ($actualPaid > 0) {
                $shiftStmt = $pdo->prepare(
                    "SELECT id FROM cash_drawer_shifts
                     WHERE cashier_id = ? AND branch_id = ? AND status = 'OPEN'
                     ORDER BY id DESC LIMIT 1
                     FOR UPDATE"
                );
                $shiftStmt->execute([(int)$session['userId'], $branchId]);
                $openShiftId = $shiftStmt->fetchColumn();
                if ($openShiftId) {
                    $shiftId = (int)$openShiftId;
                } elseif ($isCashPayment) {
                    throw new \Exception('OPEN_SHIFT_REQUIRED: Open your cash drawer shift in this branch before converting a quotation with cash payment.');
                }
            }
            $grossProfit = round($grandTotal - $totalCogs, 2);

            // Conversion inherits the quotation's customer. The POS
            // mandatory-mobile rule applies at POS checkout; a
            // quotation without a customer_id resolves by normalized
            // mobile (same khata identity) or auto-creates as before,
            // so existing quotations keep converting.
            $custId = $quote['customer_id'] ? (int)$quote['customer_id'] : null;
            if (!$custId) {
                $canonicalPhone = PhoneNumber::normalizePkMobile((string)($quote['customer_phone'] ?? ''));
                $custId = $canonicalPhone !== null
                    ? PhoneNumber::findCustomerIdByMobile($pdo, $canonicalPhone)
                    : null;
                if (!$custId) {
                    $insCust = $pdo->prepare("
                        INSERT INTO customers (name, phone, address, credit_limit, is_walk_in)
                        VALUES (?, ?, 'From Quotation', 50000, 0)
                    ");
                    $insCust->execute([$quote['customer_name'], $canonicalPhone ?? ($quote['customer_phone'] ?: '')]);
                    $custId = (int)$pdo->lastInsertId();
                }
            }

            $insSale = $pdo->prepare("
                INSERT INTO sales (
                    invoice_number, customer_id, branch_id, sale_date, subtotal, tax_amount, discount_amount,
                    grand_total, original_grand_total, net_total, returned_amount, cogs_total, gross_profit,
                    paid_amount, tendered_amount, due_amount, payment_method, payment_status, cashier_id, cashier_name, shift_id
                ) VALUES (?, ?, ?, NOW(), ?, 0, ?, ?, ?, ?, 0.00, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $insSale->execute([
                $invoiceNumber,
                $custId,
                $branchId,
                $quote['subtotal'],
                $quote['discount_amount'],
                $grandTotal,
                $grandTotal,
                $grandTotal,
                $totalCogs,
                $grossProfit,
                $actualPaid,
                $actualPaid,
                $dueAmount,
                $paymentMethod,
                $paymentStatus,
                $session['userId'],
                $session['name'] ?? null,
                $shiftId
            ]);
            $saleId = (int)$pdo->lastInsertId();

            $insSaleItem = $pdo->prepare("
                INSERT INTO sale_items (
                    sale_id, product_id, quantity, unit_cost, unit_price, discount, line_total, line_profit,
                    returned_quantity, remaining_quantity
                ) VALUES (?, ?, ?, ?, ?, 0, ?, ?, 0.00, ?)
            ");

            $updateGlobalStock = $pdo->prepare("
                UPDATE products SET current_stock = current_stock - ? WHERE id = ?
            ");

            $updateBranchStock = $pdo->prepare("
                INSERT INTO branch_stocks (branch_id, product_id, current_stock, minimum_stock)
                VALUES (?, ?, -?, 5)
                ON DUPLICATE KEY UPDATE 
                    current_stock = current_stock + VALUES(current_stock) /* VALUES is -qty on sale */
            ");

            $insertTxStmt = $pdo->prepare("
                INSERT INTO inventory_transactions (
                    product_id, transaction_type, reference_type, reference_id,
                    quantity, unit_cost, stock_before, stock_after, notes, created_by, branch_id
                ) VALUES (?, 'SALE', 'INVOICE', ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            foreach ($items as $it) {
                $pId = (int)$it['product_id'];
                $qty = (float)$it['quantity'];
                // Quotation custom price is preserved as revenue; COGS
                // comes from the FIFO batches actually consumed.
                $price = (float)$it['unit_price'];
                $lineTotal = round((float)$it['line_total'], 2);
                $curStock = (float)$it['current_stock'];

                $insSaleItem->execute([$saleId, $pId, $qty, (float)$it['purchase_price'], $price, $lineTotal, 0, $qty]);
                $saleItemId = (int)$pdo->lastInsertId();
                $consumption = InventoryBatchHelper::consumeStockForSale(
                    $pdo, $pId, $branchId, $qty, $saleId, $saleItemId, 'retail'
                );
                $cost = $consumption['effective_unit_cost'];
                $lineCost = $consumption['cogs'];
                $lineProfit = round($lineTotal - $lineCost, 2);
                $totalCogs += $lineCost;
                $pdo->prepare(
                    "UPDATE sale_items SET unit_cost = ?, line_profit = ? WHERE id = ?"
                )->execute([$cost, $lineProfit, $saleItemId]);

                $updateGlobalStock->execute([$qty, $pId]);
                $updateBranchStock->execute([$branchId, $pId, $qty]);

                $insertTxStmt->execute([
                    $pId,
                    $saleId,
                    -$qty,
                    $cost,
                    $curStock,
                    $curStock - $qty,
                    "Sale from Quotation conversion {$quote['quotation_number']} ({$invoiceNumber})",
                    $session['userId'],
                    $branchId
                ]);
            }

            $grossProfit = round($grandTotal - $totalCogs, 2);
            $pdo->prepare("UPDATE sales SET cogs_total = ?, gross_profit = ? WHERE id = ?")
                ->execute([round($totalCogs, 2), $grossProfit, $saleId]);

            if ($dueAmount > 0) {
                $pdo->prepare("
                    UPDATE customers
                    SET total_purchases = total_purchases + ?,
                        total_paid = total_paid + ?,
                        outstanding_balance = outstanding_balance + ?
                    WHERE id = ?
                ")->execute([$grandTotal, $actualPaid, $dueAmount, $custId]);
            } else {
                $pdo->prepare("
                    UPDATE customers 
                    SET total_purchases = total_purchases + ?,
                        total_paid = total_paid + ?
                    WHERE id = ?
                ")->execute([$grandTotal, $actualPaid, $custId]);
            }

            // Record money received at conversion exactly like POS
            // checkout: a customer_payments row linked to the sale with
            // branch_id NULL (the checkout marker sale void reads),
            // COMPLETED by default, no allocation (allocations are khata
            // settlements/advance, not checkout money). Without this row
            // a paid converted sale could never be voided.
            if ($actualPaid > 0) {
                $pdo->prepare("
                    INSERT INTO customer_payments (
                        customer_id, sale_id, amount, payment_method, reference_no, notes, received_by
                    ) VALUES (?, ?, ?, ?, ?, ?, ?)
                ")->execute([
                    $custId, $saleId, $actualPaid, $paymentMethod, $invoiceNumber,
                    "Payment received at quotation conversion for invoice {$invoiceNumber}",
                    (int)$session['userId']
                ]);

                // Drawer metrics by money received, like POS checkout.
                if ($shiftId) {
                    if ($isCashPayment) {
                        $pdo->prepare("
                            UPDATE cash_drawer_shifts SET
                                cash_sales_amount = cash_sales_amount + ?,
                                total_sales_amount = total_sales_amount + ?
                            WHERE id = ?
                        ")->execute([$actualPaid, $actualPaid, $shiftId]);
                    } else {
                        $pdo->prepare("
                            UPDATE cash_drawer_shifts SET
                                other_sales_amount = other_sales_amount + ?,
                                total_sales_amount = total_sales_amount + ?
                            WHERE id = ?
                        ")->execute([$actualPaid, $actualPaid, $shiftId]);
                    }
                }
            }

            $pdo->prepare("UPDATE quotations SET status = 'CONVERTED' WHERE id = ?")->execute([$id]);

            Auth::logAudit(
                $session['userId'],
                'CONVERT_QUOTATION_TO_SALE',
                'Quotations',
                $saleId,
                "Converted quotation {$quote['quotation_number']} to invoice {$invoiceNumber}",
                $request->getClientIp()
            );

            Database::commit();

            Response::success([
                'sale_id'        => $saleId,
                'branch_id'      => $branchId,
                'invoice_number' => $invoiceNumber,
                'cogs_total'     => round($totalCogs, 2),
                'gross_profit'   => $grossProfit,
            ], "Quotation converted to Invoice {$invoiceNumber} successfully!", 201);
        } catch (\Throwable $e) {
            Database::rollBack();
            $msg = $e->getMessage();
            $statusCode = str_contains($msg, 'Insufficient stock') ? 400
                : (str_starts_with($msg, 'OPEN_SHIFT_REQUIRED') ? 409 : 500);
            Response::error(trim(str_replace('OPEN_SHIFT_REQUIRED:', '', $msg)), $statusCode);
        }
    }

    /**
     * DELETE /api/quotations/{id}
     */
    public function destroy(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);

        $pdo = Database::getConnection();
        $pdo->prepare("DELETE FROM quotation_items WHERE quotation_id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM quotations WHERE id = ?")->execute([$id]);

        Response::success(null, 'Quotation deleted successfully');
    }
}
