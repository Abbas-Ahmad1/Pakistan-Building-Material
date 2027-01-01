<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Idempotency;
use App\Core\InputValidation;
use App\Core\InvoiceHelper;
use App\Core\Quantity;
use App\Core\InventoryBatchHelper;
use App\Core\Request;
use App\Core\Response;
use App\Core\SupplierPaymentException;
use App\Core\SupplierPaymentService;
use App\Core\SearchHelper;
use PDO;

class PurchasesController
{

    private static function isDuplicateKeyError(\PDOException $e): bool
    {
        return (string)$e->getCode() === '23000'
            || str_contains($e->getMessage(), '1062');
    }

    /**
     * L-05: a 2dp money input (tax / discount / paid) in exact cents.
     * Missing/empty means zero (existing frontend behaviour); anything
     * negative, non-numeric or finer than a paisa (10.005) is null so
     * the caller rejects it with 422 instead of the database silently
     * rounding the stored tax/discount away from the computed total.
     */
    private static function parseMoneyCents(mixed $raw): ?int
    {
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            return 0;
        }
        return SupplierPaymentService::parseAmountToCents($raw);
    }

    /**
     * L-01/L-05: a unit cost in ten-thousandths of a rupee. Unit cost
     * is DECIMAL(14,4) by design (landed cost), so up to 4dp is exact;
     * a 5th decimal would be rounded by the database while PHP math
     * used the raw value, so it is rejected (null) instead.
     */
    private static function parseUnitCostTenThousandths(mixed $raw): ?int
    {
        if (is_int($raw)) {
            return ($raw >= 0 && $raw <= 9999999999) ? $raw * 10000 : null;
        }
        if (is_float($raw)) {
            if (!is_finite($raw) || $raw < 0 || $raw > 9999999999.9999) {
                return null;
            }
            $tenK = (int)round($raw * 10000);
            if (abs($raw * 10000 - $tenK) > max(0.001, abs($raw) * 0.000000001)) {
                return null;
            }
            return $tenK;
        }
        if (is_string($raw)) {
            $raw = trim($raw);
            if (preg_match('/^(?:([0-9]{1,10})(?:\.([0-9]{0,4}))?|\.([0-9]{1,4}))$/', $raw, $m) !== 1) {
                return null;
            }
            $whole = isset($m[1]) && $m[1] !== '' ? (int)$m[1] : 0;
            $fraction = ($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? '');
            return $whole * 10000 + (int)str_pad($fraction, 4, '0');
        }
        return null;
    }

    /** Exact 4dp unit cost from a DECIMAL(14,4) database string. */
    private static function decimalToTenThousandths(string $value): int
    {
        $value = trim($value);
        $negative = str_starts_with($value, '-');
        if ($negative || str_starts_with($value, '+')) {
            $value = substr($value, 1);
        }
        $parts = explode('.', $value, 2);
        $tenK = ((int)($parts[0] === '' ? '0' : $parts[0])) * 10000;
        if (isset($parts[1])) {
            $tenK += (int)str_pad(substr($parts[1], 0, 4), 4, '0');
            // A value finer than 4dp (should not exist in a DECIMAL(14,4)
            // column) rounds half-up rather than truncating.
            if (isset($parts[1][4]) && $parts[1][4] >= '5') {
                $tenK++;
            }
        }
        return $negative ? -$tenK : $tenK;
    }

    private static function tenThousandthsToDecimal(int $tenK): string
    {
        $sign = $tenK < 0 ? '-' : '';
        $abs = abs($tenK);
        return sprintf('%s%d.%04d', $sign, intdiv($abs, 10000), $abs % 10000);
    }

    /**
     * L-01: line value in cents from a 2dp quantity and a 4dp unit
     * cost, rounded ONCE to the paisa. The old path truncated the
     * unit cost to 2dp first (Rs. 10.1234 became Rs. 10.12), losing
     * the fraction on every unit so the last paisa(s) of a bill
     * could never settle.
     */
    private static function lineCentsFromQtyAndUnit(float $qty, int $unitTenK): int
    {
        $qtyHundredths = (int)round($qty * 100);
        if ($qtyHundredths === 0 || $unitTenK === 0) {
            return 0;
        }
        if (abs($unitTenK) > intdiv(PHP_INT_MAX - 5000, abs($qtyHundredths))) {
            return (int)round((float)$qtyHundredths * (float)$unitTenK / 10000);
        }
        $product = $qtyHundredths * $unitTenK;
        return $product >= 0
            ? intdiv($product + 5000, 10000)
            : -intdiv(-$product + 5000, 10000);
    }

    /** 4dp unit cost implied by an exact line total and quantity. */
    private static function unitTenKFromLineCents(int $lineCents, float $qty): int
    {
        $qtyHundredths = (int)round($qty * 100);
        if ($qtyHundredths <= 0) {
            return 0;
        }
        return (int)round($lineCents * 10000 / $qtyHundredths);
    }

    /** Replay response for an already-created purchase key. */
    private static function replayPurchase(PDO $pdo, string $key, ?string $requestHash = null): bool
    {
        $stmt = $pdo->prepare(
            'SELECT id, purchase_number, grand_total, paid_amount, due_amount,
                    payment_status, branch_id, idempotency_request_hash
             FROM purchases WHERE idempotency_key = ? LIMIT 1'
        );
        $stmt->execute([$key]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$existing) {
            return false;
        }
        if ($requestHash !== null) {
            Idempotency::assertHashMatches($existing['idempotency_request_hash'] ?? null, $requestHash);
        }
        Response::success([
            'purchase_id' => (int)$existing['id'],
            'purchase_number' => $existing['purchase_number'],
            'grand_total' => (float)$existing['grand_total'],
            'paid_amount' => (float)$existing['paid_amount'],
            'due_amount' => (float)$existing['due_amount'],
            'payment_status' => $existing['payment_status'],
            'branch_id' => $existing['branch_id'] !== null ? (int)$existing['branch_id'] : null,
            'advance_applied' => 0.0,
            'advance_remaining' => 0.0,
            'allocations' => [],
            'idempotent_replay' => true,
        ], 'Purchase already recorded. Returning the original purchase.', 200);
        return true; // unreachable: Response::success exits
    }

    /** Replay response for an already-recorded purchase-return key. */
    private static function replayPurchaseReturn(PDO $pdo, string $key, int $purchaseId, ?string $requestHash = null): bool
    {
        $stmt = $pdo->prepare(
            'SELECT pr.id, pr.return_number, pr.purchase_id, p.purchase_number,
                    pr.supplier_id, pr.branch_id, pr.total_amount,
                    pr.credit_applied_amount, pr.advance_amount,
                    pr.idempotency_request_hash,
                    s.payable_balance
             FROM purchase_returns pr
             LEFT JOIN purchases p ON p.id = pr.purchase_id
             LEFT JOIN suppliers s ON s.id = pr.supplier_id
             WHERE pr.idempotency_key = ? LIMIT 1'
        );
        $stmt->execute([$key]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$existing) {
            return false;
        }
        if ($requestHash !== null) {
            Idempotency::assertHashMatches($existing['idempotency_request_hash'] ?? null, $requestHash);
        }
        if ((int)$existing['purchase_id'] !== $purchaseId) {
            Response::error('Idempotency-Key was already used for a return on another purchase bill.', 409);
        }
        $itemStmt = $pdo->prepare(
            'SELECT purchase_item_id, batch_id, product_id, quantity, unit_cost, line_total
             FROM purchase_return_items WHERE return_id = ? ORDER BY id ASC'
        );
        $itemStmt->execute([(int)$existing['id']]);
        $items = [];
        foreach ($itemStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $items[] = [
                'purchase_item_id' => (int)$row['purchase_item_id'],
                'batch_id' => $row['batch_id'] !== null ? (int)$row['batch_id'] : null,
                'product_id' => (int)$row['product_id'],
                'quantity' => (float)$row['quantity'],
                'unit_cost' => (float)$row['unit_cost'],
                'line_total' => (float)$row['line_total'],
            ];
        }
        Response::success([
            'return_id' => (int)$existing['id'],
            'return_number' => $existing['return_number'],
            'purchase_id' => (int)$existing['purchase_id'],
            'purchase_number' => (string)($existing['purchase_number'] ?? ''),
            'supplier_id' => (int)$existing['supplier_id'],
            'branch_id' => (int)$existing['branch_id'],
            'total_amount' => (float)$existing['total_amount'],
            'credit_applied' => (float)$existing['credit_applied_amount'],
            'advance_amount' => (float)$existing['advance_amount'],
            'new_payable_balance' => (float)($existing['payable_balance'] ?? 0),
            'items' => $items,
            'idempotent_replay' => true,
        ], 'Purchase return already recorded. Returning the original return.', 200);
        return true; // unreachable: Response::success exits
    }

    /**
     * GET /api/purchases
     */
    public function index(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        $search = trim((string)$request->query('search', ''));
        $supplierId = $request->query('supplier_id');
        $paymentStatus = $request->query('payment_status');
        $dateFrom = $request->query('date_from');
        $dateTo = $request->query('date_to');
        $limit = max(1, min(1000, (int)($request->query('limit', 100))));
        $offset = max(0, (int)($request->query('offset', 0)));

        $pdo = Database::getConnection();

        $query = "
            SELECT 
                p.id,
                p.purchase_number,
                p.supplier_id,
                p.branch_id,
                b.name as branch_name,
                s.company as supplier_company,
                s.name as supplier_contact,
                p.purchase_date,
                p.subtotal,
                p.tax_amount,
                p.discount_amount,
                p.grand_total,
                p.paid_amount,
                p.due_amount,
                p.returned_amount,
                p.payment_status,
                p.notes,
                p.created_by,
                u.name as creator_name,
                p.created_at,
                (SELECT COUNT(*) FROM purchase_items WHERE purchase_id = p.id) as items_count
            FROM purchases p
            LEFT JOIN suppliers s ON p.supplier_id = s.id
            LEFT JOIN branches b ON b.id = p.branch_id
            LEFT JOIN users u ON p.created_by = u.id
        ";

        // One WHERE for list AND pagination total.
        $where = " WHERE 1=1";
        $bindings = [];

        if ($search !== '') {
            $where .= ' AND (' . SearchHelper::clause('p.purchase_number', ':search_1') . ' OR ' . SearchHelper::clause('s.company', ':search_2') . ' OR ' . SearchHelper::clause('p.notes', ':search_3') . ')';
            $bindings[':search_1'] = SearchHelper::contains($search);
            $bindings[':search_2'] = SearchHelper::contains($search);
            $bindings[':search_3'] = SearchHelper::contains($search);
        }

        if ($supplierId && $supplierId !== 'all') {
            $where .= " AND p.supplier_id = :sup_id";
            $bindings[':sup_id'] = (int)$supplierId;
        }

        if ($paymentStatus && $paymentStatus !== 'all') {
            $where .= " AND p.payment_status = :p_status";
            $bindings[':p_status'] = $paymentStatus;
        }

        if ($dateFrom) {
            $where .= " AND DATE(p.purchase_date) >= :date_from";
            $bindings[':date_from'] = $dateFrom;
        }

        if ($dateTo) {
            $where .= " AND DATE(p.purchase_date) <= :date_to";
            $bindings[':date_to'] = $dateTo;
        }

        $query .= $where . " ORDER BY p.purchase_date DESC, p.id DESC LIMIT :limit OFFSET :offset";

        $stmt = $pdo->prepare($query);
        foreach ($bindings as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $purchases = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($purchases as &$po) {
            $po['id'] = (int)$po['id'];
            $po['supplier_id'] = (int)$po['supplier_id'];
            $po['subtotal'] = (float)$po['subtotal'];
            $po['tax_amount'] = (float)$po['tax_amount'];
            $po['discount_amount'] = (float)$po['discount_amount'];
            $po['grand_total'] = (float)$po['grand_total'];
            $po['paid_amount'] = (float)$po['paid_amount'];
            $po['due_amount'] = (float)$po['due_amount'];
            $po['returned_amount'] = (float)($po['returned_amount'] ?? 0);
            $po['branch_id'] = $po['branch_id'] !== null ? (int)$po['branch_id'] : null;
            $po['items_count'] = (int)$po['items_count'];
        }

        // Aggregate summaries
        $sumStmt = $pdo->query("
            SELECT 
                COUNT(*) as total_orders,
                COALESCE(SUM(grand_total), 0) as total_inward_value,
                COALESCE(SUM(paid_amount), 0) as total_paid,
                COALESCE(SUM(due_amount), 0) as total_due
            FROM purchases
        ");
        $summary = $sumStmt->fetch(PDO::FETCH_ASSOC);

        $countStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM purchases p
             LEFT JOIN suppliers s ON p.supplier_id = s.id" . $where
        );
        $countStmt->execute($bindings);
        $total = (int)$countStmt->fetchColumn();

        Response::success($purchases, '', 200, [
            'summary' => $summary,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
        ]);
    }

    /**
     * GET /api/purchases/{id}
     */
    public function show(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("
            SELECT 
                p.*,
                s.company as supplier_company,
                s.name as supplier_contact,
                s.phone as supplier_phone,
                s.address as supplier_address,
                b.name as branch_name,
                u.name as creator_name
            FROM purchases p
            LEFT JOIN suppliers s ON p.supplier_id = s.id
            LEFT JOIN branches b ON b.id = p.branch_id
            LEFT JOIN users u ON p.created_by = u.id
            WHERE p.id = ?
        ");
        $stmt->execute([$id]);
        $purchase = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$purchase) {
            Response::error('Purchase order not found.', 404);
            return;
        }

        // Line items
        $itemsStmt = $pdo->prepare("
            SELECT pi.*, p.name as product_name, p.sku, p.unit
            FROM purchase_items pi
            LEFT JOIN products p ON pi.product_id = p.id
            WHERE pi.purchase_id = ?
            ORDER BY pi.id ASC
        ");
        $itemsStmt->execute([$id]);
        $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($items as &$it) {
            $it['id'] = (int)$it['id'];
            $it['product_id'] = (int)$it['product_id'];
            $it['quantity'] = (float)$it['quantity'];
            $it['unit_cost'] = (float)$it['unit_cost'];
            $it['line_total'] = (float)$it['line_total'];
        }
        $purchase['items'] = $items;

        // Payment logs
        $payStmt = $pdo->prepare("
            SELECT sp.*, u.name as paid_by_name
            FROM supplier_payments sp
            LEFT JOIN users u ON sp.paid_by = u.id
            WHERE sp.purchase_id = ?
            ORDER BY sp.payment_date DESC, sp.id DESC
            LIMIT 200
        ");
        $payStmt->execute([$id]);
        $purchase['payments'] = $payStmt->fetchAll(PDO::FETCH_ASSOC);
        $purchase['branch_id'] = $purchase['branch_id'] !== null ? (int)$purchase['branch_id'] : null;
        $purchase['returned_amount'] = (float)($purchase['returned_amount'] ?? 0);

        $retStmt = $pdo->prepare("
            SELECT pr.*, u.name as created_by_name
            FROM purchase_returns pr
            LEFT JOIN users u ON pr.created_by = u.id
            WHERE pr.purchase_id = ?
            ORDER BY pr.created_at DESC, pr.id DESC
            LIMIT 100
        ");
        $retStmt->execute([$id]);
        $returns = $retStmt->fetchAll(PDO::FETCH_ASSOC);
        // OPS-04: one IN query for all return items (was N+1).
        $itemsByReturn = [];
        if ($returns !== []) {
            $returnIds = array_map(static fn($r) => (int)$r['id'], $returns);
            $placeholders = implode(',', array_fill(0, count($returnIds), '?'));
            $retItems = $pdo->prepare("
                SELECT pri.*, p.name as product_name
                FROM purchase_return_items pri
                LEFT JOIN products p ON p.id = pri.product_id
                WHERE pri.return_id IN ({$placeholders}) ORDER BY pri.return_id ASC, pri.id ASC
            ");
            $retItems->execute($returnIds);
            foreach ($retItems->fetchAll(PDO::FETCH_ASSOC) as $item) {
                $itemsByReturn[(int)$item['return_id']][] = $item;
            }
        }
        foreach ($returns as &$ret) {
            $ret['items'] = $itemsByReturn[(int)$ret['id']] ?? [];
        }
        $purchase['returns'] = $returns;

        Response::success($purchase);
    }

    /**
     * POST /api/purchases (ATOMIC STOCK INWARD TRANSACTION)
     */
    public function store(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        // FE09: Idempotency-Key is REQUIRED for a purchase.
        $idempotencyKey = Idempotency::parseKey($request);
        if ($idempotencyKey === null) {
            Response::error('Idempotency-Key header is required to create a purchase.', 422);
            return;
        }
        $idempotencyHash = Idempotency::requestHash(
            ['scope' => 'purchase', 'user_id' => (int)$session['userId'], 'branch_id' => (int)$session['branchId']],
            $request->body()
        );
        self::replayPurchase(Database::getConnection(), $idempotencyKey, $idempotencyHash);

        $supplierId = (int)$request->body('supplier_id', 0);
        $items = $request->body('items', []);
        // L-05: tax/discount/paid are 2dp money. Validate the RAW
        // inputs in exact cents: a float cast silently turned
        // "10.005" (or "abc") into a value the DECIMAL(14,2) column
        // then rounded differently from the computed grand total.
        $taxCents = self::parseMoneyCents($request->body('tax_amount'));
        $discountCents = self::parseMoneyCents($request->body('discount_amount'));
        $paidCents = self::parseMoneyCents($request->body('paid_amount'));
        $paymentMethod = trim((string)$request->body('payment_method', 'Bank Transfer'));
        $notes = trim((string)$request->body('notes', ''));
        $branchId = (int)($session['branchId'] ?? 0);
        // B-07: strict branch_id ('1abc'/array used to cast to 1).
        [$branchOk, $requestedBranch] = InputValidation::branchId($request->body('branch_id'));
        if (!$branchOk) {
            Response::error('branch_id must be a valid branch number.', 422);
            return;
        }
        if ($requestedBranch !== null && $requestedBranch !== $branchId) {
            Response::error('Purchase branch must be your session branch. Switch branch first.', 422);
            return;
        }
        if ($taxCents === null || $discountCents === null || $paidCents === null) {
            Response::error(
                'Tax, discount and paid amount must be amounts of zero or more with at most 2 decimal places (for example 100.50).',
                422
            );
            return;
        }
        $paidAmount = $paidCents / 100;

        if ($supplierId <= 0) {
            Response::error('Supplier is required.', 422);
            return;
        }

        if (empty($items) || !is_array($items)) {
            Response::error('Purchase order must contain at least one item.', 422);
            return;
        }

        // Server-calculated totals from item lines (client totals
        // ignored), in exact cents so subtotal + tax - discount =
        // grand total to the paisa (L-05). Unit cost keeps its 4dp
        // precision; each line rounds to cents once (L-01).
        $items = array_values($items);
        $lineCentsByIndex = [];
        $unitTenKByIndex = [];
        $subtotalCents = 0;
        foreach ($items as $itemIdx => $item) {
            if (!is_array($item)) {
                Response::error('Each purchase item must be an object.', 422);
                return;
            }
            // BIZ-11: shared 2dp quantity validator.
            $qty = Quantity::positive($item['quantity'] ?? null);
            $unitTenK = self::parseUnitCostTenThousandths($item['unit_cost'] ?? null);
            if ((int)($item['product_id'] ?? 0) <= 0 || $qty === null || $unitTenK === null) {
                Response::error('Each purchase item needs a product, a quantity greater than zero with at most 2 decimal places and a unit cost of zero or more with at most 4 decimal places.', 422);
                return;
            }
            // Stage G optional per-batch selling prices for this
            // purchase: 2dp money, same rule as tax/discount (L-05).
            foreach (['retail_selling_price', 'wholesale_selling_price', 'new_selling_price'] as $priceField) {
                if (isset($item[$priceField]) && $item[$priceField] !== ''
                    && self::parseMoneyCents($item[$priceField]) === null) {
                    Response::error('Batch selling prices must be amounts of zero or more with at most 2 decimal places.', 422);
                    return;
                }
            }
            $lineCentsByIndex[$itemIdx] = self::lineCentsFromQtyAndUnit($qty, $unitTenK);
            $unitTenKByIndex[$itemIdx] = $unitTenK;
            $subtotalCents += $lineCentsByIndex[$itemIdx];
        }
        $subtotal = $subtotalCents / 100;
        if ($discountCents > $subtotalCents + $taxCents) {
            Response::error('Discount cannot exceed the purchase total.', 422);
            return;
        }
        $grandCents = $subtotalCents + $taxCents - $discountCents;
        $grandTotal = $grandCents / 100;
        // F03: batch/WAC cost is the NET landed cost — tax added and
        // discount removed, allocated proportionally to line value
        // (factor = grand_total / subtotal). E.g. A 10@100 + B 10@300,
        // tax 400, discount 200: factor 4200/4000 = 1.05, batch costs
        // 105 / 315. purchase_items keeps the gross bill cost; only
        // inventory valuation carries the landed cost. A zero-value
        // bill (free goods + tax) spreads the net total by quantity.
        $landedFactor = $subtotal > 0 ? $grandTotal / $subtotal : null;
        $totalItemQty = 0.0;
        foreach ($items as $item) {
            $totalItemQty += (float)($item['quantity'] ?? 0);
        }
        // BIZ-07: allocate the landed total to lines in exact cents
        // (largest remainder), so the sum of landed line values is
        // the grand total to the paisa instead of each line's unit
        // cost being rounded to 2dp first and drifting by qty.
        // Weights are line values (quantity for a zero-value bill).
        // The batch unit cost is then landed-line / qty at 4dp
        // (migration 032), so batch value reconciles within a paisa
        // for ordinary quantities.
        // Landed line totals stay in exact cents (L-05).
        $landedLineCents = [];
        {
            $weights = [];
            $weightSum = 0.0;
            foreach ($items as $idx => $item) {
                $w = $subtotalCents > 0
                    ? (float)$lineCentsByIndex[$idx]
                    : (float)$item['quantity'];
                $weights[$idx] = $w;
                $weightSum += $w;
            }
            $allocatedCents = 0;
            $remainders = [];
            foreach ($weights as $idx => $w) {
                $exact = $weightSum > 0 ? $grandCents * $w / $weightSum : 0.0;
                $floor = (int)floor($exact);
                $landedLineCents[$idx] = $floor;
                $remainders[$idx] = $exact - $floor;
                $allocatedCents += $floor;
            }
            $order = array_keys($remainders);
            usort($order, static fn($a, $b) => $remainders[$b] <=> $remainders[$a]);
            for ($i = 0; $allocatedCents < $grandCents && $order !== []; $i++) {
                $landedLineCents[$order[$i % count($order)]]++;
                $allocatedCents++;
            }
        }
        // L-05: no silent one-paisa overpayment; paid + due must foot
        // to the grand total exactly.
        if ($paidCents > $grandCents) {
            Response::error('Paid amount cannot exceed the purchase total.', 422);
            return;
        }
        $dueCents = $grandCents - $paidCents;
        $dueAmount = $dueCents / 100;
        // Canonical payment method; cash initial payment needs open shift.
        try {
            $normalizedPayment = SupplierPaymentService::normalizeInput(
                ['amount' => max($paidAmount, 0.01), 'payment_method' => $paymentMethod], null
            );
            $paymentMethod = $normalizedPayment['method'];
        } catch (SupplierPaymentException $e) {
            Response::error($e->getMessage(), $e->status());
            return;
        }

        $paymentStatus = 'PAID';
        if ($dueAmount > 0 && $paidAmount > 0) {
            $paymentStatus = 'PARTIAL';
        } elseif ($dueAmount > 0 && $paidAmount <= 0) {
            $paymentStatus = 'DUE';
        }

        $pdo = Database::getConnection();
        Database::beginTransaction();

        try {
            $supplier = SupplierPaymentService::lockSupplier($pdo, $supplierId);
            // S-25: no new purchase from an INACTIVE supplier.
            // (Paying/returning against an existing bill stays
            // allowed so payable/advance never gets trapped.)
            if (strtoupper((string)($supplier['status'] ?? 'ACTIVE')) !== 'ACTIVE') {
                throw new SupplierPaymentException(
                    'Supplier is INACTIVE, so a new purchase cannot be recorded for them. '
                    . 'Reactivate the supplier first, or choose an active supplier.',
                    422
                );
            }
            SupplierPaymentService::lockActiveBranch($pdo, $branchId);
            $shiftId = $paidAmount > 0
                ? SupplierPaymentService::lockCashShiftIfNeeded(
                    $pdo, $paymentMethod, $branchId, (int)$session['userId'],
                    'recording a cash purchase payment')
                : null;
            // S-15 canonical lock order: product rows (then branch
            // stock rows) in ASCENDING product_id before the PO
            // number lock and before any inward, matching sale
            // store. Locking in cart order inside
            // processStockInward let two reversed purchases (or a
            // purchase vs a sale) deadlock. S-25: an inactive /
            // discontinued product cannot be purchased either.
            $lockProductIds = array_values(array_unique(array_map(
                static fn($it) => (int)$it['product_id'], $items
            )));
            sort($lockProductIds);
            foreach ($lockProductIds as $lockPid) {
                $lockStmt = $pdo->prepare(
                    'SELECT id, name, status FROM products WHERE id = ? FOR UPDATE'
                );
                $lockStmt->execute([$lockPid]);
                $lockedProduct = $lockStmt->fetch(PDO::FETCH_ASSOC);
                if (!$lockedProduct) {
                    throw new \Exception("Product ID #{$lockPid} not found in catalog.");
                }
                if (($lockedProduct['status'] ?? 'active') !== 'active') {
                    throw new SupplierPaymentException(
                        "'{$lockedProduct['name']}' is {$lockedProduct['status']} and cannot be purchased. "
                        . 'Reactivate it first if this is a mistake.',
                        422
                    );
                }
                $bsLock = $pdo->prepare(
                    'SELECT id FROM branch_stocks WHERE branch_id = ? AND product_id = ? FOR UPDATE'
                );
                $bsLock->execute([$branchId, $lockPid]);
                $bsLock->fetchColumn();
            }
            // 1. Generate Unique PO Number: PO-YYYYMMDD-XXXX
            $poNumber = InvoiceHelper::generatePurchaseNumber($pdo);

            // 2. Insert Purchases Master
            $insPO = $pdo->prepare("
                INSERT INTO purchases (
                    purchase_number, supplier_id, branch_id, purchase_date, subtotal, tax_amount,
                    discount_amount, grand_total, paid_amount, due_amount, payment_status,
                    notes, created_by, idempotency_key, idempotency_request_hash
                ) VALUES (?, ?, ?, NOW(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $insPO->execute([
                $poNumber, $supplierId, $branchId,
                SupplierPaymentService::centsToDecimal($subtotalCents),
                SupplierPaymentService::centsToDecimal($taxCents),
                SupplierPaymentService::centsToDecimal($discountCents),
                SupplierPaymentService::centsToDecimal($grandCents),
                SupplierPaymentService::centsToDecimal($paidCents),
                SupplierPaymentService::centsToDecimal($dueCents),
                $paymentStatus, $notes ?: null,
                $session['userId'], $idempotencyKey,
                $idempotencyKey !== null ? $idempotencyHash : null
            ]);
            $purchaseId = (int)$pdo->lastInsertId();

            // 3. Process Items & Update Stock
            $insItem = $pdo->prepare("
                INSERT INTO purchase_items (
                    purchase_id, product_id, quantity, unit_cost, line_total
                ) VALUES (?, ?, ?, ?, ?)
            ");

            $updateProductStock = $pdo->prepare("
                UPDATE products SET 
                    current_stock = current_stock + ?,
                    purchase_price = ?,
                    updated_at = NOW()
                WHERE id = ?
            ");

            $updateBranchStock = $pdo->prepare("
                INSERT INTO branch_stocks (branch_id, product_id, current_stock, minimum_stock)
                VALUES (?, ?, ?, 5.00)
                ON DUPLICATE KEY UPDATE current_stock = current_stock + VALUES(current_stock)
            ");

            $invTxStmt = $pdo->prepare("
                INSERT INTO inventory_transactions (
                    product_id, transaction_type, reference_type, reference_id,
                    quantity, unit_cost, stock_before, stock_after, notes, created_by, branch_id
                ) VALUES (?, 'PURCHASE', 'PURCHASE_ORDER', ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            $prodQuery = $pdo->prepare("SELECT id, name, purchase_price, current_stock FROM products WHERE id = ?");

            foreach ($items as $itemIdx => $it) {
                $pId = (int)$it['product_id'];
                $qty = (float)$it['quantity'];
                // BIZ-07: 4dp unit cost from the exact landed line
                // total allocated above (residual-safe).
                $landedUnitCost = self::unitTenKFromLineCents(
                    $landedLineCents[$itemIdx] ?? $lineCentsByIndex[$itemIdx],
                    $qty
                ) / 10000;

                $prodQuery->execute([$pId]);
                $prod = $prodQuery->fetch(PDO::FETCH_ASSOC);

                if (!$prod) {
                    throw new \Exception("Product ID #{$pId} not found in catalog.");
                }

                $stockBefore = (float)$prod['current_stock'];
                $stockAfter = $stockBefore + $qty;

                // Insert item at its exact 4dp cost / paisa line total.
                $insItem->execute([
                    $purchaseId, $pId, $qty,
                    self::tenThousandthsToDecimal($unitTenKByIndex[$itemIdx]),
                    SupplierPaymentService::centsToDecimal($lineCentsByIndex[$itemIdx]),
                ]);
                $purchaseItemId = (int)$pdo->lastInsertId();

                // Batch/WAC first: helper reads pre-purchase stock to compute
                // weighted average; incrementing stock before it double-counts.
                // F03: inward at NET landed cost (tax/discount allocated).
                $batchResult = InventoryBatchHelper::processStockInward(
                    $pdo,
                    $pId,
                    $branchId,
                    $qty,
                    $landedUnitCost,
                    $purchaseId,
                    $supplierId,
                    $it['batch_number'] ?? null,
                    $session['userId'],
                    'PURCHASE_ORDER',
                    // retail_selling_price, with new_selling_price as the
                    // purchase form's existing field name (alias).
                    isset($it['retail_selling_price']) && $it['retail_selling_price'] !== ''
                        ? (float)$it['retail_selling_price']
                        : (isset($it['new_selling_price']) && $it['new_selling_price'] !== ''
                            ? (float)$it['new_selling_price'] : null),
                    isset($it['wholesale_selling_price']) && $it['wholesale_selling_price'] !== ''
                        ? (float)$it['wholesale_selling_price'] : null,
                    $purchaseItemId
                );

                // Update branch stock after WAC calculation, then
                // re-derive global stock from the branch sum (S-29:
                // incrementing preserved any global desync).
                $updateBranchStock->execute([$branchId, $pId, $qty]);
                $pdo->prepare(
                    "UPDATE products SET current_stock = COALESCE((
                         SELECT SUM(current_stock) FROM branch_stocks WHERE product_id = ?
                     ), 0), updated_at = NOW() WHERE id = ?"
                )->execute([$pId, $pId]);

                // Inventory transaction audit
                $invTxStmt->execute([
                    $pId, $purchaseId, $qty, $landedUnitCost, $stockBefore, $stockAfter,
                    "Stock inward from PO #{$poNumber} (Batch: {$batchResult['batch_number']})", $session['userId'], $branchId
                ]);
            }

            // 4. Supplier totals: payable rises only by the due part.
            $pdo->prepare("
                UPDATE suppliers SET
                    total_purchases = total_purchases + ?,
                    paid_amount = paid_amount + ?,
                    payable_balance = payable_balance + ?
                WHERE id = ?
            ")->execute([
                SupplierPaymentService::centsToDecimal($grandCents),
                SupplierPaymentService::centsToDecimal($paidCents),
                SupplierPaymentService::centsToDecimal($dueCents),
                $supplierId,
            ]);

            // 5. Initial payment with allocation (drawer counts it once
            // through supplier_payments.shift_id for cash).
            if ($paidCents > 0) {
                $initialPaymentId = SupplierPaymentService::insertPayment(
                    $pdo, $supplierId, $branchId, $shiftId, $purchaseId,
                    ['amount_cents' => $paidCents,
                     'method' => $paymentMethod, 'reference_no' => $poNumber,
                     'notes' => "Initial payment for PO #{$poNumber}", 'idempotency_key' => null],
                    (int)$session['userId'], null
                );
                SupplierPaymentService::applyAllocation(
                    $pdo, $initialPaymentId, null, $supplierId, $branchId, (int)$session['userId'],
                    ['type' => 'purchase', 'id' => $purchaseId, 'purchase_number' => $poNumber,
                     'paid_cents' => 0,
                     'remaining_cents' => $grandCents],
                    $paidCents
                );
                // applyAllocation rewrote paid/due from paid_cents=0; restore
                // the true due (grand - initial paid) before advance step.
                $pdo->prepare('UPDATE purchases SET paid_amount = ?, due_amount = ?, payment_status = ? WHERE id = ?')
                    ->execute([
                        SupplierPaymentService::centsToDecimal($paidCents),
                        SupplierPaymentService::centsToDecimal($dueCents),
                        $paymentStatus, $purchaseId,
                    ]);
            }

            // 6. Existing advance settles remaining due immediately.
            $advance = ['advance_applied' => 0.0, 'advance_remaining' => 0.0, 'allocations' => []];
            if ($dueCents > 0) {
                $advance = SupplierPaymentService::consumeAdvance($pdo, $supplierId, $branchId, [
                    'type' => 'purchase', 'id' => $purchaseId, 'purchase_number' => $poNumber,
                    'paid_cents' => $paidCents,
                    'remaining_cents' => $dueCents,
                ], (int)$session['userId']);
                $advanceAppliedCents = (int)round((float)$advance['advance_applied'] * 100);
                if ($advanceAppliedCents > 0) {
                    $paidCents += $advanceAppliedCents;
                    $dueCents -= $advanceAppliedCents;
                    $paidAmount = $paidCents / 100;
                    $dueAmount = $dueCents / 100;
                    // L-05: a remaining paisa is PARTIAL, never PAID.
                    $paymentStatus = $dueCents === 0 ? 'PAID' : 'PARTIAL';
                    $pdo->prepare('UPDATE suppliers SET payable_balance = payable_balance - ? WHERE id = ?')
                        ->execute([SupplierPaymentService::centsToDecimal($advanceAppliedCents), $supplierId]);
                }
            }

            SupplierPaymentService::insertAudit(
                $pdo, (int)$session['userId'], 'CREATE_PURCHASE', 'Purchases', $purchaseId,
                "Created PO #{$poNumber} for {$supplier['company']} - Rs. " . number_format($grandTotal, 2)
                    . ((float)$advance['advance_applied'] > 0
                        ? '. Existing advance Rs. ' . number_format((float)$advance['advance_applied'], 2) . ' applied.'
                        : ''),
                $request->getClientIp()
            );

            Database::commit();

            Response::success([
                'purchase_id'     => $purchaseId,
                'purchase_number' => $poNumber,
                'grand_total'     => $grandTotal,
                'paid_amount'     => $paidAmount,
                'due_amount'      => $dueAmount,
                'payment_status'  => $paymentStatus,
                'branch_id'       => $branchId,
                'advance_applied' => $advance['advance_applied'],
                'advance_remaining' => $advance['advance_remaining'],
                'allocations'     => $advance['allocations'],
            ], "Purchase order #{$poNumber} created and stock updated successfully!", 201);
        } catch (\PDOException $e) {
            Database::rollBack();
            // Lost a concurrent double-submit race on the unique key:
            // return the winner's purchase instead of duplicating stock.
            if ($idempotencyKey !== null && self::isDuplicateKeyError($e)) {
                self::replayPurchase($pdo, $idempotencyKey, $idempotencyHash);
            }
            error_log("Failed to record purchase order: " . $e->getMessage());
            Response::error('Unable to process purchase order. Please verify items and try again.', 500);
        } catch (SupplierPaymentException $e) {
            Database::rollBack();
            Response::error($e->getMessage(), $e->status());
        } catch (\Throwable $e) {
            Database::rollBack();
            error_log("Failed to record purchase order: " . $e->getMessage());
            $notInCatalog = str_contains($e->getMessage(), 'not found in catalog');
            $userMsg = $notInCatalog
                ? $e->getMessage()
                : 'Unable to process purchase order. Please verify items and try again.';
            Response::error($userMsg, $notInCatalog ? 422 : 500); // BE-09
        }
    }

    /** POST /api/purchases/{id}/payments (ADMIN only, bill-specific) */
    public function recordPayment(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) {
            Response::error('Invalid purchase ID.', 422);
            return;
        }
        // BE-14: required; the frontend sends a stable key and the
        // payment service replays a retry instead of duplicating it.
        $idempotencyKey = Idempotency::requireKey($request, 'record a purchase payment');
        try {
            $result = SupplierPaymentService::recordPurchasePayment($session, $id, [
                'amount' => $request->body('amount'),
                'payment_method' => $request->body('payment_method', 'Bank Transfer'),
                'reference_no' => $request->body('reference_no'),
                'notes' => $request->body('notes'),
                'idempotency_key' => $idempotencyKey,
            ], $request->getClientIp());
        } catch (SupplierPaymentException $e) {
            Response::error($e->getMessage(), $e->status());
            return;
        } catch (\Throwable $e) {
            error_log('Failed to record purchase payment: ' . $e->getMessage());
            Response::error('Unable to record purchase payment. Please check details and try again.', 500);
            return;
        }
        Response::success($result,
            $result['idempotent_replay']
                ? 'Payment already recorded. Returning the original payment.'
                : 'Purchase bill payment recorded successfully!',
            $result['idempotent_replay'] ? 200 : 201);
    }

    /**
     * GET /api/purchases/{id}/returnable-batches (ADMIN only, Stage 3)
     *
     * Bill-anchored eligible batches for a purchase return. Branch and
     * supplier are derived from the bill, never from the client. A batch
     * is eligible when it belongs to this bill (purchase_item_id link, or
     * legacy purchase_id link), this supplier, this branch and the item
     * product, and still has remaining quantity.
     */
    public function returnableBatches(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $purchaseId = (int)($params['id'] ?? 0);
        if ($purchaseId <= 0) {
            Response::error('Invalid purchase ID.', 422);
            return;
        }
        $branchId = (int)($session['branchId'] ?? 0);
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare(
            "SELECT p.id, p.purchase_number, p.supplier_id, p.branch_id, p.purchase_date,
                    s.company AS supplier_company, s.name AS supplier_contact,
                    b.name AS branch_name
             FROM purchases p
             LEFT JOIN suppliers s ON s.id = p.supplier_id
             LEFT JOIN branches b ON b.id = p.branch_id
             WHERE p.id = ?"
        );
        $stmt->execute([$purchaseId]);
        $purchase = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$purchase) {
            Response::error('Purchase bill not found.', 404);
            return;
        }
        if ($purchase['branch_id'] === null) {
            Response::error(
                'This purchase bill has no branch recorded, so returns cannot be recorded automatically. Please correct the purchase branch first.',
                422
            );
            return;
        }
        if ((int)$purchase['branch_id'] !== $branchId) {
            Response::error(
                'Forbidden: This purchase bill belongs to another branch. Switch to that branch to record its return.',
                403
            );
            return;
        }

        $itemStmt = $pdo->prepare(
            "SELECT pi.id, pi.product_id, pi.quantity, pi.unit_cost,
                    pr.name AS product_name, pr.sku, pr.unit,
                    COALESCE((SELECT SUM(pri.quantity) FROM purchase_return_items pri
                              WHERE pri.purchase_item_id = pi.id), 0) AS already_returned
             FROM purchase_items pi
             LEFT JOIN products pr ON pr.id = pi.product_id
             WHERE pi.purchase_id = ?
             ORDER BY pi.id ASC"
        );
        $itemStmt->execute([$purchaseId]);
        $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

        $batchStmt = $pdo->prepare(
            "SELECT ib.id AS batch_id, ib.batch_number, ib.purchase_item_id,
                    ib.product_id, ib.initial_quantity, ib.remaining_quantity,
                    ib.unit_cost, ib.retail_selling_price, ib.wholesale_selling_price,
                    ib.received_date
             FROM inventory_batches ib
             WHERE ib.branch_id = ?
               AND ib.supplier_id = ?
               AND ib.remaining_quantity > 0
               AND (ib.purchase_id = ?
                    OR ib.purchase_item_id IN (
                        SELECT id FROM purchase_items WHERE purchase_id = ?
                    ))
             ORDER BY ib.received_date ASC, ib.id ASC"
        );
        $batchStmt->execute([$branchId, (int)$purchase['supplier_id'], $purchaseId, $purchaseId]);
        $batches = $batchStmt->fetchAll(PDO::FETCH_ASSOC);

        $responseItems = [];
        // S-21: a batch linked only at purchase level (no
        // purchase_item_id) belongs to ONE line of its product,
        // not to every line: listing it under each duplicate-
        // product line double-counted its remaining quantity.
        $assignedBatchIds = [];
        foreach ($items as $item) {
            $itemBatches = [];
            foreach ($batches as $batch) {
                $linkedItem = $batch['purchase_item_id'] !== null
                    ? (int)$batch['purchase_item_id'] : null;
                $belongs = $linkedItem !== null
                    ? $linkedItem === (int)$item['id']
                    : ((int)$batch['product_id'] === (int)$item['product_id']
                        && !isset($assignedBatchIds[(int)$batch['batch_id']]));
                if (!$belongs) {
                    continue;
                }
                $assignedBatchIds[(int)$batch['batch_id']] = true;
                $itemBatches[] = [
                    'batch_id' => (int)$batch['batch_id'],
                    'batch_number' => $batch['batch_number'],
                    'purchase_item_id' => $linkedItem,
                    'product_id' => (int)$batch['product_id'],
                    'original_quantity' => (float)$batch['initial_quantity'],
                    'remaining_quantity' => (float)$batch['remaining_quantity'],
                    'unit_cost' => (float)$batch['unit_cost'],
                    'retail_selling_price' => (float)$batch['retail_selling_price'],
                    'wholesale_selling_price' => (float)$batch['wholesale_selling_price'],
                    'received_date' => $batch['received_date'],
                ];
            }
            $purchased = (float)$item['quantity'];
            $already = (float)$item['already_returned'];
            $responseItems[] = [
                'purchase_item_id' => (int)$item['id'],
                'product_id' => (int)$item['product_id'],
                'product_name' => $item['product_name'],
                'sku' => $item['sku'],
                'unit' => $item['unit'],
                'purchased_quantity' => $purchased,
                'already_returned' => $already,
                'returnable_quantity' => max(0.0, round($purchased - $already, 2)),
                'unit_cost' => (float)$item['unit_cost'],
                'batches' => $itemBatches,
            ];
        }

        Response::success([
            'purchase_id' => $purchaseId,
            'purchase_number' => $purchase['purchase_number'],
            'supplier_id' => (int)$purchase['supplier_id'],
            'supplier_company' => $purchase['supplier_company'],
            'supplier_contact' => $purchase['supplier_contact'],
            'branch_id' => $branchId,
            'branch_name' => $purchase['branch_name'],
            'purchase_date' => $purchase['purchase_date'],
            'items' => $responseItems,
        ]);
    }

    /**
     * POST /api/purchases/{id}/returns (ADMIN only, Stage D)
     *
     * Stock decreases branch + global + selected batch (FIFO fallback
     * when no batch_id is sent). Return credit first
     * reduces this bill's due; excess becomes supplier advance (allocation
     * source = the return) consumable by later bills/opening payables.
     * WAC is recalculated removing returned value at original unit cost.
     */
    public function createReturn(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $purchaseId = (int)($params['id'] ?? 0);
        if ($purchaseId <= 0) {
            Response::error('Invalid purchase ID.', 422);
            return;
        }
        // FE09: Idempotency-Key is REQUIRED for a purchase return.
        $idempotencyKey = Idempotency::parseKey($request);
        if ($idempotencyKey === null) {
            Response::error('Idempotency-Key header is required to record a purchase return.', 422);
            return;
        }
        $idempotencyHash = Idempotency::requestHash(
            ['scope' => 'purchase_return', 'purchase_id' => $purchaseId, 'user_id' => (int)$session['userId']],
            $request->body()
        );
        self::replayPurchaseReturn(Database::getConnection(), $idempotencyKey, $purchaseId, $idempotencyHash);
        $reason = SupplierPaymentService::optionalText($request->body('reason'), 1000);
        if ($reason === false || $reason === null) {
            Response::error('A reason is required for a purchase return.', 422);
            return;
        }
        $items = $request->body('items', []);
        if (!is_array($items) || $items === []) {
            Response::error('Return must contain at least one item.', 422);
            return;
        }
        $branchId = (int)($session['branchId'] ?? 0);
        $userId = (int)$session['userId'];

        $pdo = Database::getConnection();
        $lookup = $pdo->prepare('SELECT supplier_id FROM purchases WHERE id = ?');
        $lookup->execute([$purchaseId]);
        $supplierIdValue = $lookup->fetchColumn();
        if ($supplierIdValue === false) {
            Response::error('Purchase bill not found.', 404);
            return;
        }
        $supplierId = (int)$supplierIdValue;

        Database::beginTransaction();
        try {
            $supplier = SupplierPaymentService::lockSupplier($pdo, $supplierId);
            SupplierPaymentService::lockActiveBranch($pdo, $branchId);

            $stmt = $pdo->prepare(
                'SELECT id, purchase_number, supplier_id, branch_id, subtotal, tax_amount,
                        discount_amount, grand_total, paid_amount,
                        due_amount, returned_amount, payment_status
                 FROM purchases WHERE id = ? FOR UPDATE'
            );
            $stmt->execute([$purchaseId]);
            $purchase = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$purchase || (int)$purchase['supplier_id'] !== $supplierId) {
                throw new SupplierPaymentException('Purchase bill not found.', 404);
            }
            if ($purchase['branch_id'] === null) {
                throw new SupplierPaymentException(
                    'This purchase bill has no branch recorded, so returns cannot be recorded automatically. Please correct the purchase branch first.'
                );
            }
            if ((int)$purchase['branch_id'] !== $branchId) {
                throw new SupplierPaymentException(
                    'Forbidden: This purchase bill belongs to another branch. Switch to that branch to record its return.', 403
                );
            }

            // Validate requested lines against purchased minus returned.
            // Stage 3: a line may name batch_id (specific batch return);
            // absent batch_id keeps the legacy FIFO fallback.
            $requestedLines = [];
            $requested = [];
            foreach ($items as $item) {
                if (!is_array($item)) {
                    throw new SupplierPaymentException('Each return item must be an object.');
                }
                $purchaseItemId = (int)($item['purchase_item_id'] ?? 0);
                $batchIdRaw = $item['batch_id'] ?? null;
                $batchId = ($batchIdRaw === null || $batchIdRaw === '') ? null : (int)$batchIdRaw;
                // BIZ-11: shared 2dp quantity validator.
                $qtyRaw = Quantity::positive($item['quantity'] ?? null);
                if ($purchaseItemId <= 0 || $qtyRaw === null
                    || ($batchId !== null && $batchId <= 0)) {
                    throw new SupplierPaymentException('Each return item needs a purchase item and a quantity greater than zero with at most 2 decimal places.');
                }
                $key = $purchaseItemId . '|' . ($batchId ?? 0);
                if (!isset($requestedLines[$key])) {
                    $requestedLines[$key] = [
                        'purchase_item_id' => $purchaseItemId,
                        'batch_id' => $batchId,
                        'quantity' => 0.0,
                    ];
                }
                $requestedLines[$key]['quantity'] = round($requestedLines[$key]['quantity'] + $qtyRaw, 2);
                $requested[$purchaseItemId] = round(($requested[$purchaseItemId] ?? 0.0) + $qtyRaw, 2);
            }
            $itemIds = array_keys($requested);
            sort($itemIds);
            // Lock every line of the bill, not only the requested
            // ones: L-01 final-return detection below must know
            // whether this return completes the WHOLE bill.
            $itemStmt = $pdo->prepare(
                'SELECT id, product_id, quantity, unit_cost FROM purchase_items
                 WHERE purchase_id = ? ORDER BY id ASC FOR UPDATE'
            );
            $itemStmt->execute([$purchaseId]);
            $allPurchaseItems = [];
            foreach ($itemStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $allPurchaseItems[(int)$row['id']] = $row;
            }
            $purchaseItems = [];
            foreach ($itemIds as $requestedItemId) {
                if (!isset($allPurchaseItems[$requestedItemId])) {
                    throw new SupplierPaymentException('One or more return items do not belong to this purchase bill.');
                }
                $purchaseItems[$requestedItemId] = $allPurchaseItems[$requestedItemId];
            }
            $allItemIds = array_keys($allPurchaseItems);
            $placeholders = implode(',', array_fill(0, count($allItemIds), '?'));
            $returnedStmt = $pdo->prepare(
                "SELECT purchase_item_id, COALESCE(SUM(quantity), 0) AS returned_qty
                 FROM purchase_return_items
                 WHERE purchase_item_id IN ({$placeholders})
                 GROUP BY purchase_item_id"
            );
            $returnedStmt->execute($allItemIds);
            $alreadyReturned = [];
            foreach ($returnedStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $alreadyReturned[(int)$row['purchase_item_id']] = (float)$row['returned_qty'];
            }

            // Bill-level cap per purchase item (all batch lines combined).
            foreach ($requested as $purchaseItemId => $qty) {
                $row = $purchaseItems[$purchaseItemId];
                $maxReturnable = round((float)$row['quantity'] - ($alreadyReturned[$purchaseItemId] ?? 0.0), 2);
                if ($qty > $maxReturnable + 0.001) {
                    throw new SupplierPaymentException(sprintf(
                        'Return quantity %s exceeds returnable quantity %s for purchase item #%d.',
                        rtrim(rtrim(number_format($qty, 2), '0'), '.'),
                        rtrim(rtrim(number_format($maxReturnable, 2), '0'), '.'),
                        $purchaseItemId
                    ));
                }
            }

            // L-01: is this the final return of the whole bill (every
            // line fully returned after it)? If so its credit is set
            // below to the bill's remaining credit exactly
            // (grand_total - already returned_amount), so rounding in
            // earlier partial returns can never leave a last paisa of
            // payable unsettled — or over-credit the supplier.
            $isFinalReturn = $allPurchaseItems !== [];
            foreach ($allPurchaseItems as $allItemId => $allRow) {
                $returnedAfter = ($alreadyReturned[$allItemId] ?? 0.0)
                    + ($requested[$allItemId] ?? 0.0);
                if ($returnedAfter < (float)$allRow['quantity'] - 0.001) {
                    $isFinalReturn = false;
                    break;
                }
            }
            $remainingBillCreditCents = SupplierPaymentService::decimalToCents((string)$purchase['grand_total'])
                - SupplierPaymentService::decimalToCents((string)($purchase['returned_amount'] ?? '0'));

            // Stage 3: lock and validate selected batches. A selected
            // batch must belong to this bill, supplier, branch and item
            // product; quantity may not exceed its remaining quantity
            // (a partially sold batch can only return what remains).
            $batchIds = [];
            foreach ($requestedLines as $reqLine) {
                if ($reqLine['batch_id'] !== null) {
                    $batchIds[] = $reqLine['batch_id'];
                }
            }
            $selectedBatches = [];
            if ($batchIds !== []) {
                $batchIds = array_values(array_unique($batchIds));
                sort($batchIds);
                $batchPlaceholders = implode(',', array_fill(0, count($batchIds), '?'));
                $batchLockStmt = $pdo->prepare(
                    "SELECT id, product_id, branch_id, supplier_id, purchase_id,
                            purchase_item_id, unit_cost, remaining_quantity
                     FROM inventory_batches
                     WHERE id IN ({$batchPlaceholders}) ORDER BY id ASC FOR UPDATE"
                );
                $batchLockStmt->execute($batchIds);
                foreach ($batchLockStmt->fetchAll(PDO::FETCH_ASSOC) as $batchRow) {
                    $selectedBatches[(int)$batchRow['id']] = $batchRow;
                }
                if (count($selectedBatches) !== count($batchIds)) {
                    throw new SupplierPaymentException('One or more selected batches were not found.');
                }
            }

            // Duplicate lines naming the same batch (even under
            // different purchase items) are aggregated before the
            // remaining-quantity check, so together they can never
            // over-return the batch or deplete it partially in silence.
            $qtyByBatch = [];
            foreach ($requestedLines as $reqLine) {
                if ($reqLine['batch_id'] !== null) {
                    $qtyByBatch[$reqLine['batch_id']] =
                        ($qtyByBatch[$reqLine['batch_id']] ?? 0.0) + $reqLine['quantity'];
                }
            }
            foreach ($qtyByBatch as $aggBatchId => $aggQty) {
                $aggRemaining = (float)$selectedBatches[$aggBatchId]['remaining_quantity'];
                if ($aggQty > $aggRemaining + 0.001) {
                    throw new SupplierPaymentException(sprintf(
                        'Return quantity %s exceeds remaining quantity %s in selected batch #%d.',
                        rtrim(rtrim(number_format($aggQty, 2), '0'), '.'),
                        rtrim(rtrim(number_format($aggRemaining, 2), '0'), '.'),
                        $aggBatchId
                    ), 422);
                }
            }

            $lines = [];
            $totalCents = 0;
            foreach ($requestedLines as $reqLine) {
                $purchaseItemId = $reqLine['purchase_item_id'];
                $qty = $reqLine['quantity'];
                $row = $purchaseItems[$purchaseItemId];
                $batchId = $reqLine['batch_id'];
                // L-01: keep the full 4dp unit cost; truncating it to
                // paisa here lost the fraction on every unit returned.
                $unitCostTenK = self::decimalToTenThousandths((string)$row['unit_cost']);
                $alreadyNet = false;
                if ($batchId !== null) {
                    $batch = $selectedBatches[$batchId];
                    $linkedItem = $batch['purchase_item_id'] !== null
                        ? (int)$batch['purchase_item_id'] : null;
                    $belongsToBill = $linkedItem !== null
                        ? $linkedItem === $purchaseItemId
                        : ($batch['purchase_id'] !== null
                            && (int)$batch['purchase_id'] === $purchaseId);
                    if (!$belongsToBill
                        || (int)$batch['product_id'] !== (int)$row['product_id']
                        || (int)$batch['branch_id'] !== $branchId
                        || (int)($batch['supplier_id'] ?? 0) !== $supplierId) {
                        throw new SupplierPaymentException(
                            'Selected batch #' . $batchId . ' does not belong to this purchase bill, supplier, branch and product.'
                        );
                    }
                    $batchCostTenK = self::decimalToTenThousandths((string)$batch['unit_cost']);
                    // F03: a batch from this bill carries either the
                    // legacy gross cost (= bill line cost) or the net
                    // landed cost (line cost x grand_total/subtotal,
                    // tax in, discount out). Anything else is not this
                    // bill's layer. Credit below is scaled ONCE from
                    // the gross line cost, never from the landed batch
                    // cost, so tax/discount is not applied twice.
                    $billSubtotalCents = SupplierPaymentService::decimalToCents((string)$purchase['subtotal']);
                    $billGrandCents = SupplierPaymentService::decimalToCents((string)$purchase['grand_total']);
                    // S-23: compare at LINE level, not per unit. The
                    // batch unit cost is the exact landed line cents
                    // (largest-remainder allocation, ±1 paisa on the
                    // line) divided by quantity at 4dp, so per-unit
                    // drift is legitimately large on a fractional
                    // line (1 paisa over 0.01 units = Rs. 1/unit)
                    // and the old flat 1-paisa/unit tolerance both
                    // rejected those batches and, on a 10,000-unit
                    // line, accepted Rs. 100 of drift. Line tolerance
                    // is the allocation paisa + gross-line rounding
                    // + 4dp unit-cost rounding (half a ten-thousandth
                    // per unit = 0.005 paisa/unit).
                    $purchasedQty = (float)$row['quantity'];
                    $batchLineCents = self::lineCentsFromQtyAndUnit(
                        $purchasedQty, $batchCostTenK
                    );
                    $expectedLineCents = $billSubtotalCents > 0
                        ? (int)round(
                            self::lineCentsFromQtyAndUnit($purchasedQty, $unitCostTenK)
                            * $billGrandCents / $billSubtotalCents
                        )
                        : $batchLineCents;
                    $toleranceCents = 2 + (int)ceil($purchasedQty * 0.005);
                    if ($batchCostTenK !== $unitCostTenK
                        && abs($batchLineCents - $expectedLineCents) > $toleranceCents) {
                        throw new SupplierPaymentException(
                            'Selected batch #' . $batchId . ' cost does not match this purchase bill line.'
                        );
                    }
                    if ($qty > (float)$batch['remaining_quantity'] + 0.001) {
                        throw new SupplierPaymentException(sprintf(
                            'Return quantity %s exceeds remaining quantity %s in selected batch #%d.',
                            rtrim(rtrim(number_format($qty, 2), '0'), '.'),
                            rtrim(rtrim(number_format((float)$batch['remaining_quantity'], 2), '0'), '.'),
                            $batchId
                        ), 422);
                    }
                    // F03: credit base stays the GROSS bill line cost;
                    // the net proportion is applied once below. Using
                    // the landed batch cost here would apply tax/
                    // discount a second time. Only a zero-subtotal
                    // bill (free goods + tax, no proportion exists)
                    // credits at the batch landed cost directly.
                    if ($billSubtotalCents <= 0) {
                        $unitCostTenK = $batchCostTenK;
                        $alreadyNet = true;
                    }
                }
                $lineCents = self::lineCentsFromQtyAndUnit($qty, $unitCostTenK);
                $totalCents += $lineCents;
                $lines[] = [
                    'purchase_item_id' => $purchaseItemId,
                    'batch_id' => $batchId,
                    'product_id' => (int)$row['product_id'],
                    'quantity' => $qty,
                    'unit_cost_ten_k' => $unitCostTenK,
                    'line_cents' => $lineCents,
                    'already_net' => $alreadyNet,
                ];
            }
            if ($totalCents <= 0 && !$isFinalReturn) {
                throw new SupplierPaymentException('Return total must be greater than zero.');
            }

            // Credit is net of the purchase tax/discount proportion:
            // each gross rupee of goods carried grand_total / subtotal
            // of payable (tax share included, discount share removed),
            // so returned goods credit at that same proportion and a
            // full return credits exactly grand_total. This is the
            // SAME net landed cost the batch now carries (F03) —
            // applied here once, from the gross line cost, so it is
            // never double-applied on top of the landed batch cost.
            // Net cents are allocated per line (largest remainder) so
            // line totals sum exactly to the net return total. Stock
            // value/WAC leaves at the actual batch cost below.
            $grossTotalCents = $totalCents;
            $billGrossCents = SupplierPaymentService::decimalToCents((string)$purchase['subtotal']);
            $billNetCents = SupplierPaymentService::decimalToCents((string)$purchase['grand_total']);
            if ($billGrossCents > 0 && $billNetCents !== $billGrossCents) {
                $scalableGrossCents = 0;
                $alreadyNetCents = 0;
                foreach ($lines as $line) {
                    if (!empty($line['already_net'])) {
                        $alreadyNetCents += $line['line_cents'];
                    } else {
                        $scalableGrossCents += $line['line_cents'];
                    }
                }
                $targetNetCents = $alreadyNetCents
                    + (int)round($scalableGrossCents * $billNetCents / $billGrossCents);
                $remainders = [];
                $allocatedCents = $alreadyNetCents;
                foreach ($lines as $idx => $line) {
                    $lines[$idx]['gross_line_cents'] = $line['line_cents'];
                    $lines[$idx]['gross_unit_cost_ten_k'] = $line['unit_cost_ten_k'];
                    if (!empty($line['already_net'])) {
                        continue;
                    }
                    $exact = $line['line_cents'] * $billNetCents / $billGrossCents;
                    $floor = (int)floor($exact);
                    $lines[$idx]['line_cents'] = $floor;
                    $remainders[$idx] = $exact - $floor;
                    $allocatedCents += $floor;
                }
                arsort($remainders);
                foreach (array_keys($remainders) as $idx) {
                    if ($allocatedCents >= $targetNetCents) {
                        break;
                    }
                    $lines[$idx]['line_cents']++;
                    $allocatedCents++;
                }
                foreach ($lines as $idx => $line) {
                    $lines[$idx]['unit_cost_ten_k'] =
                        self::unitTenKFromLineCents($line['line_cents'], $line['quantity']);
                }
                $totalCents = $targetNetCents;
            } else {
                foreach ($lines as $idx => $line) {
                    $lines[$idx]['gross_line_cents'] = $line['line_cents'];
                    $lines[$idx]['gross_unit_cost_ten_k'] = $line['unit_cost_ten_k'];
                }
            }
            // L-01 final settlement: cumulative return credit for a
            // fully returned bill equals its grand total exactly.
            // Earlier partial returns each rounded to the paisa (and,
            // before this fix, truncated 4dp unit costs), so this
            // last return absorbs the residual instead of leaving a
            // paisa of due that no later return can settle. A bill
            // already credited in full settles at zero further credit
            // rather than over-crediting supplier advance.
            if ($isFinalReturn) {
                $targetTotalCents = max(0, $remainingBillCreditCents);
                $deltaCents = $targetTotalCents - $totalCents;
                if ($deltaCents !== 0) {
                    if ($targetTotalCents > 0) {
                        $grossTotalCents = max(0, $grossTotalCents + $deltaCents);
                    }
                    // Largest line first; a negative delta never
                    // drives a line below zero.
                    $order = array_keys($lines);
                    usort($order, static fn($a, $b) => $lines[$b]['line_cents'] <=> $lines[$a]['line_cents']);
                    foreach ($order as $idx) {
                        if ($deltaCents === 0) {
                            break;
                        }
                        $adjust = $deltaCents > 0
                            ? $deltaCents
                            : -min(-$deltaCents, $lines[$idx]['line_cents']);
                        if ($adjust === 0) {
                            continue;
                        }
                        $lines[$idx]['line_cents'] += $adjust;
                        if ($targetTotalCents > 0
                            && $lines[$idx]['gross_line_cents'] + $adjust >= 0) {
                            $lines[$idx]['gross_line_cents'] += $adjust;
                            $lines[$idx]['gross_unit_cost_ten_k'] = self::unitTenKFromLineCents(
                                $lines[$idx]['gross_line_cents'],
                                $lines[$idx]['quantity']
                            );
                        }
                        $lines[$idx]['unit_cost_ten_k'] = self::unitTenKFromLineCents(
                            $lines[$idx]['line_cents'],
                            $lines[$idx]['quantity']
                        );
                        $deltaCents -= $adjust;
                    }
                    $totalCents = $targetTotalCents;
                }
            }
            if ($totalCents < 0 || ($totalCents === 0 && !$isFinalReturn)) {
                throw new SupplierPaymentException('Return credit after purchase discount must be greater than zero.', 422);
            }

            // Stock availability: branch and global must cover the return
            // (aggregated per product across batch lines).
            $qtyByProduct = [];
            foreach ($lines as $line) {
                $qtyByProduct[$line['product_id']] =
                    ($qtyByProduct[$line['product_id']] ?? 0.0) + $line['quantity'];
            }
            // S-15 ascending product locks; S-29 branch stock is
            // the authority (a desynced global figure must not
            // block a return this branch can fulfil).
            $availProductIds = array_keys($qtyByProduct);
            sort($availProductIds);
            foreach ($availProductIds as $availProductId) {
                $line = ['product_id' => $availProductId, 'quantity' => $qtyByProduct[$availProductId]];
                $productStmt = $pdo->prepare(
                    'SELECT current_stock, weighted_avg_cost, purchase_price FROM products WHERE id = ? FOR UPDATE'
                );
                $productStmt->execute([$line['product_id']]);
                $product = $productStmt->fetch(PDO::FETCH_ASSOC);
                if (!$product) {
                    throw new SupplierPaymentException('Product not found for return item.', 404);
                }
                $branchStockStmt = $pdo->prepare(
                    'SELECT current_stock FROM branch_stocks WHERE branch_id = ? AND product_id = ? FOR UPDATE'
                );
                $branchStockStmt->execute([$branchId, $line['product_id']]);
                $branchStock = $branchStockStmt->fetchColumn();
                if ($branchStock === false || (float)$branchStock + 0.001 < $line['quantity']) {
                    throw new SupplierPaymentException(
                        'Insufficient stock in this branch to return product #' . $line['product_id'] . '.'
                    );
                }
            }

            $dueCents = SupplierPaymentService::decimalToCents((string)$purchase['due_amount']);
            $creditAppliedCents = min($dueCents, $totalCents);
            $advanceCents = $totalCents - $creditAppliedCents;
            // S-30: deterministic sequential number from the row
            // id (same pattern as stock transfers). The old
            // uniqid() suffix could collide on the UNIQUE
            // return_number index and fail the whole return.
            // Insert with a unique placeholder, then stamp
            // PR-<date>-<id> in the same transaction; the
            // auto-increment id is the lock, so concurrent
            // returns can never take the same number.
            $pdo->prepare(
                'INSERT INTO purchase_returns (
                    return_number, purchase_id, supplier_id, branch_id, total_amount,
                    credit_applied_amount, advance_amount, reason, status, created_by,
                    idempotency_key, idempotency_request_hash
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, \'COMPLETED\', ?, ?, ?)'
            )->execute([
                'PR-TMP-' . bin2hex(random_bytes(8)),
                $purchaseId, $supplierId, $branchId,
                SupplierPaymentService::centsToDecimal($totalCents),
                SupplierPaymentService::centsToDecimal($creditAppliedCents),
                SupplierPaymentService::centsToDecimal($advanceCents),
                $reason, $userId, $idempotencyKey,
                $idempotencyKey !== null ? $idempotencyHash : null,
            ]);
            $returnId = (int)$pdo->lastInsertId();
            $returnNumber = 'PR-' . date('Ymd') . '-' . sprintf('%06d', $returnId);
            $pdo->prepare('UPDATE purchase_returns SET return_number = ? WHERE id = ?')
                ->execute([$returnNumber, $returnId]);

            $responseItems = [];
            foreach ($lines as $line) {
                $pdo->prepare(
                    'INSERT INTO purchase_return_items (return_id, purchase_item_id, batch_id, product_id, quantity, unit_cost, line_total)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                )->execute([
                    $returnId, $line['purchase_item_id'], $line['batch_id'], $line['product_id'], $line['quantity'],
                    self::tenThousandthsToDecimal($line['unit_cost_ten_k']),
                    SupplierPaymentService::centsToDecimal($line['line_cents']),
                ]);

                $productStmt = $pdo->prepare(
                    'SELECT current_stock, weighted_avg_cost, purchase_price FROM products WHERE id = ? FOR UPDATE'
                );
                $productStmt->execute([$line['product_id']]);
                $product = $productStmt->fetch(PDO::FETCH_ASSOC);
                $stockBefore = (float)$product['current_stock'];
                $stockAfter = round($stockBefore - $line['quantity'], 2);

                // Batch depletion: a selected batch is reduced alone with
                // no FIFO spill-over; without batch_id the legacy FIFO
                // fallback in this branch applies.
                if ($line['batch_id'] !== null) {
                    $batchStmt = $pdo->prepare(
                        'SELECT id, unit_cost, remaining_quantity FROM inventory_batches
                         WHERE id = ? FOR UPDATE'
                    );
                    $batchStmt->execute([$line['batch_id']]);
                } else {
                    // S-21: FIFO fallback depletes THIS bill's batches
                    // first (purchase_id / purchase_item_id link),
                    // then legacy unlinked batches of the same
                    // supplier. It must never deplete another bill's
                    // batch layer while crediting at this bill's
                    // cost — that silently moved value between bills.
                    $batchStmt = $pdo->prepare(
                        'SELECT id, unit_cost, remaining_quantity FROM inventory_batches
                         WHERE product_id = ? AND branch_id = ? AND remaining_quantity > 0
                           AND (purchase_id = ?
                                OR purchase_item_id IN (
                                    SELECT id FROM purchase_items WHERE purchase_id = ?
                                )
                                OR (purchase_id IS NULL AND purchase_item_id IS NULL
                                    AND supplier_id = ?))
                         ORDER BY CASE WHEN purchase_id = ? OR purchase_item_id IS NOT NULL
                                       THEN 0 ELSE 1 END,
                                  received_date ASC, id ASC FOR UPDATE'
                    );
                    $batchStmt->execute([
                        $line['product_id'], $branchId,
                        $purchaseId, $purchaseId, $supplierId, $purchaseId,
                    ]);
                }
                $remainingToDeplete = $line['quantity'];
                $depletedValue = 0.0;
                foreach ($batchStmt->fetchAll(PDO::FETCH_ASSOC) as $batch) {
                    if ($remainingToDeplete <= 0) {
                        break;
                    }
                    $take = min($remainingToDeplete, (float)$batch['remaining_quantity']);
                    $newRem = round((float)$batch['remaining_quantity'] - $take, 2);
                    // S-22: accumulate unrounded, round once via
                    // the 4dp depleted unit cost below.
                    $depletedValue += $take * (float)$batch['unit_cost'];
                    $pdo->prepare('UPDATE inventory_batches SET remaining_quantity = ? WHERE id = ?')
                        ->execute([$newRem, (int)$batch['id']]);
                    $pdo->prepare(
                        "INSERT INTO inventory_batch_transactions (
                            batch_id, transaction_type, reference_type, reference_id, quantity, unit_cost, cogs_unit_cost, remaining_quantity_after
                         ) VALUES (?, 'PURCHASE_RETURN', 'PURCHASE_RETURN', ?, ?, ?, ?, ?)"
                    )->execute([$batch['id'], $returnId, -$take, $batch['unit_cost'], $batch['unit_cost'], $newRem]);
                    $remainingToDeplete = round($remainingToDeplete - $take, 2);
                }
                if ($remainingToDeplete > 0.001) {
                    // Batches cannot cover the return (selected batch
                    // short, or FIFO batches total less than branch
                    // stock): roll the whole return back, never record
                    // a silent partial depletion.
                    throw new SupplierPaymentException(
                        'Insufficient batch quantity to return product #' . $line['product_id']
                        . ' from this branch.', 422
                    );
                }

                // S-22 WAC: derived from the positive batch layers
                // that remain, at 4dp (the column width). The old
                // formula valued global stock at the stored WAC,
                // subtracted the depleted value and rounded to 2dp,
                // so a desynced/negative global figure and paisa
                // rounding both drifted every later AVCO figure.
                $batchWac = InventoryBatchHelper::batchWeightedAvgCost($pdo, $line['product_id']);
                $wac = (float)$product['weighted_avg_cost'] > 0
                    ? (float)$product['weighted_avg_cost'] : (float)$product['purchase_price'];
                $newWac = $batchWac !== null ? round($batchWac, 4)
                    : ($stockAfter > 0 ? round((float)$product['purchase_price'], 4) : round($wac, 4));
                $depletedUnitCost = $line['quantity'] > 0
                    ? round($depletedValue / $line['quantity'], 4) : 0.0;
                $pdo->prepare(
                    'UPDATE branch_stocks SET current_stock = current_stock - ? WHERE branch_id = ? AND product_id = ?'
                )->execute([$line['quantity'], $branchId, $line['product_id']]);
                // S-29: global re-derived from branch sum; the
                // audit stock_after below follows the same figure.
                $pdo->prepare(
                    'UPDATE products SET current_stock = COALESCE((
                         SELECT SUM(current_stock) FROM branch_stocks WHERE product_id = ?
                     ), 0), weighted_avg_cost = ?, updated_at = NOW() WHERE id = ?'
                )->execute([$line['product_id'], $newWac, $line['product_id']]);
                $globalSumStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(current_stock), 0) FROM branch_stocks WHERE product_id = ?"
                );
                $globalSumStmt->execute([$line['product_id']]);
                $stockAfter = round((float)$globalSumStmt->fetchColumn(), 2);
                $stockBefore = round($stockAfter + $line['quantity'], 2);
                $pdo->prepare(
                    "INSERT INTO inventory_transactions (
                        product_id, transaction_type, reference_type, reference_id,
                        quantity, unit_cost, stock_before, stock_after, notes, created_by, branch_id
                     ) VALUES (?, 'PURCHASE_RETURN', 'PURCHASE_RETURN', ?, ?, ?, ?, ?, ?, ?, ?)"
                )->execute([
                    $line['product_id'], $returnId, -$line['quantity'],
                    $depletedUnitCost,
                    $stockBefore, $stockAfter,
                    "Returned to supplier via {$returnNumber} (PO #{$purchase['purchase_number']})",
                    $userId, $branchId,
                ]);
                $responseItems[] = [
                    'purchase_item_id' => $line['purchase_item_id'],
                    'batch_id' => $line['batch_id'],
                    'product_id' => $line['product_id'],
                    'quantity' => $line['quantity'],
                    'unit_cost' => $line['unit_cost_ten_k'] / 10000,
                    'gross_unit_cost' => $line['gross_unit_cost_ten_k'] / 10000,
                    'line_total' => $line['line_cents'] / 100,
                    'gross_line_total' => $line['gross_line_cents'] / 100,
                    'discount_amount' => ($line['gross_line_cents'] - $line['line_cents']) / 100,
                ];
            }

            // Payable: credit reduces this bill's due first. Allocation row
            // (source = return) records the applied credit; the unallocated
            // remainder is advance, consumable by later debt.
            if ($creditAppliedCents > 0) {
                SupplierPaymentService::applyAllocation(
                    $pdo, null, $returnId, $supplierId, $branchId, $userId,
                    ['type' => 'purchase', 'id' => $purchaseId,
                     'purchase_number' => (string)$purchase['purchase_number'],
                     'paid_cents' => SupplierPaymentService::decimalToCents((string)$purchase['paid_amount']),
                     'remaining_cents' => $dueCents],
                    $creditAppliedCents
                );
                // applyAllocation raised paid_amount; a return is not a
                // payment, so restore paid_amount and keep reduced due.
                $newDueCents = $dueCents - $creditAppliedCents;
                $statusAfter = $newDueCents === 0 ? 'PAID'
                    : (SupplierPaymentService::decimalToCents((string)$purchase['paid_amount']) > 0 ? 'PARTIAL' : 'DUE');
                $pdo->prepare('UPDATE purchases SET paid_amount = ?, due_amount = ?, payment_status = ? WHERE id = ?')
                    ->execute([$purchase['paid_amount'], SupplierPaymentService::centsToDecimal($newDueCents), $statusAfter, $purchaseId]);
            }
            $pdo->prepare('UPDATE purchases SET returned_amount = returned_amount + ? WHERE id = ?')
                ->execute([SupplierPaymentService::centsToDecimal($totalCents), $purchaseId]);

            // S-16: return advance nets against other same-branch
            // due immediately instead of coexisting with it.
            $advanceNettedCents = 0;
            if ($advanceCents > 0) {
                $netting = SupplierPaymentService::netAdvanceAgainstDue(
                    $pdo, $supplierId, $branchId, $userId, $purchaseId
                );
                $advanceNettedCents = (int)$netting['advance_applied_cents'];
            }
            // S-17: no zero floor on payable.
            $newPayableCents = SupplierPaymentService::decimalToCents((string)$supplier['payable_balance'])
                - $creditAppliedCents - $advanceNettedCents;
            if ($newPayableCents < 0) {
                throw new SupplierPaymentException(
                    'Supplier payable balance is smaller than this return credit, so the ledger is inconsistent. '
                    . 'Please review the supplier ledger manually before recording this return.',
                    409
                );
            }
            $pdo->prepare('UPDATE suppliers SET payable_balance = ? WHERE id = ?')
                ->execute([SupplierPaymentService::centsToDecimal($newPayableCents), $supplierId]);

            SupplierPaymentService::insertAudit($pdo, $userId, 'PURCHASE_RETURN', 'Purchases', $purchaseId, sprintf(
                'Purchase return %s of Rs. %s against PO #%s to supplier #%d (%s) at branch #%d. Credit applied Rs. %s, advance Rs. %s. Reason: %s',
                $returnNumber, SupplierPaymentService::formatCents($totalCents),
                (string)$purchase['purchase_number'], $supplierId, (string)$supplier['company'], $branchId,
                SupplierPaymentService::formatCents($creditAppliedCents),
                SupplierPaymentService::formatCents($advanceCents), $reason
            ), $request->getClientIp());

            Database::commit();
            Response::success([
                'return_id' => $returnId,
                'return_number' => $returnNumber,
                'purchase_id' => $purchaseId,
                'purchase_number' => (string)$purchase['purchase_number'],
                'supplier_id' => $supplierId,
                'branch_id' => $branchId,
                'total_amount' => $totalCents / 100,
                'gross_total_amount' => $grossTotalCents / 100,
                'discount_amount' => ($grossTotalCents - $totalCents) / 100,
                'credit_applied' => $creditAppliedCents / 100,
                'advance_amount' => max(0, $advanceCents - $advanceNettedCents) / 100,
                'advance_netted_against_due' => $advanceNettedCents / 100,
                'new_payable_balance' => $newPayableCents / 100,
                'items' => $responseItems,
            ], 'Purchase return recorded successfully.', 201);
        } catch (\PDOException $e) {
            Database::rollBack();
            if ($idempotencyKey !== null && self::isDuplicateKeyError($e)) {
                self::replayPurchaseReturn($pdo, $idempotencyKey, $purchaseId, $idempotencyHash);
            }
            error_log('Failed to record purchase return: ' . $e->getMessage());
            Response::error('Unable to record purchase return. Please check details and try again.', 500);
        } catch (SupplierPaymentException $e) {
            Database::rollBack();
            Response::error($e->getMessage(), $e->status());
        } catch (\Throwable $e) {
            Database::rollBack();
            error_log('Failed to record purchase return: ' . $e->getMessage());
            Response::error('Unable to record purchase return. Please check details and try again.', 500);
        }
    }
}
