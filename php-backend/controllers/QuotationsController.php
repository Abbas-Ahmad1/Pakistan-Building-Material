<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\PhoneNumber;
use App\Core\Request;
use App\Core\Response;
use App\Core\Idempotency;
use App\Core\InputValidation;
use App\Core\InvoiceHelper;
use App\Core\Policy;
use App\Core\InventoryBatchHelper;
use App\Core\CustomerPaymentService;
use App\Core\SearchHelper;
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

    /**
     * F-05: after conversion consumes batches, weighted_avg_cost
     * follows the remaining batches under FIFO (legacy cover at
     * purchase_price); under AVCO a sale leaves the moving average
     * unchanged. Same rule as SalesController.
     */
    private static function refreshWeightedAvgCost(PDO $pdo, array $productIds): void
    {
        $methodStmt = $pdo->query(
            "SELECT `value` FROM settings WHERE `key` = 'inventory_costing_method' LIMIT 1"
        );
        $method = strtoupper(trim((string)($methodStmt ? $methodStmt->fetchColumn() : 'FIFO')));
        if (in_array($method, ['WEIGHTED_AVERAGE', 'AVCO'], true)) {
            return;
        }
        $prodStmt = $pdo->prepare(
            'SELECT current_stock, purchase_price FROM products WHERE id = ?'
        );
        $batchStmt = $pdo->prepare(
            'SELECT COALESCE(SUM(remaining_quantity), 0) AS qty,
                    COALESCE(SUM(remaining_quantity * unit_cost), 0) AS value
             FROM inventory_batches
             WHERE product_id = ? AND remaining_quantity > 0'
        );
        $updStmt = $pdo->prepare(
            'UPDATE products SET weighted_avg_cost = ? WHERE id = ?'
        );
        foreach ($productIds as $productId) {
            $prodStmt->execute([$productId]);
            $prod = $prodStmt->fetch(PDO::FETCH_ASSOC);
            if (!$prod || (float)$prod['current_stock'] <= 0.001) {
                continue;
            }
            $batchStmt->execute([$productId]);
            $batch = $batchStmt->fetch(PDO::FETCH_ASSOC);
            $globalStock = (float)$prod['current_stock'];
            $legacyQty = max(0.0, $globalStock - (float)$batch['qty']);
            $updStmt->execute([
                round(((float)$batch['value']
                    + $legacyQty * (float)$prod['purchase_price']) / $globalStock, 2),
                $productId,
            ]);
        }
    }

    /**
     * B-07: strict client branch_id. Absent/empty (and 'all' on
     * reads) is null; a positive id is itself; anything else
     * ('1abc', 0, -1, 1.5, array, huge digit string) is a visible
     * 422 instead of the old -1 sentinel that silently widened an
     * ADMIN read to every branch or fell back to the session branch.
     */
    private static function requestedBranchId(mixed $value, bool $allowAll = false): ?int
    {
        [$ok, $branchId] = InputValidation::branchId($value, $allowAll);
        if (!$ok) {
            Response::error('branch_id must be a valid branch number.', 422);
        }
        return $branchId;
    }

    /** Read guard: effective branch scope (null = all, ADMIN only). */
    private static function readBranchScope(array $session, mixed $requested): ?int
    {
        $branchId = self::requestedBranchId($requested, true);
        if (!self::isAdmin($session)) {
            // 'all' is an ADMIN scope; a cashier naming it is a
            // mismatch (403), not a silent own-branch read.
            if ((is_string($requested) && strtolower(trim($requested)) === 'all')
                || ($branchId !== null && $branchId !== (int)$session['branchId'])) {
                Response::error('Forbidden: You can only view quotations for your branch.', 403);
            }
            return (int)$session['branchId'];
        }
        return $branchId;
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

    // quotations.loading_fee (migration 016) stores the estimate
    // loading fee as its own amount, never as a negative discount:
    //   subtotal (lines) + loading_fee - discount_amount = grand_total
    // Legacy POS estimates (pre-016) wrote the fee as
    // discount_amount = order_discount - loading_fee plus a human note
    // "Loading fee Rs. X included in total."; that note is still parsed
    // when the column is zero so old rows convert with the correct
    // fee/discount split.
    private const LOADING_FEE_MARKER = '/\s*\[loading_fee:([0-9]+(?:\.[0-9]{1,2})?)\]\s*$/';

    private static function loadingFeeFromNotes(?string $notes): float
    {
        if ($notes === null || $notes === '') {
            return 0.0;
        }
        if (preg_match(self::LOADING_FEE_MARKER, $notes, $m)) {
            return round((float)$m[1], 2);
        }
        if (preg_match('/Loading fee Rs\.\s*([0-9][0-9,]*(?:\.[0-9]{1,2})?)\s+included in total\./i', $notes, $m)) {
            return round((float)str_replace(',', '', $m[1]), 2);
        }
        return 0.0;
    }

    private static function notesWithoutLoadingMarker(?string $notes): ?string
    {
        if ($notes === null) {
            return null;
        }
        $clean = trim((string)preg_replace(self::LOADING_FEE_MARKER, '', $notes));
        return $clean === '' ? null : $clean;
    }

    /**
     * Expose loading_fee (column, legacy-note fallback) on a quote row.
     * B2-03 masking: for a non-admin, any cost/profit field that ever
     * appears on the row is zeroed (quotations carry none today, so
     * this is a guard, not a data change) and the public-inquiry
     * source IP / idempotency internals from q.* are hidden.
     */
    private static function presentQuote(array $quote, ?array $session = null): array
    {
        $columnFee = round((float)($quote['loading_fee'] ?? 0), 2);
        $quote['loading_fee'] = $columnFee > 0
            ? $columnFee
            : self::loadingFeeFromNotes($quote['notes'] ?? null);
        $quote['notes'] = self::notesWithoutLoadingMarker($quote['notes'] ?? null);
        // BIZ-19: a loading-fee estimate may be created by a cashier,
        // but only an ADMIN may convert it (cashier caps at convert).
        // Say so on every quote payload instead of letting the cashier
        // discover it as a dead-end error inside the convert modal.
        $quote['requires_admin_conversion'] = $quote['loading_fee'] > 0.005;
        $quote['conversion_note'] = $quote['requires_admin_conversion']
            ? 'This estimate includes a loading fee, so an ADMIN must convert it to a sale. A cashier cannot convert it.'
            : null;
        $quote['subtotal'] = (float)($quote['subtotal'] ?? 0);
        $quote['discount_amount'] = (float)($quote['discount_amount'] ?? 0);
        if ($session !== null && !self::isAdmin($session)) {
            foreach (['cogs_total', 'total_cogs', 'gross_profit', 'profit',
                      'purchase_price', 'unit_cost'] as $costField) {
                if (array_key_exists($costField, $quote)) {
                    $quote[$costField] = 0.0;
                }
            }
            $quote['source_ip'] = null;
            $quote['idempotency_key'] = null;
            $quote['idempotency_request_hash'] = null;
        }
        return $quote;
    }


    /**
     * Replay response for an already-created quotation key. A null
     * session is a public inquiry and gets the same
     * money-free generic payload as a public inquiry, so this path
     * can never become a price oracle if that ever changes.
     */
    private static function replayQuotation(PDO $pdo, string $key, ?array $session, ?string $requestHash = null): bool
    {
        $stmt = $pdo->prepare(
            'SELECT id, quotation_number, subtotal, discount_amount, loading_fee,
                    grand_total, status, branch_id, idempotency_request_hash
             FROM quotations WHERE idempotency_key = ? LIMIT 1'
        );
        $stmt->execute([$key]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$existing) {
            return false;
        }
        if ($requestHash !== null) {
            Idempotency::assertHashMatches($existing['idempotency_request_hash'] ?? null, $requestHash);
        }
        if ($session === null) {
            Response::success([
                'id' => (int)$existing['id'],
                'quotation_number' => $existing['quotation_number'],
                'status' => $existing['status'],
                'idempotent_replay' => true,
            ], 'Inquiry recorded successfully', 200);
            return true; // unreachable: Response::success exits
        }
        if (self::hiddenFromCashier($session, $existing)) {
            Response::error('Idempotency-Key was already used for another quotation.', 409);
        }
        Response::success([
            'id' => (int)$existing['id'],
            'quotation_number' => $existing['quotation_number'],
            'subtotal' => (float)$existing['subtotal'],
            'discount_amount' => (float)$existing['discount_amount'],
            'loading_fee' => (float)$existing['loading_fee'],
            'grand_total' => (float)$existing['grand_total'],
            'status' => $existing['status'],
            'branch_id' => $existing['branch_id'] !== null ? (int)$existing['branch_id'] : null,
            'requires_admin_conversion' => (float)$existing['loading_fee'] > 0.005,
            'conversion_note' => (float)$existing['loading_fee'] > 0.005
                ? 'This estimate includes a loading fee, so an ADMIN must convert it to a sale. A cashier cannot convert it.'
                : null,
            'idempotent_replay' => true,
        ], 'Quotation already recorded. Returning the original quotation.', 200);
        return true; // unreachable: Response::success exits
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
        // Pagination (integration): frontend sends limit/offset and
        // reads the top-level `total` for its X-of-Y / Load More UI.
        $limit = max(1, min(1000, (int)($request->query('limit', 100))));
        $offset = max(0, (int)($request->query('offset', 0)));

        $pdo = Database::getConnection();

        $query = "
            SELECT 
                q.*,
                COALESCE(c.name, q.customer_name) as customer_name,
                COALESCE(c.phone, q.customer_phone) as customer_phone,
                u.name as creator_name,
                b.name as branch_name,
                (SELECT COUNT(*) FROM quotation_items WHERE quotation_id = q.id) as items_count
            FROM quotations q
            LEFT JOIN customers c ON q.customer_id = c.id
            LEFT JOIN users u ON q.created_by = u.id
            LEFT JOIN branches b ON q.branch_id = b.id
        ";

        // One WHERE for list AND total count, so `total` always
        // describes the same filtered set the page was cut from.
        $where = " WHERE 1=1";
        $bindings = [];

        if ($branchScope !== null) {
            // Cashier scope also hides legacy NULL-branch quotations.
            $where .= " AND q.branch_id = :branch_id";
            $bindings[':branch_id'] = $branchScope;
        }

        if ($search !== '') {
            // R-17: walk-in / public-inquiry quotations carry the
            // name+phone on the quotation row itself (no linked
            // customer), so search must cover those columns too.
            $where .= ' AND (' . SearchHelper::clause('q.quotation_number', ':search_1')
                . ' OR ' . SearchHelper::clause('c.name', ':search_2')
                . ' OR ' . SearchHelper::clause('c.phone', ':search_3')
                . ' OR ' . SearchHelper::clause('q.customer_name', ':search_4')
                . ' OR ' . SearchHelper::clause('q.customer_phone', ':search_5') . ')';
            foreach ([':search_1', ':search_2', ':search_3', ':search_4', ':search_5'] as $key) {
                $bindings[$key] = SearchHelper::contains($search);
            }
        }

        if ($status && $status !== 'all') {
            // R-17: unknown status is a 422, and EXPIRED means
            // expired in fact — stored EXPIRED, or valid_until
            // passed on a not-yet-converted quotation (the same
            // definition update/status/convert already use).
            // Filtering only the stored status hid date-expired
            // DRAFT/SENT/ACCEPTED quotations from this filter.
            if (!is_string($status)
                || !in_array($status, ['DRAFT', 'SENT', 'ACCEPTED', 'CONVERTED', 'EXPIRED'], true)) {
                Response::error('status must be DRAFT, SENT, ACCEPTED, CONVERTED, EXPIRED or all.', 422);
                return;
            }
            if ($status === 'EXPIRED') {
                $where .= " AND (q.status = 'EXPIRED'"
                    . " OR (q.valid_until IS NOT NULL AND q.valid_until < CURDATE()"
                    . " AND q.status IN ('DRAFT', 'SENT', 'ACCEPTED')))";
            } else {
                $where .= " AND q.status = :status";
                $bindings[':status'] = $status;
            }
        }

        // quotations has no quotation_date column (schema: created_at);
        // ordering by it made the list endpoint 500 on every load.
        $query .= $where . " ORDER BY q.created_at DESC, q.id DESC LIMIT :limit OFFSET :offset";

        $stmt = $pdo->prepare($query);
        foreach ($bindings as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        $countStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM quotations q
             LEFT JOIN customers c ON q.customer_id = c.id" . $where
        );
        $countStmt->execute($bindings);
        $total = (int)$countStmt->fetchColumn();
        $quotes = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($quotes as &$q) {
            $q = self::presentQuote($q, $session);
            $q['id'] = (int)$q['id'];
            $q['grand_total'] = (float)$q['grand_total'];
            $q['items_count'] = (int)$q['items_count'];
            $q['branch_id'] = $q['branch_id'] !== null ? (int)$q['branch_id'] : null;
        }

        Response::success($quotes, '', 200, [
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
        ]);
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
            SELECT q.*, COALESCE(c.name, q.customer_name) as customer_name, COALESCE(c.phone, q.customer_phone) as customer_phone, c.address as customer_address, u.name as creator_name, b.name as branch_name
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
        if (!self::isAdmin($session)) {
            // Customer address is ADMIN-only (name + phone stay).
            $quote['customer_address'] = null;
        }
        $quote['branch_id'] = $quote['branch_id'] !== null ? (int)$quote['branch_id'] : null;
        $quote = self::presentQuote($quote, $session);
        $quote['grand_total'] = (float)$quote['grand_total'];

        $itemsStmt = $pdo->prepare("
            SELECT qi.*, p.name as product_name, p.sku, p.unit, p.current_stock
            FROM quotation_items qi
            LEFT JOIN products p ON qi.product_id = p.id
            WHERE qi.quotation_id = ?
            ORDER BY qi.id ASC
        ");
        $itemsStmt->execute([$id]);
        $quote['items'] = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);
        if (!self::isAdmin($session)) {
            // B2-03: no cost/profit on quotation lines for cashiers
            // (none is selected today; guard against future columns).
            foreach ($quote['items'] as &$quoteItem) {
                foreach (['purchase_price', 'unit_cost', 'line_cost',
                          'line_profit', 'cogs', 'profit'] as $costField) {
                    if (array_key_exists($costField, $quoteItem)) {
                        $quoteItem[$costField] = 0.0;
                    }
                }
            }
            unset($quoteItem);
        }

        Response::success($quote);
    }

    /**
     * POST /api/quotations
     *
     * Authenticated (staff estimate/quotation): custom unit prices are
     * kept, a missing/zero unit_price falls back to the product selling
     * price, totals are recomputed server-side as
     *   lines total + loading_fee - discount_amount = grand_total
     * (loading_fee is its own amount in quotations.loading_fee;
     * a negative discount is never stored).
     *
     * Unauthenticated (public storefront inquiry): allowed only as a
     * DRAFT inquiry with server-side selling prices (client unit_price,
     * subtotal, discount, loading fee, customer_id, branch and status
     * are all ignored), no customer khata is created or linked, and
     * size/rate sanity limits apply. A present-but-invalid token still
     * gets 401, mirroring the public products catalog. The public
     * response carries no money fields at all (no subtotal,
     * discount, loading fee or grand total): the storefront shows no
     * prices, so echoing the server-computed totals would turn this
     * endpoint into a price oracle for anyone probing quantities.
     * Staff responses keep the full totals, unchanged.
     */
    public function store(Request $request, array $params = []): void
    {
        $isPublic = !$request->getBearerToken();
        $session = $isPublic ? null : Auth::requireAuth($request);
        // Honeypot (major 2): a filled invisible field means a bot.
        // Answer with the same generic acknowledgement and store
        // nothing, so the bot learns nothing.
        if ($isPublic && trim((string)($request->body('website') ?? $request->body('company_website') ?? '')) !== '') {
            Response::success([
                'id' => 0,
                'quotation_number' => '',
                'status' => 'DRAFT',
            ], 'Inquiry recorded successfully', 201);
        }
        // BE-02: the storefront inquiry already sends a stable key;
        // honour it (replay is the same money-free generic payload,
        // see replayQuotation) so a retry stores one inquiry, not
        // two. Public keys stay OPTIONAL so a cached older storefront
        // bundle without a key still works; staff creation requires
        // one (BE-14, the POS/quotations screens already send it).
        // The hash context separates public (user 0) from staff keys.
        $idempotencyKey = $isPublic
            ? Idempotency::parseKey($request)
            : Idempotency::requireKey($request, 'create a quotation');
        $idempotencyHash = $idempotencyKey !== null
            ? Idempotency::requestHash(
                ['scope' => 'quotation', 'user_id' => $isPublic ? 0 : (int)$session['userId']],
                $request->body()
            )
            : null;
        if ($idempotencyKey !== null) {
            self::replayQuotation(Database::getConnection(), $idempotencyKey, $session, $idempotencyHash);
        }
        $sourceIp = $isPublic ? $request->getClientIp() : null;

        $items = $request->body('items', []);
        if (empty($items) || !is_array($items)) {
            Response::error('Quotation must contain at least one item.', 422);
            return;
        }
        if (count($items) > 100) {
            Response::error('Quotation cannot contain more than 100 items.', 422);
            return;
        }

        $pdo = Database::getConnection();

        if ($isPublic) {
            $customerId = null;
            $customerName = mb_substr(trim((string)$request->body('customer_name', '')), 0, 150, 'UTF-8')
                ?: 'Online Customer / Contractor';
            $customerPhone = mb_substr(trim((string)$request->body('customer_phone', '')), 0, 50, 'UTF-8') ?: null;
            // Canonical 03xxxxxxxxx storage (0092/+92/92 formats are
            // the same khata identity), so the rate-limit key below
            // and a later conversion see one form. Non-mobile values
            // (e.g. 'Website Inquiry') stay as sent.
            if ($customerPhone !== null) {
                $customerPhone = PhoneNumber::normalizePkMobile($customerPhone) ?? $customerPhone;
            }
            $projectTitle = mb_substr(trim((string)$request->body('project_title', 'Website Material Estimate')), 0, 200, 'UTF-8')
                ?: 'Website Material Estimate';
            $notes = mb_substr(trim((string)$request->body('notes', '')), 0, 2000, 'UTF-8');
            $discountAmount = 0.0;
            $loadingFee = 0.0;
            $clientSubtotal = 0.0;
            $validUntil = date('Y-m-d', strtotime('+15 days'));
            $status = 'DRAFT';
            $createdBy = null;
            // Storefront inquiries land in the first active branch so
            // that branch's staff can see and follow them up.
            $branchId = (int)($pdo->query(
                "SELECT id FROM branches WHERE status = 'ACTIVE' ORDER BY id ASC LIMIT 1"
            )->fetchColumn() ?: 0);
            if ($branchId <= 0) {
                Response::error('Online inquiry is temporarily unavailable.', 503);
                return;
            }
        } else {
            self::assertWriteBranch($session, $request->body('branch_id'));
            // New quotations belong to the session branch; an ADMIN may
            // name another branch explicitly (validated below).
            $requestedBranch = self::requestedBranchId($request->body('branch_id'));
            $branchId = (self::isAdmin($session) && $requestedBranch !== null)
                ? $requestedBranch
                : (int)$session['branchId'];
            // R-17: a named customer must exist (422) — before,
            // a bogus id with a name sailed through to the INSERT
            // and died as an FK 500; without a name it silently
            // became a walk-in quotation still carrying the id.
            $customerIdRaw = $request->body('customer_id');
            if ($customerIdRaw === null || $customerIdRaw === '' || $customerIdRaw === 0 || $customerIdRaw === '0') {
                $customerId = null;
            } elseif (is_int($customerIdRaw)
                || (is_string($customerIdRaw) && preg_match('/^\d+$/', trim($customerIdRaw)))) {
                $customerId = (int)$customerIdRaw;
                $custExists = $pdo->prepare('SELECT id FROM customers WHERE id = ?');
                $custExists->execute([$customerId]);
                if (!$custExists->fetchColumn()) {
                    Response::error('Selected customer does not exist.', 422);
                    return;
                }
            } else {
                Response::error('Selected customer does not exist.', 422);
                return;
            }
            $customerName = trim((string)$request->body('customer_name', ''));
            $customerPhone = trim((string)$request->body('customer_phone', '')) ?: null;
            $projectTitle = trim((string)$request->body('project_title', 'General Construction Estimate')) ?: 'General Construction Estimate';
            $discountAmount = round((float)$request->body('discount_amount', 0), 2);
            $loadingFee = round((float)$request->body('loading_fee', 0), 2);
            $clientSubtotal = round((float)$request->body('subtotal', 0), 2);
            $validUntil = $request->body('valid_until') ?: date('Y-m-d', strtotime('+15 days'));
            $notes = trim((string)$request->body('notes', ''));
            $status = 'SENT';
            $createdBy = (int)$session['userId'];

            if ($loadingFee < 0) {
                Response::error('Loading fee cannot be negative.', 422);
                return;
            }
            if ($discountAmount < 0) {
                // Legacy POS estimate payload: discount_amount carried
                // order_discount - loading_fee with the fee named in
                // notes. Reconstruct the honest split; a negative
                // discount with no identifiable loading fee is rejected
                // instead of being stored.
                $legacyFee = self::loadingFeeFromNotes($notes);
                if ($loadingFee <= 0 && $legacyFee > 0) {
                    $loadingFee = $legacyFee;
                    $discountAmount = round($discountAmount + $legacyFee, 2);
                }
                if ($discountAmount < 0) {
                    Response::error('Discount cannot be negative. Send loading_fee as its own amount.', 422);
                    return;
                }
            }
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
            // Canonical mobile storage on the quotation too (0092/
            // +92/92 -> 03xxxxxxxxx), matching every customer write
            // path; a non-mobile phone stays as sent.
            if ($customerPhone !== null) {
                $customerPhone = PhoneNumber::normalizePkMobile($customerPhone) ?? $customerPhone;
            }
            // R-17: the optional time part must be a real time
            // (25:99 used to pass the shape check and be stripped).
            // valid_until is a DATE compared against shop-local
            // today (Asia/Karachi via config) at conversion; reject
            // garbage/impossible dates here instead of a database
            // error or a silently rolled-over date.
            if (!is_scalar($validUntil)) {
                Response::error('valid_until must be a valid date (YYYY-MM-DD).', 422);
                return;
            }
            $validUntilRaw = trim((string)$validUntil);
            if ($validUntilRaw === '') {
                $validUntil = date('Y-m-d', strtotime('+15 days'));
            } else {
                if (!preg_match('/^\d{4}-\d{2}-\d{2}([ T]([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?)?$/', $validUntilRaw)) {
                    Response::error('valid_until must be a valid date (YYYY-MM-DD).', 422);
                    return;
                }
                $validUntilDay = substr($validUntilRaw, 0, 10);
                $validDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $validUntilDay);
                if ($validDate === false || $validDate->format('Y-m-d') !== $validUntilDay) {
                    Response::error('valid_until must be a valid date (YYYY-MM-DD).', 422);
                    return;
                }
                $validUntil = $validUntilDay;
                // F-20 expiry: a quotation created already expired
                // can never convert; reject the past date here
                // instead of saving a dead quotation.
                if ($validUntil < date('Y-m-d')) {
                    Response::error('valid_until cannot be in the past. Choose today or a future date.', 422);
                    return;
                }
            }
        }

        // Resolve and validate lines. Public inquiries always price
        // from the products table; staff lines keep their custom price
        // and only fall back to selling_price when unit_price is missing/zero.
        $productStmt = $pdo->prepare(
            "SELECT id, selling_price, wholesale_price, status, show_on_storefront FROM products WHERE id = ?"
        );
        $lines = [];
        $reservedByProduct = [];
        $linesTotal = 0.0;
        $itemDiscountTotal = 0.0;
        foreach ($items as $it) {
            if (!is_array($it)) {
                Response::error('Each quotation item must be an object.', 422);
                return;
            }
            $pId = (int)($it['product_id'] ?? 0);
            $qtyRaw = $it['quantity'] ?? 0;
            $qty = is_numeric($qtyRaw) ? (float)$qtyRaw : 0.0;
            // F-15: quantity is DECIMAL(12,2) in quotation_items and
            // becomes a sale quantity at conversion.
            if ($pId <= 0 || $qty <= 0 || $qty > 1000000
                || abs($qty - round($qty, 2)) > 0.0000001) {
                Response::error('Each quotation item needs a product and a valid quantity greater than zero with at most 2 decimal places.', 422);
                return;
            }
            $qty = round($qty, 2);
            $productStmt->execute([$pId]);
            $product = $productStmt->fetch(PDO::FETCH_ASSOC);
            // F-17: discontinued/inactive products cannot be quoted
            // (staff or public) — conversion would sell them.
            // L-07: a public inquiry also cannot quote POS-only
            // products (show_on_storefront = 0): they are hidden
            // from the storefront, so naming one publicly must not
            // create a quotable line. Same generic message, so the
            // response does not confirm the hidden product exists,
            // and no price is ever returned to the public caller.
            if (!$product || $product['status'] !== 'active'
                || ($isPublic && (int)($product['show_on_storefront'] ?? 1) !== 1)) {
                Response::error('One or more quotation items are not available (discontinued/inactive products cannot be quoted).', 422);
                return;
            }
            $tier = strtolower(trim((string)($it['price_tier'] ?? '')));
            if (!$isPublic && $tier === 'wholesale' && !Policy::isAdmin($session)) {
                Response::error('Wholesale price sirf ADMIN de sakta hai. (Wholesale pricing is ADMIN-only.)', 403);
                return;
            }
            // Cart price edit (Abbas, 2026-12-31): a staff estimate
            // line may carry edited_unit_price for this bill only.
            // Same rule as checkout (S-07): ADMIN any non-negative
            // price; cashier floor is max(catalog retail, this
            // line's batch-quoted weighted price), so a batch priced
            // above catalog cannot be undercut to catalog. Public
            // inquiries can never set it (ignored, priced from
            // catalog below).
            if (!$isPublic && isset($it['edited_unit_price'])
                && $it['edited_unit_price'] !== null && $it['edited_unit_price'] !== '') {
                if (!is_numeric($it['edited_unit_price'])) {
                    Response::error('Edited price must be a number.', 422);
                    return;
                }
                $editedPrice = round((float)$it['edited_unit_price'], 2);
                $retailPrice = round((float)$product['selling_price'], 2);
                if ($editedPrice < 0) {
                    Response::error('Edited price cannot be negative.', 422);
                    return;
                }
                if (!Policy::isAdmin($session)) {
                    $reservedQty = $reservedByProduct[$pId] ?? 0.0;
                    $batchQuote = InventoryBatchHelper::quoteBatchPricing(
                        $pdo, $pId, $branchId, $qty, 'retail',
                        $retailPrice,
                        round((float)($product['wholesale_price'] ?? 0), 2),
                        $reservedQty, false
                    );
                    $batchPrice = round((float)$batchQuote['weighted_unit_price'], 2);
                    $cashierPriceFloor = max($retailPrice, $batchPrice);
                    if ($editedPrice < $cashierPriceFloor - 0.005) {
                        Response::error(
                            'Cashier price Rs. ' . number_format($cashierPriceFloor, 2)
                            . ' se kam nahi kar sakta (retail Rs. '
                            . number_format($retailPrice, 2)
                            . ', batch price Rs. ' . number_format($batchPrice, 2)
                            . '); sirf zyada kar sakta hai. '
                            . '(A cashier can only raise the cart price at or above the higher of retail and the batch price.)',
                            403
                        );
                        return;
                    }
                }
                // Reserve this line's quantity so a duplicate line
                // for the same product quotes the NEXT batches,
                // exactly like checkout.
                $reservedByProduct[$pId] = round(($reservedByProduct[$pId] ?? 0.0) + $qty, 2);
                $lineTotal = round($qty * $editedPrice, 2);
                $linesTotal = round($linesTotal + $lineTotal, 2);
                $itemDiscountTotal = round($itemDiscountTotal
                    + max(0.0, round((float)($it['discount'] ?? 0), 2)), 2);
                $lines[] = ['product_id' => $pId, 'quantity' => $qty,
                            'unit_price' => $editedPrice, 'line_total' => $lineTotal];
                continue;
            }
            // M-23: a staff line that names its price_tier (POS
            // Estimate beside Confirm Payment) is priced by the
            // SERVER from the FIFO batches that would be consumed,
            // exactly like checkout/quote-price. The client unit_price
            // is ignored for tier lines, so a batch price that differs
            // from catalog no longer 403s the cashier estimate, and
            // the estimate total matches the checkout total.
            if (!$isPublic && in_array($tier, ['retail', 'wholesale'], true)) {
                $reservedQty = $reservedByProduct[$pId] ?? 0.0;
                $quote = InventoryBatchHelper::quoteBatchPricing(
                    $pdo, $pId, $branchId, $qty, $tier,
                    round((float)$product['selling_price'], 2),
                    round((float)($product['wholesale_price'] ?? 0), 2),
                    $reservedQty, false
                );
                $reservedByProduct[$pId] = round($reservedQty + $qty, 2);
                $price = round((float)$quote['weighted_unit_price'], 2);
                // L-17: mirror the sale path. A cashier who also
                // sends a unit_price must match the server batch
                // price (or catalog retail) to the exact paisa;
                // silently ignoring a 1-paisa-below-retail price
                // let a custom cashier price pass as a tier line.
                // ADMIN custom prices stay on edited_unit_price /
                // the non-tier path below.
                if (!Policy::isAdmin($session)
                    && isset($it['unit_price']) && $it['unit_price'] !== ''
                    && is_numeric($it['unit_price'])) {
                    $clientPrice = round((float)$it['unit_price'], 2);
                    $retailPrice = round((float)$product['selling_price'], 2);
                    if (abs($clientPrice - $price) >= 0.005
                        && abs($clientPrice - $retailPrice) >= 0.005) {
                        Response::error('Custom price sirf ADMIN de sakta hai. Cashier selling price par quotation banayega. (Custom quotation prices are ADMIN-only.)', 403);
                        return;
                    }
                }
                $lineTotal = round((float)$quote['revenue'], 2);
                $linesTotal = round($linesTotal + $lineTotal, 2);
                $itemDiscountTotal = round($itemDiscountTotal
                    + max(0.0, round((float)($it['discount'] ?? 0), 2)), 2);
                $lines[] = ['product_id' => $pId, 'quantity' => $qty,
                            'unit_price' => $price, 'line_total' => $lineTotal];
                continue;
            }
            if ($isPublic || !isset($it['unit_price']) || $it['unit_price'] === ''
                || (float)$it['unit_price'] <= 0) {
                // ADMIN wholesale tier without an explicit price uses
                // the catalog wholesale price; everyone else selling.
                $price = (!$isPublic && $tier === 'wholesale'
                    && (float)($product['wholesale_price'] ?? 0) > 0)
                    ? round((float)$product['wholesale_price'], 2)
                    : round((float)$product['selling_price'], 2);
            } else {
                $price = round((float)$it['unit_price'], 2);
                // Custom quotation price is ADMIN-only (major 1): a
                // cashier quotes at the catalog selling price.
                // L-17: exact paisa match -- a 1-paisa-per-unit
                // tolerance is Rs. 10 at qty 1000.
                if (!$isPublic && !Policy::isAdmin($session)
                    && abs($price - round((float)$product['selling_price'], 2)) >= 0.005) {
                    Response::error('Custom price sirf ADMIN de sakta hai. Cashier selling price par quotation banayega. (Custom quotation prices are ADMIN-only.)', 403);
                    return;
                }
            }
            if ($price < 0) {
                Response::error('Quotation item prices cannot be negative.', 422);
                return;
            }
            $lineTotal = round($qty * $price, 2);
            $linesTotal = round($linesTotal + $lineTotal, 2);
            $itemDiscountTotal = round($itemDiscountTotal
                + max(0.0, round((float)($it['discount'] ?? 0), 2)), 2);
            $lines[] = ['product_id' => $pId, 'quantity' => $qty,
                        'unit_price' => $price, 'line_total' => $lineTotal];
        }

        // A client subtotal below the lines total means line-level
        // discounts were already applied in the cart (POS estimate);
        // fold that difference into discount_amount so the identity
        // lines + loading - discount = grand total holds exactly and
        // the estimate total still matches the cart.
        if (!$isPublic) {
            // Per-line cart discounts fold into discount_amount; any
            // remaining gap to the client subtotal is folded too.
            $discountAmount = round($discountAmount + $itemDiscountTotal, 2);
            $netLines = round($linesTotal - $itemDiscountTotal, 2);
            if ($clientSubtotal > 0 && $clientSubtotal < $netLines - 0.01) {
                $discountAmount = round($discountAmount + ($netLines - $clientSubtotal), 2);
            }
        }
        $subtotal = $linesTotal;
        // F-07/F-20: discount (incl. folded line discounts) is
        // capped at the goods subtotal; it cannot eat the loading
        // fee. Before, subtotal+loading was the cap, so a discount
        // larger than the goods passed whenever a fee was present.
        if ($discountAmount > $subtotal + 0.005) {
            Response::error('Discount cannot exceed the goods subtotal. Loading fee cannot be discounted.', 422);
            return;
        }
        $grandTotal = max(0.0, round($subtotal + $loadingFee - $discountAmount, 2));
        if (!$isPublic) {
            // Cashier quotation discount capped at 5% (major 1).
            Policy::assertCashierDiscount($session, $subtotal, $discountAmount);
        }

        Database::beginTransaction();

        $publicLocks = [];
        try {
            if ($isPublic) {
                // Spam limits by IP AND phone (major 2), checked under
                // named locks inside the transaction so concurrent
                // submissions cannot all pass the count check.
                // Changing the phone number no longer helps: the IP
                // cap applies regardless, including the placeholder
                // 'Website Inquiry' phone.
                foreach (['ip:' . $sourceIp, 'phone:' . (string)$customerPhone] as $lockKey) {
                    $lockName = 'public_inquiry_' . md5($lockKey);
                    $lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 10)');
                    $lockStmt->execute([$lockName]);
                    if ((int)$lockStmt->fetchColumn() !== 1) {
                        throw new \RuntimeException('PUBLIC_RATE_BUSY');
                    }
                    $publicLocks[] = $lockName;
                }
                $limits = [
                    // [column, value, max per hour, max per day]
                    ['source_ip', $sourceIp, 10, 30],
                ];
                if ($customerPhone !== null && $customerPhone !== 'Website Inquiry') {
                    $limits[] = ['customer_phone', $customerPhone, 5, 10];
                }
                foreach ($limits as [$column, $value, $perHour, $perDay]) {
                    $rateStmt = $pdo->prepare(
                        "SELECT
                            SUM(created_at >= NOW() - INTERVAL 1 HOUR) AS last_hour,
                            COUNT(*) AS last_day
                         FROM quotations
                         WHERE {$column} = ? AND created_by IS NULL
                           AND created_at >= NOW() - INTERVAL 1 DAY"
                    );
                    $rateStmt->execute([$value]);
                    $counts = $rateStmt->fetch(PDO::FETCH_ASSOC) ?: [];
                    if ((int)($counts['last_hour'] ?? 0) >= $perHour
                        || (int)($counts['last_day'] ?? 0) >= $perDay) {
                        throw new \RuntimeException('PUBLIC_RATE_LIMIT');
                    }
                }
            }
            $quoteNumber = InvoiceHelper::generateQuotationNumber($pdo);

            $stmt = $pdo->prepare("
                INSERT INTO quotations (
                    quotation_number, customer_id, customer_name, customer_phone,
                    project_title, valid_until, subtotal, discount_amount, loading_fee,
                    grand_total, status, notes, created_by, branch_id, idempotency_key,
                    idempotency_request_hash, source_ip
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $quoteNumber, $customerId, $customerName, $customerPhone,
                $projectTitle, $validUntil, $subtotal, $discountAmount, $loadingFee,
                $grandTotal, $status, $notes ?: null, $createdBy, $branchId,
                $idempotencyKey,
                $idempotencyKey !== null ? $idempotencyHash : null,
                $sourceIp
            ]);
            $quoteId = (int)$pdo->lastInsertId();

            $itemStmt = $pdo->prepare("
                INSERT INTO quotation_items (quotation_id, product_id, quantity, unit_price, line_total)
                VALUES (?, ?, ?, ?, ?)
            ");
            foreach ($lines as $line) {
                $itemStmt->execute([$quoteId, $line['product_id'], $line['quantity'],
                                    $line['unit_price'], $line['line_total']]);
            }

            if (!$isPublic) {
                Auth::logAudit($session['userId'], 'CREATE_QUOTATION', 'Quotations', $quoteId, "Created quotation #{$quoteNumber}", $request->getClientIp());
            }

            Database::commit();
            foreach ($publicLocks as $lockName) {
                $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
            }
            $publicLocks = [];

            if ($isPublic) {
                // Generic acknowledgement only: id, quotation number
                // and DRAFT status. No subtotal / discount_amount /
                // loading_fee / grand_total / branch_id — the inquiry
                // is still saved with server-side prices for staff
                // follow-up, but the unauthenticated caller learns
                // nothing about pricing.
                Response::success([
                    'id' => $quoteId,
                    'quotation_number' => $quoteNumber,
                    'status' => $status,
                ], 'Inquiry recorded successfully', 201);
            }

            // F-20/R-18 tax: prices are tax-included (same basis
            // as POS); report the included-tax portion of the
            // GOODS amount only (subtotal - discount). The loading
            // fee is mazdoor amanat, not a taxable sale amount,
            // so it stays out of the tax base.
            $taxRateStmt = $pdo->query("SELECT `value` FROM settings WHERE `key` = 'tax_rate' LIMIT 1");
            $taxRate = max(0.00, (float)($taxRateStmt ? $taxRateStmt->fetchColumn() : 0));
            Response::success([
                'id' => $quoteId,
                'quotation_number' => $quoteNumber,
                'subtotal' => $subtotal,
                'discount_amount' => $discountAmount,
                'loading_fee' => $loadingFee,
                'grand_total' => $grandTotal,
                'tax_rate' => $taxRate,
                'tax_amount' => $taxRate > 0
                    ? round(max(0.0, $subtotal - $discountAmount) * $taxRate / (100 + $taxRate), 2) : 0.00,
                'status' => $status,
                'branch_id' => $branchId,
                'requires_admin_conversion' => $loadingFee > 0.005,
                'conversion_note' => $loadingFee > 0.005
                    ? 'This estimate includes a loading fee, so an ADMIN must convert it to a sale. A cashier cannot convert it.'
                    : null,
            ], $loadingFee > 0.005 && !self::isAdmin($session)
                ? 'Quotation created successfully. It includes a loading fee, so an ADMIN must convert it to a sale.'
                : 'Quotation created successfully', 201);
        } catch (\PDOException $e) {
            Database::rollBack();
            foreach ($publicLocks as $lockName) {
                try { $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]); } catch (\Throwable $ignored) {}
            }
            if ($idempotencyKey !== null
                && ((string)$e->getCode() === '23000' || str_contains($e->getMessage(), '1062'))) {
                self::replayQuotation($pdo, $idempotencyKey, $session, $idempotencyHash);
            }
            error_log('Failed to create quotation: ' . $e->getMessage());
            Response::error('Failed to create quotation. Please try again.', 500);
        } catch (\Throwable $e) {
            Database::rollBack();
            foreach ($publicLocks as $lockName) {
                try { $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]); } catch (\Throwable $ignored) {}
            }
            if ($e->getMessage() === 'PUBLIC_RATE_LIMIT') {
                Response::error('Too many inquiries. Please contact us on WhatsApp.', 429);
            }
            if ($e->getMessage() === 'PUBLIC_RATE_BUSY') {
                Response::error('Inquiry is busy, please try again shortly.', 429);
            }
            error_log('Failed to create quotation: ' . $e->getMessage());
            Response::error('Failed to create quotation. Please try again.', 500);
        }
    }

    /**
     * PUT /api/quotations/{id} (L-03 minimal edit path)
     *
     * A DRAFT or SENT quotation that has not expired may be edited
     * (lines and/or customer details), by ADMIN or by a cashier of
     * the quotation's branch — the same permissions as create /
     * status / convert. Quotations are created as SENT in the real
     * flow, so SENT stays editable until acceptance; ACCEPTED/
     * CONVERTED/CANCELLED are locked (409); an EXPIRED quotation,
     * has passed, can never be edited or resurrected (409) — a
     * fresh quotation at current rates is required.
     *
     * Fields are optional: an absent field keeps its stored value
     * (so a customer-only edit need not resend lines, and the
     * loading fee the edit form does not show is preserved).
     * Pricing follows create: ADMIN custom rates, cashier at the
     * catalog selling price — except a cashier may keep a line's
     * existing rate unchanged (e.g. a public inquiry priced when
     * it arrived), and the cashier 5% discount cap still applies.
     * Branch and status cannot be changed here.
     */
    public function update(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        self::assertWriteBranch($session, $request->body('branch_id'));
        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) {
            Response::error('Invalid quotation ID.', 422);
            return;
        }
        $body = $request->body();
        $has = static fn (string $key): bool => is_array($body) && array_key_exists($key, $body);
        // Status is preserved by editing; checked against the stored row below.

        $pdo = Database::getConnection();
        $editedStatus = 'SENT';
        Database::beginTransaction();
        $fail = static function (string $message, int $status): void {
            Database::rollBack();
            Response::error($message, $status);
        };
        try {
            $stmt = $pdo->prepare('SELECT * FROM quotations WHERE id = ? FOR UPDATE');
            $stmt->execute([$id]);
            $quote = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$quote || self::hiddenFromCashier($session, $quote)) {
                $fail('Quotation not found.', 404);
            }
            $validUntilStored = $quote['valid_until'] ?? null;
            $isExpired = $quote['status'] === 'EXPIRED'
                || ($validUntilStored !== null && $validUntilStored !== ''
                    && substr((string)$validUntilStored, 0, 10) < date('Y-m-d'));
            if ($isExpired) {
                $fail('This quotation has expired and cannot be edited or reopened. Create a fresh quotation at current rates.', 409);
            }
            if (!in_array($quote['status'], ['DRAFT', 'SENT'], true)) {
                $fail("Only a DRAFT or SENT quotation can be edited. This quotation is {$quote['status']}.", 409);
            }
            if ($has('status') && strtoupper(trim((string)$body['status'])) !== $quote['status']) {
                $fail('Quotation status cannot be changed by editing. Use the status action instead.', 422);
            }
            if ($has('branch_id')) {
                $requestedBranch = self::requestedBranchId($body['branch_id']);
                $quoteBranch = $quote['branch_id'] !== null ? (int)$quote['branch_id'] : null;
                if ($requestedBranch !== null && $requestedBranch !== $quoteBranch) {
                    $fail('A quotation cannot be moved to another branch by editing.', 422);
                }
            }

            // Existing lines: kept as-is when items are not sent,
            // and their rates are the cashier's keep-unchanged set.
            $existingStmt = $pdo->prepare(
                'SELECT product_id, quantity, unit_price, line_total
                 FROM quotation_items WHERE quotation_id = ? ORDER BY id ASC'
            );
            $existingStmt->execute([$id]);
            $existingLines = $existingStmt->fetchAll(PDO::FETCH_ASSOC);
            $existingRates = [];
            // R-09: quantity already quoted at each existing rate.
            // Keeping an ADMIN custom rate is only for the quantity
            // already quoted at it; raising the quantity (or adding
            // duplicate lines) at that rate multiplies a custom
            // price the cashier may not set.
            $existingQtyAtRate = [];
            foreach ($existingLines as $line) {
                $rateKey = (int)$line['product_id'] . ':'
                    . number_format(round((float)$line['unit_price'], 2), 2, '.', '');
                $existingRates[(int)$line['product_id']][] = round((float)$line['unit_price'], 2);
                $existingQtyAtRate[$rateKey] = round(
                    ($existingQtyAtRate[$rateKey] ?? 0.0)
                    + round((float)$line['quantity'], 2), 2);
            }
            $keptQtyAtRate = [];

            // Customer / header fields (absent = keep stored value).
            $customerId = $quote['customer_id'] !== null ? (int)$quote['customer_id'] : null;
            if ($has('customer_id')) {
                $customerId = $body['customer_id'] ? (int)$body['customer_id'] : null;
                if ($customerId !== null && $customerId <= 0) {
                    $fail('Selected customer does not exist.', 422);
                }
            }
            $customerName = $has('customer_name')
                ? trim((string)$body['customer_name'])
                : trim((string)($quote['customer_name'] ?? ''));
            $customerPhone = $has('customer_phone')
                ? (trim((string)$body['customer_phone']) ?: null)
                : ($quote['customer_phone'] ?? null);
            if ($customerId !== null) {
                $custStmt = $pdo->prepare('SELECT name, phone FROM customers WHERE id = ?');
                $custStmt->execute([$customerId]);
                $custRow = $custStmt->fetch(PDO::FETCH_ASSOC);
                if (!$custRow) {
                    $fail('Selected customer does not exist.', 422);
                }
                if ($customerName === '') {
                    $customerName = (string)$custRow['name'];
                }
                if (!$customerPhone) {
                    $customerPhone = $custRow['phone'];
                }
            }
            if ($customerName === '') {
                $fail('Customer or contractor name is required.', 422);
            }
            $customerName = mb_substr($customerName, 0, 150, 'UTF-8');
            if ($customerPhone !== null) {
                $customerPhone = PhoneNumber::normalizePkMobile((string)$customerPhone)
                    ?? mb_substr((string)$customerPhone, 0, 50, 'UTF-8');
            }
            $projectTitle = $has('project_title') && trim((string)$body['project_title']) !== ''
                ? mb_substr(trim((string)$body['project_title']), 0, 200, 'UTF-8')
                : ($quote['project_title'] ?? 'General Construction Estimate');
            $notes = $has('notes')
                ? (trim((string)$body['notes']) ?: null)
                : self::notesWithoutLoadingMarker($quote['notes'] ?? null);

            $validUntil = $validUntilStored !== null && $validUntilStored !== ''
                ? substr((string)$validUntilStored, 0, 10) : null;
            if ($has('valid_until')) {
                if (!is_scalar($body['valid_until'])) {
                    $fail('valid_until must be a valid date (YYYY-MM-DD).', 422);
                }
                $validUntilRaw = trim((string)$body['valid_until']);
                if ($validUntilRaw !== '') {
                    if (!preg_match('/^\d{4}-\d{2}-\d{2}([ T]([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?)?$/', $validUntilRaw)) {
                        $fail('valid_until must be a valid date (YYYY-MM-DD).', 422);
                    }
                    $validUntilDay = substr($validUntilRaw, 0, 10);
                    $validDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $validUntilDay);
                    if ($validDate === false || $validDate->format('Y-m-d') !== $validUntilDay) {
                        $fail('valid_until must be a valid date (YYYY-MM-DD).', 422);
                    }
                    if ($validUntilDay < date('Y-m-d')) {
                        $fail('valid_until cannot be in the past. Choose today or a future date.', 422);
                    }
                    $validUntil = $validUntilDay;
                }
            }

            // Lines: absent = keep existing; present = full replace.
            $lines = [];
            $linesTotal = 0.0;
            if (!$has('items')) {
                foreach ($existingLines as $line) {
                    $lines[] = [
                        'product_id' => (int)$line['product_id'],
                        'quantity' => round((float)$line['quantity'], 2),
                        'unit_price' => round((float)$line['unit_price'], 2),
                        'line_total' => round((float)$line['line_total'], 2),
                    ];
                    $linesTotal = round($linesTotal + (float)$line['line_total'], 2);
                }
            } else {
                $items = $body['items'];
                if (!is_array($items) || $items === []) {
                    $fail('Quotation must contain at least one item.', 422);
                }
                if (count($items) > 100) {
                    $fail('Quotation cannot contain more than 100 items.', 422);
                }
                $productStmt = $pdo->prepare(
                    'SELECT id, selling_price, wholesale_price, status FROM products WHERE id = ?'
                );
                // S-07: batch prices are per branch; a legacy NULL
                // branch quotation prices in the session branch,
                // matching conversion.
                $quoteBranchId = !empty($quote['branch_id'])
                    ? (int)$quote['branch_id'] : (int)$session['branchId'];
                $reservedByProduct = [];
                foreach ($items as $it) {
                    if (!is_array($it)) {
                        $fail('Each quotation item must be an object.', 422);
                    }
                    $pId = (int)($it['product_id'] ?? 0);
                    $qtyRaw = $it['quantity'] ?? 0;
                    $qty = is_numeric($qtyRaw) ? (float)$qtyRaw : 0.0;
                    if ($pId <= 0 || $qty <= 0 || $qty > 1000000
                        || abs($qty - round($qty, 2)) > 0.0000001) {
                        $fail('Each quotation item needs a product and a valid quantity greater than zero with at most 2 decimal places.', 422);
                    }
                    $qty = round($qty, 2);
                    $productStmt->execute([$pId]);
                    $product = $productStmt->fetch(PDO::FETCH_ASSOC);
                    if (!$product || $product['status'] !== 'active') {
                        $fail('One or more quotation items are not available (discontinued/inactive products cannot be quoted).', 422);
                    }
                    $retailPrice = round((float)$product['selling_price'], 2);
                    $tier = strtolower(trim((string)($it['price_tier'] ?? '')));
                    if ($tier === 'wholesale' && !Policy::isAdmin($session)) {
                        $fail('Wholesale pricing is ADMIN-only.', 403);
                    }
                    if (isset($it['edited_unit_price'])
                        && $it['edited_unit_price'] !== null && $it['edited_unit_price'] !== '') {
                        if (!is_numeric($it['edited_unit_price'])) {
                            $fail('Edited price must be a number.', 422);
                        }
                        $price = round((float)$it['edited_unit_price'], 2);
                        if ($price < 0) {
                            $fail('Edited price cannot be negative.', 422);
                        }
                        // S-07 parity with checkout/quotation create:
                        // ADMIN any non-negative price; cashier floor
                        // is max(catalog retail, batch-quoted price).
                        if (!Policy::isAdmin($session)) {
                            $batchQuote = InventoryBatchHelper::quoteBatchPricing(
                                $pdo, $pId, $quoteBranchId, $qty, 'retail',
                                $retailPrice,
                                round((float)($product['wholesale_price'] ?? 0), 2),
                                $reservedByProduct[$pId] ?? 0.0, false
                            );
                            $batchPrice = round((float)$batchQuote['weighted_unit_price'], 2);
                            $cashierPriceFloor = max($retailPrice, $batchPrice);
                            if ($price < $cashierPriceFloor - 0.005) {
                                $fail('Cashier price Rs. '
                                    . number_format($cashierPriceFloor, 2)
                                    . ' se kam nahi kar sakta (retail Rs. '
                                    . number_format($retailPrice, 2)
                                    . ', batch price Rs. '
                                    . number_format($batchPrice, 2)
                                    . '); sirf zyada kar sakta hai. '
                                    . '(A cashier can only raise the price at or above the higher of retail and the batch price.)', 403);
                            }
                        }
                        $reservedByProduct[$pId] = round(($reservedByProduct[$pId] ?? 0.0) + $qty, 2);
                    } elseif (!isset($it['unit_price']) || $it['unit_price'] === ''
                        || (is_numeric($it['unit_price']) && (float)$it['unit_price'] <= 0)) {
                        $price = ($tier === 'wholesale'
                            && (float)($product['wholesale_price'] ?? 0) > 0)
                            ? round((float)$product['wholesale_price'], 2)
                            : $retailPrice;
                    } else {
                        if (!is_numeric($it['unit_price'])) {
                            $fail('Quotation item prices must be numbers.', 422);
                        }
                        $price = round((float)$it['unit_price'], 2);
                        if ($price < 0) {
                            $fail('Quotation item prices cannot be negative.', 422);
                        }
                        // Cashier: catalog selling price, or the
                        // line's existing rate kept unchanged for
                        // no more than the quantity already quoted
                        // at that rate (R-09).
                        if (!Policy::isAdmin($session)
                            && abs($price - $retailPrice) >= 0.005) {
                            if (!in_array($price, $existingRates[$pId] ?? [], true)) {
                                $fail('Custom quotation prices are ADMIN-only. A cashier quotes at the selling price (an existing line rate may be kept unchanged).', 403);
                            }
                            $rateKey = $pId . ':'
                                . number_format($price, 2, '.', '');
                            $keptQtyAtRate[$rateKey] = round(
                                ($keptQtyAtRate[$rateKey] ?? 0.0) + $qty, 2);
                            if ($keptQtyAtRate[$rateKey]
                                > ($existingQtyAtRate[$rateKey] ?? 0.0) + 0.005) {
                                $fail('Quantity at the existing custom rate cannot be increased by a cashier (already quoted '
                                    . number_format($existingQtyAtRate[$rateKey] ?? 0.0, 2)
                                    . ' at Rs. ' . number_format($price, 2)
                                    . '). Extra quantity must be at the selling price, or an ADMIN must edit this quotation.', 403);
                            }
                        }
                    }
                    $lineTotal = round($qty * $price, 2);
                    $linesTotal = round($linesTotal + $lineTotal, 2);
                    $lines[] = ['product_id' => $pId, 'quantity' => $qty,
                                'unit_price' => $price, 'line_total' => $lineTotal];
                }
            }
            if ($lines === []) {
                $fail('Quotation must contain at least one item.', 422);
            }

            // Discount / loading fee (absent = keep stored value;
            // loading fee falls back to the legacy notes marker).
            $presented = self::presentQuote($quote, $session);
            $discountAmount = round((float)($quote['discount_amount'] ?? 0), 2);
            if ($has('discount_amount')) {
                if (!is_numeric($body['discount_amount'])) {
                    $fail('Discount must be a number.', 422);
                }
                $discountAmount = round((float)$body['discount_amount'], 2);
            }
            $loadingFee = round((float)$presented['loading_fee'], 2);
            if ($has('loading_fee')) {
                if (!is_numeric($body['loading_fee'])) {
                    $fail('Loading fee must be a number.', 422);
                }
                $loadingFee = round((float)$body['loading_fee'], 2);
            }
            if ($discountAmount < 0) {
                $fail('Discount cannot be negative. Send loading_fee as its own amount.', 422);
            }
            if ($loadingFee < 0) {
                $fail('Loading fee cannot be negative.', 422);
            }
            if ($discountAmount > $linesTotal + 0.005) {
                $fail('Discount cannot exceed the goods subtotal. Loading fee cannot be discounted.', 422);
            }
            if (!Policy::isAdmin($session)) {
                $cap = Policy::cashierDiscountCap($linesTotal);
                if ($discountAmount > $cap + 0.01) {
                    $fail('Cashier discount is capped at 5% of the subtotal (Rs. '
                        . number_format($cap, 2) . '); ask an ADMIN for a larger discount.', 403);
                }
            }
            $grandTotal = max(0.0, round($linesTotal + $loadingFee - $discountAmount, 2));
            $editedStatus = $quote['status'];

            $upd = $pdo->prepare(
                "UPDATE quotations SET customer_id = ?, customer_name = ?,
                        customer_phone = ?, project_title = ?, valid_until = ?,
                        subtotal = ?, discount_amount = ?, loading_fee = ?,
                        grand_total = ?, notes = ?
                 WHERE id = ? AND status IN ('DRAFT', 'SENT')"
            );
            $upd->execute([
                $customerId, $customerName, $customerPhone, $projectTitle,
                $validUntil, $linesTotal, $discountAmount, $loadingFee,
                $grandTotal, $notes, $id,
            ]);
            $pdo->prepare('DELETE FROM quotation_items WHERE quotation_id = ?')
                ->execute([$id]);
            $itemStmt = $pdo->prepare(
                'INSERT INTO quotation_items (quotation_id, product_id, quantity, unit_price, line_total)
                 VALUES (?, ?, ?, ?, ?)'
            );
            foreach ($lines as $line) {
                $itemStmt->execute([$id, $line['product_id'], $line['quantity'],
                                    $line['unit_price'], $line['line_total']]);
            }
            Auth::logAudit(
                $session['userId'], 'UPDATE_QUOTATION', 'Quotations', $id,
                "Edited {$quote['status']} quotation {$quote['quotation_number']} (grand total Rs. "
                    . number_format($grandTotal, 2) . ')',
                $request->getClientIp()
            );
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            error_log('Failed to update quotation: ' . $e->getMessage());
            Response::error('Unable to update quotation. Please check details and try again.', 500);
            return;
        }

        Response::success([
            'id' => $id,
            'status' => $editedStatus,
            'subtotal' => $linesTotal,
            'discount_amount' => $discountAmount,
            'loading_fee' => $loadingFee,
            'grand_total' => $grandTotal,
            'requires_admin_conversion' => $loadingFee > 0.005,
            'conversion_note' => $loadingFee > 0.005
                ? 'This estimate includes a loading fee, so an ADMIN must convert it to a sale. A cashier cannot convert it.'
                : null,
        ], 'Quotation updated successfully');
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

        // Status values must match the DB ENUM
        // (DRAFT/SENT/ACCEPTED/CONVERTED/EXPIRED). CONVERTED is set only
        // by convert-to-sale, never directly, and a CONVERTED quotation
        // can never move back to another status.
        $validStatuses = ['DRAFT', 'SENT', 'ACCEPTED', 'EXPIRED'];
        if (!in_array($status, $validStatuses, true)) {
            Response::error('Invalid quotation status. Allowed: DRAFT, SENT, ACCEPTED, EXPIRED.', 422);
            return;
        }

        $pdo = Database::getConnection();
        // BE-05: status change + audit in one transaction (row locked
        // so the audited old status is the one actually replaced).
        Database::beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'SELECT id, branch_id, status, quotation_number, valid_until FROM quotations WHERE id = ? FOR UPDATE'
            );
            $stmt->execute([$id]);
            $quote = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$quote || self::hiddenFromCashier($session, $quote)) {
                Database::rollBack();
                Response::error('Quotation not found.', 404);
                return;
            }
            if ($quote['status'] === 'CONVERTED') {
                Database::rollBack();
                Response::error('A converted quotation cannot change status.', 409);
                return;
            }
            // L-03: an expired quotation (EXPIRED status, or its
            // valid_until date has passed) cannot be resurrected to
            // DRAFT/SENT/ACCEPTED — prices may have moved, so a
            // fresh quotation is required. Marking it EXPIRED is
            // still allowed.
            $validUntil = $quote['valid_until'] ?? null;
            $isExpired = $quote['status'] === 'EXPIRED'
                || ($validUntil !== null && $validUntil !== ''
                    && substr((string)$validUntil, 0, 10) < date('Y-m-d'));
            if ($isExpired && $status !== 'EXPIRED') {
                Database::rollBack();
                Response::error('This quotation has expired and cannot be reopened. Create a fresh quotation at current rates.', 409);
                return;
            }
            // Conditional update closes the race with a concurrent conversion.
            $upd = $pdo->prepare(
                "UPDATE quotations SET status = ? WHERE id = ? AND status <> 'CONVERTED'"
            );
            $upd->execute([$status, $id]);
            if ($upd->rowCount() !== 1 && $quote['status'] !== $status) {
                Database::rollBack();
                Response::error('A converted quotation cannot change status.', 409);
                return;
            }
            if ($quote['status'] !== $status) {
                Auth::logAudit(
                    $session['userId'], 'UPDATE_QUOTATION_STATUS', 'Quotations', $id,
                    "Quotation {$quote['quotation_number']} status {$quote['status']} -> {$status}",
                    $request->getClientIp()
                );
            }
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            error_log('Failed to update quotation status: ' . $e->getMessage());
            Response::error('Unable to update quotation status. Please try again.', 500);
            return;
        }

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
        // Payment method validation (Batch 2, audit item 27): known
        // methods only, stored canonically, so "cashh" cannot bypass
        // the cash-shift rule below.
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
        $creditOverrideReason = trim((string)$request->body('credit_limit_override_reason', ''));

        // Delivery truth (major 5): conversion no longer assumes the
        // customer picked everything up. Contract:
        //   delivery_status: DELIVERED | PARTIAL_DELIVERY |
        //     PENDING_DELIVERY (aliases PARTIAL/PENDING accepted).
        //     Absent = PENDING_DELIVERY (nothing picked up yet).
        //   delivery_items: [{quotation_item_id, delivered_quantity}]
        //     absolute quantity picked up now, per quotation line.
        // When delivery_items is sent, per-line quantities are the
        // truth and the stored status is derived from them. Without
        // it, DELIVERED means all lines fully picked, PENDING means
        // none, and PARTIAL is rejected (quantities are required to
        // say what was actually picked).
        $rawDeliveryStatus = $request->body('delivery_status');
        $requestedDeliveryStatus = $rawDeliveryStatus === null
            ? 'PENDING_DELIVERY'
            : match (strtoupper(trim((string)$rawDeliveryStatus))) {
                'DELIVERED' => 'DELIVERED',
                'PARTIAL', 'PARTIAL_DELIVERY' => 'PARTIAL_DELIVERY',
                'PENDING', 'PENDING_DELIVERY' => 'PENDING_DELIVERY',
                default => null,
            };
        if ($requestedDeliveryStatus === null) {
            Response::error('Invalid delivery_status. Use DELIVERED, PARTIAL_DELIVERY or PENDING_DELIVERY.', 422);
            return;
        }
        $deliveryItemsRaw = $request->body('delivery_items');
        $deliveredByQuoteItem = null;
        if ($deliveryItemsRaw !== null) {
            if (!is_array($deliveryItemsRaw)) {
                Response::error('delivery_items must be a list of {quotation_item_id, delivered_quantity}.', 422);
                return;
            }
            $deliveredByQuoteItem = [];
            foreach ($deliveryItemsRaw as $di) {
                if (!is_array($di)
                    || (int)($di['quotation_item_id'] ?? 0) <= 0
                    || !isset($di['delivered_quantity'])
                    || !is_numeric($di['delivered_quantity'])
                    || (float)$di['delivered_quantity'] < 0
                    || abs((float)$di['delivered_quantity']
                           - round((float)$di['delivered_quantity'], 2)) > 0.0000001) {
                    Response::error('Each delivery_items entry needs quotation_item_id and a non-negative delivered_quantity.', 422);
                    return;
                }
                $qiId = (int)$di['quotation_item_id'];
                $deliveredByQuoteItem[$qiId] = round(
                    ($deliveredByQuoteItem[$qiId] ?? 0) + (float)$di['delivered_quantity'], 2
                );
            }
        } elseif ($requestedDeliveryStatus === 'PARTIAL_DELIVERY') {
            Response::error('Partial delivery ke liye delivery_items mein har item ki delivered_quantity likhein. (PARTIAL_DELIVERY requires delivery_items with per-line delivered quantities.)', 422);
            return;
        }

        $pdo = Database::getConnection();

        // BE-14: an Idempotency-Key is REQUIRED (the frontend sends a
        // stable key per convert attempt) and replayed (same key +
        // same request returns the original conversion payload, incl.
        // invoice number, instead of a bare 409). The stored payload is
        // the exact response for this user (cashier payloads are
        // cost-masked before storage) and the hash binds user +
        // quotation, so a key cannot replay another user's result.
        $idempotencyKey = Idempotency::requireKey($request, 'convert a quotation to a sale');
        $idempotencyHash = Idempotency::requestHash(
            ['scope' => 'quotation_convert', 'user_id' => (int)$session['userId'],
             'quotation_id' => $id],
            $request->body()
        );
        if ($idempotencyKey !== null) {
            $record = Idempotency::findRecord($pdo, 'quotation_convert', $idempotencyKey, $idempotencyHash);
            if ($record !== null) {
                Idempotency::replayRecord($record, 'Quotation conversion already recorded. Returning the original invoice.');
            }
        }

        $phoneLock = null;
        $invoiceNumber = null;
        Database::beginTransaction();

        try {
            // M-25 canonical lock order, shared with POS sale create
            // (SalesController::store) so the two paths can never wait
            // on each other in a cycle:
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
            // Before M-25 this path locked product/branch-stock rows
            // in quotation-item order (and only when negative stock
            // was disallowed) BEFORE the customer/shift rows, while
            // POS took customer/shift/invoice before products in cart
            // order: a conversion and a sale (or two reversed item
            // lists) could deadlock / stall on the named lock.
            $idempotencyRecordId = $idempotencyKey !== null
                ? Idempotency::claim($pdo, 'quotation_convert', $idempotencyKey, $idempotencyHash, (int)$session['userId'])
                : null;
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
                Response::error('This quotation has already been converted into a sale.', 409);
                return;
            }

            // Expired quotations cannot convert (Batch 2, audit item
            // 33): explicit EXPIRED status, or valid_until in the
            // past (status is not auto-expired anywhere). A quotation
            // valid until today still converts. Prices may have
            // moved — make a fresh quotation instead.
            $validUntil = $quote['valid_until'] ?? null;
            if ($quote['status'] === 'EXPIRED'
                || ($validUntil !== null && $validUntil !== ''
                    && substr((string)$validUntil, 0, 10) < date('Y-m-d'))) {
                Database::rollBack();
                Response::error('Ye quotation expire ho chuki hai' . ($validUntil ? " (valid until {$validUntil})" : '') . '. Nayi quotation bana kar convert karein. (This quotation has expired; create a fresh one.)', 422);
                return;
            }

            // Atomic conversion claim: exactly one transaction can move
            // the quotation to CONVERTED. Any later failure rolls this
            // back with the rest of the conversion, so the quotation is
            // never left CONVERTED without its sale.
            $claim = $pdo->prepare(
                "UPDATE quotations SET status = 'CONVERTED'
                 WHERE id = ? AND status <> 'CONVERTED'"
            );
            $claim->execute([$id]);
            if ($claim->rowCount() !== 1) {
                Database::rollBack();
                Response::error('This quotation has already been converted into a sale.', 409);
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
                SELECT qi.*, p.purchase_price, p.selling_price, p.wholesale_price, p.current_stock,
                       p.status AS product_status, p.name AS product_name
                FROM quotation_items qi
                JOIN products p ON qi.product_id = p.id
                WHERE qi.quotation_id = ?
            ");
            $itemsStmt->execute([$id]);
            $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

            if (empty($items)) {
                Database::rollBack();
                Response::error('Quotation has no items to convert.', 422);
                return;
            }
            // F-17: a product discontinued after quoting cannot be
            // sold through conversion either.
            foreach ($items as $statusItem) {
                if (($statusItem['product_status'] ?? 'active') !== 'active') {
                    throw new \Exception("'{$statusItem['product_name']}' is {$statusItem['product_status']} and cannot be sold. Reactivate it or create a fresh quotation without it.");
                }
            }

            // Per-line delivered/remaining truth for the sale.
            $deliveredByItemId = [];
            $totalDeliveredQty = 0.00;
            $totalRemainingQty = 0.00;
            $quoteItemIds = array_map(static fn($it) => (int)$it['id'], $items);
            if ($deliveredByQuoteItem !== null) {
                foreach (array_keys($deliveredByQuoteItem) as $qiId) {
                    if (!in_array($qiId, $quoteItemIds, true)) {
                        throw new \Exception('DELIVERY_422: delivery_items contains an item that does not belong to this quotation.');
                    }
                }
            }
            foreach ($items as $it) {
                $qty = (float)$it['quantity'];
                $deliveredQty = $deliveredByQuoteItem !== null
                    ? round((float)($deliveredByQuoteItem[(int)$it['id']] ?? 0), 2)
                    : ($requestedDeliveryStatus === 'DELIVERED' ? $qty : 0.00);
                if ($deliveredQty > $qty + 0.001) {
                    throw new \Exception('DELIVERY_422: Delivered quantity cannot exceed the quotation quantity for an item.');
                }
                $deliveredQty = max(0.00, min($qty, $deliveredQty));
                $deliveredByItemId[(int)$it['id']] = $deliveredQty;
                $totalDeliveredQty += $deliveredQty;
                $totalRemainingQty += round($qty - $deliveredQty, 2);
            }
            $deliveryStatus = $totalRemainingQty <= 0.001
                ? 'DELIVERED'
                : ($totalDeliveredQty <= 0.001 ? 'PENDING_DELIVERY' : 'PARTIAL_DELIVERY');

            // Check configurable negative stock policy
            $negSettingStmt = $pdo->query("SELECT `value` FROM settings WHERE `key` = 'allow_negative_stock' LIMIT 1");
            $allowNegativeStock = filter_var($negSettingStmt ? $negSettingStmt->fetchColumn() : false, FILTER_VALIDATE_BOOLEAN);

            // Stage G: quantities aggregated per product so duplicate
            // quotation lines cannot oversell. M-25: the product /
            // branch-stock row locks and the stock check itself are
            // deferred until after the customer and shift locks
            // (canonical step 5, below), instead of locking here in
            // quotation-item order before those rows.
            $qtyByProduct = [];
            foreach ($items as $it) {
                $qtyByProduct[(int)$it['product_id']] =
                    ($qtyByProduct[(int)$it['product_id']] ?? 0) + (float)$it['quantity'];
            }

            // COGS is finalized from FIFO batch consumption below; the
            // sale row starts at 0 and is updated in this transaction.
            $totalCogs = 0.0;

            // Bill totals identity: lines total + loading fee - discount
            // = grand total. The loading fee is its own amount (notes
            // (column / legacy note, never a negative discount) and is
            // carried into sales.loading_fee. Discount is derived from
            // the stored grand total so legacy rows (negative discount
            // encoding, cart line discounts folded into subtotal) still
            // convert at exactly the quoted total with an honest split.
            $linesTotal = 0.0;
            foreach ($items as $it) {
                $linesTotal = round($linesTotal + round((float)$it['line_total'], 2), 2);
            }
            $loadingFee = round((float)($quote['loading_fee'] ?? 0), 2);
            if ($loadingFee <= 0) {
                $loadingFee = self::loadingFeeFromNotes($quote['notes'] ?? null);
            }
            $grandTotal = round((float)$quote['grand_total'], 2);
            $discountAmount = round($linesTotal + $loadingFee - $grandTotal, 2);
            if ($discountAmount < -0.01) {
                // Stored total exceeds lines + loading (inconsistent
                // legacy row): recompute from the stored discount
                // instead of inventing a negative discount.
                $discountAmount = max(0.0, round((float)$quote['discount_amount'], 2));
                $grandTotal = max(0.0, round($linesTotal + $loadingFee - $discountAmount, 2));
            } else {
                $discountAmount = max(0.0, $discountAmount);
            }
            // F-07/F-20: a stored discount larger than the goods
            // lines (legacy row) would discount the loading fee at
            // conversion; refuse instead of silently converting.
            if ($discountAmount > $linesTotal + 0.005) {
                throw new \Exception('Quotation discount exceeds the goods total; create a fresh quotation with a corrected discount.');
            }
            // B2-03: re-apply the cashier Policy caps at conversion.
            // A quotation may have been created by an ADMIN (or before
            // the caps existed) with terms a cashier may not sell on;
            // converting must not become a way around them. Checked
            // here, before any customer/stock/money write (the
            // CONVERTED claim above rolls back with this transaction).
            // Policy::assertCashierDiscount() exits directly, so the
            // cap is compared here and thrown for rollback + 403.
            if (!Policy::isAdmin($session)) {
                if ($loadingFee > 0.005) {
                    throw new \Exception('CASHIER_POLICY: Loading fee wali quotation cashier convert nahi kar sakta; ADMIN se convert karwayein. (A quotation with a loading fee must be converted by an ADMIN.)');
                }
                $discountCap = Policy::cashierDiscountCap($linesTotal);
                if ($discountAmount > $discountCap + 0.01) {
                    throw new \Exception(
                        'CASHIER_POLICY: Cashier discount zyada se zyada 5% (Rs. '
                        . number_format($discountCap, 2) . ') ho sakta hai; is quotation ka discount Rs. '
                        . number_format($discountAmount, 2) . ' hai. ADMIN se convert karwayein. '
                        . '(Cashier discount is capped at 5% of the subtotal; ask an ADMIN to convert this quotation.)'
                    );
                }
                $reservedByProduct = [];
                foreach ($items as $policyItem) {
                    // Wholesale/custom prices are ADMIN-only: any line
                    // not at the current catalog selling price (the
                    // wholesale tier price, a custom price, or a price
                    // from before a catalog change) needs an ADMIN.
                    // M-23: a retail BATCH price (server-priced estimate)
                    // is not a custom price: allow it when it still
                    // equals the current FIFO batch retail price for
                    // this branch/quantity, exactly what checkout
                    // would charge now.
                    $linePrice = round((float)$policyItem['unit_price'], 2);
                    $retailPrice = round((float)$policyItem['selling_price'], 2);
                    $pId = (int)$policyItem['product_id'];
                    $reservedQty = $reservedByProduct[$pId] ?? 0.0;
                    $batchQuote = InventoryBatchHelper::quoteBatchPricing(
                        $pdo, $pId, $branchId, (float)$policyItem['quantity'], 'retail',
                        $retailPrice,
                        round((float)($policyItem['wholesale_price'] ?? 0), 2),
                        $reservedQty, false
                    );
                    $reservedByProduct[$pId] = round($reservedQty + (float)$policyItem['quantity'], 2);
                    $batchPrice = round((float)$batchQuote['weighted_unit_price'], 2);
                    // S-07 parity: a cashier may convert a line priced
                    // at the server batch price itself (even when that
                    // batch price is below catalog retail), or at/above
                    // the floor max(retail, batch price) — a raised
                    // udhaar rate. Anything between retail and a dearer
                    // batch price, or below both, is a wholesale/custom
                    // price and needs an ADMIN.
                    $cashierPriceFloor = max($retailPrice, $batchPrice);
                    if ($linePrice < $cashierPriceFloor - 0.005
                        && abs($linePrice - $batchPrice) >= 0.005) {
                        throw new \Exception(
                            'CASHIER_POLICY: Is quotation ki ek line price Rs. '
                            . number_format($linePrice, 2)
                            . ' allowed floor Rs. ' . number_format($cashierPriceFloor, 2)
                            . ' (retail Rs. ' . number_format($retailPrice, 2)
                            . ', batch price Rs. ' . number_format($batchPrice, 2)
                            . ') se kam hai; cashier convert nahi kar sakta, ADMIN se convert karwayein. '
                            . '(Wholesale/custom quotation prices below the higher of retail and the batch price are ADMIN-only; ask an ADMIN to convert this quotation.)'
                        );
                    }
                }
            }
            $reqPaid = $request->body('paid_amount');
            $actualPaid = $reqPaid !== null ? round((float)$reqPaid, 2) : $grandTotal;
            if ($actualPaid < 0 || $actualPaid > $grandTotal + 0.01) {
                throw new \Exception('Paid amount cannot exceed the quotation total.');
            }
            $dueAmount = max(0, round($grandTotal - $actualPaid, 2));
            if ($paymentMethod === 'Credit' && $actualPaid > 0.005) {
                throw new \Exception('CREDIT_PAID: Credit (khata) conversion par paid amount 0 hona chahiye. Kuch paisay mile hain to un ka method (Cash/Bank waghera) chunein. (A Credit conversion cannot carry a paid amount.)');
            }

            // Conversion inherits the quotation's customer. A quotation
            // without a customer_id resolves by normalized mobile
            // (same khata identity) or auto-creates as before, so
            // existing quotations keep converting fully paid.
            $custId = $quote['customer_id'] ? (int)$quote['customer_id'] : null;
            $canonicalPhone = PhoneNumber::normalizePkMobile((string)($quote['customer_phone'] ?? ''));
            if (!$custId && $canonicalPhone !== null) {
                // M-25 step 2: serialize find-or-create for this
                // number exactly like POS checkout, so a conversion
                // and a POS bill for the same new mobile cannot create
                // duplicate customers. Released after commit/rollback
                // below, so a waiting bill sees the committed row.
                $phoneLock = 'cust_mobile_' . PhoneNumber::matchKey($canonicalPhone);
                $phoneLockStmt = $pdo->prepare('SELECT GET_LOCK(?, 10)');
                $phoneLockStmt->execute([$phoneLock]);
                if ((int)$phoneLockStmt->fetchColumn() !== 1) {
                    throw new \Exception('MOBILE_LOCK: Customer lookup is busy, please try again.');
                }
                $custId = PhoneNumber::findCustomerIdByMobile($pdo, $canonicalPhone);
            }
            if (!$custId) {
                // Batch 2 (audit item 33): udhaar needs a mobile khata
                // identity, exactly like POS. A fully-paid conversion
                // without a mobile still works as before.
                if ($dueAmount > 0.005 && $canonicalPhone === null) {
                    throw new \Exception('MOBILE_REQUIRED: Udhaar (credit) conversion ke liye customer ka mobile number lazmi hai. Quotation par mobile likhein ya poori payment lein. (Customer mobile number is required for a credit conversion.)');
                }
                if ($canonicalPhone === null) {
                    // M-03: fully-paid mobile-less conversion resolves
                    // to the shared walk-in customer. Never insert a
                    // blank-phone non-walk-in row (repeat conversions
                    // used to pile them up, bypassing khata identity).
                    $walkStmt = $pdo->prepare(
                        'SELECT id FROM customers WHERE is_walk_in = 1 ORDER BY id ASC LIMIT 1 FOR UPDATE'
                    );
                    $walkStmt->execute();
                    $walkId = $walkStmt->fetchColumn();
                    if ($walkId) {
                        $custId = (int)$walkId;
                    } else {
                        $insWalk = $pdo->prepare("
                            INSERT INTO customers (name, phone, address, credit_limit, is_walk_in)
                            VALUES ('Walk-in Customer', NULL, 'From Quotation', 0, 1)
                        ");
                        $insWalk->execute();
                        $custId = (int)$pdo->lastInsertId();
                    }
                } else {
                    // B2-03: auto-created khata gets credit_limit 0, the
                    // same default as POS auto-create / the customers
                    // table — conversion no longer silently grants a
                    // Rs. 50,000 limit nobody approved. (In this system
                    // 0 means "no limit set", as in POS; an ADMIN sets a
                    // real limit in Customers when one is wanted.)
                    $insCust = $pdo->prepare("
                        INSERT INTO customers (name, phone, address, credit_limit, is_walk_in)
                        VALUES (?, ?, 'From Quotation', 0, 0)
                    ");
                    $insCust->execute([$quote['customer_name'], $canonicalPhone]);
                    $custId = (int)$pdo->lastInsertId();
                }
            }

            // Lock the customer row (POS lock order: customer before
            // shift) so advance consumption and the credit-limit
            // check cannot race a concurrent khata payment.
            $custLockStmt = $pdo->prepare(
                'SELECT id, name, phone, is_walk_in, outstanding_balance, credit_limit
                 FROM customers WHERE id = ? FOR UPDATE'
            );
            $custLockStmt->execute([$custId]);
            $lockedCustomer = $custLockStmt->fetch(PDO::FETCH_ASSOC);
            if (!$lockedCustomer) {
                throw new \Exception("Customer ID #{$custId} not found.");
            }
            $isWalkInCustomer = (int)$lockedCustomer['is_walk_in'] === 1;
            $customerMobile = PhoneNumber::normalizePkMobile((string)($lockedCustomer['phone'] ?? ''))
                ?? $canonicalPhone;

            // Advance available in the conversion branch (same formula
            // as POS): it is auto-used against the due below, so the
            // mobile / credit-limit rules apply to the due that
            // remains AFTER advance, not the gross due.
            $availableAdvance = 0.00;
            if ($dueAmount > 0.005 && !$isWalkInCustomer) {
                $advanceStmt = $pdo->prepare(
                    "SELECT
                        COALESCE((SELECT SUM(amount) FROM customer_payments
                                  WHERE customer_id = ? AND branch_id = ? AND status = 'COMPLETED'), 0)
                        - COALESCE((SELECT SUM(CASE WHEN entry_type = 'REVERSAL' THEN -amount ELSE amount END)
                                    FROM customer_payment_allocations
                                    WHERE customer_id = ? AND branch_id = ?), 0) AS available_advance"
                );
                $advanceStmt->execute([$custId, $branchId, $custId, $branchId]);
                $availableAdvance = max(0.00, round((float)$advanceStmt->fetchColumn(), 2));
            }
            $dueAfterAdvance = round(max(0.00, $dueAmount - min($dueAmount, $availableAdvance)), 2);

            $creditLimitOverrideUsed = false;
            if ($dueAfterAdvance > 0.005) {
                if ($isWalkInCustomer) {
                    throw new \Exception('MOBILE_REQUIRED: Walk-in customer udhaar nahi le sakta. Customer ka mobile number wala khata chunein ya poori payment lein. (Walk-in customers cannot take credit.)');
                }
                if ($customerMobile === null) {
                    throw new \Exception('MOBILE_REQUIRED: Udhaar (credit) conversion ke liye customer ka mobile number lazmi hai. Pehle customer ke khate mein mobile number add karein ya poori payment lein. (Customer mobile number is required for a credit conversion.)');
                }
                // Credit limit, same rule and ADMIN override pattern
                // as POS checkout (credit_limit_override_reason).
                $creditLimit = round((float)($lockedCustomer['credit_limit'] ?? 0), 2);
                if ($creditLimit > 0) {
                    $currentBalance = round((float)($lockedCustomer['outstanding_balance'] ?? 0), 2);
                    $projectedBalance = round($currentBalance + $dueAfterAdvance, 2);
                    if ($projectedBalance > $creditLimit + 0.01) {
                        if ($creditOverrideReason === '') {
                            throw new \Exception(sprintf(
                                'CREDIT_LIMIT_EXCEEDED: Credit limit Rs. %s exceeded. Current balance Rs. %s, this conversion adds Rs. %s udhaar (projected Rs. %s). Collect payment or ask an ADMIN to override with a reason.',
                                number_format($creditLimit, 2), number_format($currentBalance, 2),
                                number_format($dueAfterAdvance, 2), number_format($projectedBalance, 2)
                            ));
                        }
                        if (!self::isAdmin($session)) {
                            throw new \Exception('CREDIT_OVERRIDE_FORBIDDEN: Only an ADMIN can override the credit limit.');
                        }
                        $creditLimitOverrideUsed = true;
                    }
                }
            }
            $paymentStatus = $dueAmount <= 0.01 ? 'PAID' : ($actualPaid > 0 ? 'PARTIAL' : 'DUE');

            // Checkout-payment parity with POS sales: money received at
            // conversion is recorded as a checkout customer_payments row
            // (below), so sale void can reconcile and refund it. Cash
            // received requires the converter's own OPEN shift in the
            // conversion branch, exactly like a cash POS sale; the shift
            // is resolved server-side, never from the client.
            $isCashPayment = $paymentMethod === 'Cash';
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
            // M-25 step 5: lock every distinct product row in
            // ASCENDING product_id (each followed by its branch stock
            // row), whatever the quotation-item order, then run the
            // Stage G global + branch stock check on the locked
            // rows. The rows are locked even when negative stock is
            // allowed: batch consumption below must stay gated by
            // the product lock, and the stock UPDATEs would take the
            // same row locks later in item order anyway.
            $lockProductIds = array_keys($qtyByProduct);
            sort($lockProductIds);
            $pLockStmt = $pdo->prepare(
                "SELECT name, unit, current_stock FROM products WHERE id = ? FOR UPDATE"
            );
            $bsLockStmt = $pdo->prepare(
                "SELECT current_stock FROM branch_stocks WHERE branch_id = ? AND product_id = ? FOR UPDATE"
            );
            foreach ($lockProductIds as $checkPid) {
                $checkQty = $qtyByProduct[$checkPid];
                $pLockStmt->execute([$checkPid]);
                $pRow = $pLockStmt->fetch(PDO::FETCH_ASSOC);
                $bsLockStmt->execute([$branchId, $checkPid]);
                $branchAvailable = (float)($bsLockStmt->fetchColumn() ?: 0);
                if (!$allowNegativeStock) {
                    if ($pRow && (float)$pRow['current_stock'] < $checkQty) {
                        throw new \Exception("Insufficient stock available for '{$pRow['name']}'. Requested: {$checkQty}, Available: " . max(0, (float)$pRow['current_stock']) . " {$pRow['unit']}.");
                    }
                    if ($branchAvailable < $checkQty) {
                        throw new \Exception("Insufficient branch stock available for '" . ($pRow['name'] ?? $checkPid) . "'. Requested: {$checkQty}, Available: " . max(0, $branchAvailable) . " " . ($pRow['unit'] ?? '') . ".");
                    }
                }
            }
            // M-25 step 5b: lock the FIFO batch rows of those
            // products (ascending product, then received_date/id —
            // the order consumeStockForSale reads them) BEFORE the
            // invoice lock. POS checkout does the same before its
            // pricing quote, so neither path can hold the invoice
            // lock while waiting for a batch the other path holds.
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
            $grossProfit = round($grandTotal - $totalCogs, 2);

            // F-20/R-18 tax: same tax-included basis as POS — the
            // stored tax_amount is the included portion of the
            // GOODS amount (lines - discount) at the settings
            // rate. The loading fee (mazdoor amanat) is excluded
            // from the tax base, matching the quotation response.
            $taxRateStmt = $pdo->query("SELECT `value` FROM settings WHERE `key` = 'tax_rate' LIMIT 1");
            $taxRate = max(0.00, (float)($taxRateStmt ? $taxRateStmt->fetchColumn() : 0));
            $taxAmount = $taxRate > 0
                ? round(max(0.0, $linesTotal - $discountAmount) * $taxRate / (100 + $taxRate), 2) : 0.00;

            // M-25 step 6: allocate the invoice number LAST, after
            // every row lock and validation, immediately before the
            // INSERT that uses it. The named lock must still be held
            // until commit (allocation is MAX(sequence)+1, so
            // releasing earlier could hand the same number to a
            // concurrent bill); it is released explicitly right after
            // commit/rollback below instead of at connection close.
            $invoiceNumber = InvoiceHelper::generateInvoiceNumber($pdo);
            $insSale = $pdo->prepare("
                INSERT INTO sales (
                    invoice_number, customer_id, branch_id, sale_date, subtotal, tax_amount, discount_amount,
                    grand_total, original_grand_total, net_total, returned_amount, cogs_total, gross_profit,
                    paid_amount, tendered_amount, due_amount, payment_method, payment_status, cashier_id, cashier_name, shift_id, loading_fee, delivery_status
                ) VALUES (?, ?, ?, NOW(), ?, ?, ?, ?, ?, ?, 0.00, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $insSale->execute([
                $invoiceNumber,
                $custId,
                $branchId,
                $linesTotal,
                $taxAmount,
                $discountAmount,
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
                $shiftId,
                $loadingFee,
                $deliveryStatus
            ]);
            $saleId = (int)$pdo->lastInsertId();

            // BIZ-18: allocate the order discount to lines (exact
            // cents, largest remainder) so line_profit is net of it;
            // loading fee stays separate income in the header.
            $allocByItemId = [];
            {
                $netCents = 0;
                foreach ($items as $itAlloc) {
                    $netCents += (int)round((float)$itAlloc['line_total'] * 100);
                }
                $discCents = (int)round($discountAmount * 100);
                $doneCents = 0;
                $remainders = [];
                foreach ($items as $itAlloc) {
                    $exact = $netCents > 0
                        ? $discCents * (int)round((float)$itAlloc['line_total'] * 100) / $netCents
                        : 0.0;
                    $floor = (int)floor($exact);
                    $allocByItemId[(int)$itAlloc['id']] = $floor;
                    $remainders[(int)$itAlloc['id']] = $exact - $floor;
                    $doneCents += $floor;
                }
                $order = array_keys($remainders);
                usort($order, static fn($a, $b) => $remainders[$b] <=> $remainders[$a]);
                for ($i = 0; $doneCents < $discCents && $order !== []; $i++) {
                    $allocByItemId[$order[$i % count($order)]]++;
                    $doneCents++;
                }
                foreach ($allocByItemId as $k => $cents) {
                    $allocByItemId[$k] = $cents / 100;
                }
            }

            $insSaleItem = $pdo->prepare("
                INSERT INTO sale_items (
                    sale_id, product_id, quantity, unit_cost, unit_price, discount,
                    order_discount_allocated, line_total, line_profit,
                    returned_quantity, remaining_quantity, delivered_quantity
                ) VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?, 0.00, ?, ?)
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

            // R-17: duplicate lines for one product share the
            // snapshot current_stock; track the running balance
            // so line 2's stock_before is after line 1, not the
            // same opening figure repeated.
            $runningStock = [];
            foreach ($items as $it) {
                $pId = (int)$it['product_id'];
                $qty = (float)$it['quantity'];
                // Quotation custom price is preserved as revenue; COGS
                // comes from the FIFO batches actually consumed.
                $price = (float)$it['unit_price'];
                $lineTotal = round((float)$it['line_total'], 2);
                $curStock = $runningStock[$pId] ?? (float)$it['current_stock'];
                $runningStock[$pId] = round($curStock - $qty, 2);

                $deliveredQty = $deliveredByItemId[(int)$it['id']] ?? 0.00;
                $remainingQty = round(max(0.00, $qty - $deliveredQty), 2);
                $insSaleItem->execute([$saleId, $pId, $qty, (float)$it['purchase_price'], $price,
                    $allocByItemId[(int)$it['id']] ?? 0.00, $lineTotal, 0, $remainingQty, $deliveredQty]);
                $saleItemId = (int)$pdo->lastInsertId();
                if ($totalRemainingQty > 0.001 && $deliveredQty > 0.001) {
                    $pdo->prepare(
                        "INSERT INTO sale_delivery_logs (
                            sale_id, sale_item_id, delivered_quantity, total_delivered_after,
                            remaining_after, notes, recorded_by
                         ) VALUES (?, ?, ?, ?, ?, ?, ?)"
                    )->execute([
                        $saleId, $saleItemId, $deliveredQty, $deliveredQty, $remainingQty,
                        'Picked up at quotation conversion (partial delivery)',
                        (int)$session['userId'],
                    ]);
                }
                $consumption = InventoryBatchHelper::consumeStockForSale(
                    $pdo, $pId, $branchId, $qty, $saleId, $saleItemId, 'retail'
                );
                $cost = $consumption['effective_unit_cost'];
                $lineCost = $consumption['cogs'];
                $lineProfit = round(
                    $lineTotal - ($allocByItemId[(int)$it['id']] ?? 0.00) - $lineCost, 2);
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

            // F-05: WAC follows remaining batches under FIFO
            // (AVCO average is unchanged by a sale).
            self::refreshWeightedAvgCost($pdo, array_unique(array_map(
                static fn($it) => (int)$it['product_id'], $items
            )));
            $grossProfit = round($grandTotal - $totalCogs, 2);
            $pdo->prepare("UPDATE sales SET cogs_total = ?, gross_profit = ? WHERE id = ?")
                ->execute([round($totalCogs, 2), $grossProfit, $saleId]);

            // Batch 2 (audit item 33): existing khata advance in the
            // conversion branch is auto-used against the due, exactly
            // like POS checkout. Advance raises paid_amount / lowers
            // due_amount through allocations; it is not new money, so
            // total_paid grows only by money received at conversion
            // and outstanding only by the uncovered due.
            $advanceApplied = 0.00;
            $advanceRemaining = 0.00;
            if ($dueAmount > 0.005 && !$isWalkInCustomer) {
                $advance = CustomerPaymentService::consumeAdvance($pdo, $custId, $branchId, [
                    'type' => 'sale',
                    'id' => $saleId,
                    'invoice_number' => $invoiceNumber,
                    'paid_cents' => (int)round($actualPaid * 100),
                    'remaining_cents' => (int)round($dueAmount * 100),
                ], (int)$session['userId']);
                $advanceApplied = (float)$advance['advance_applied'];
                $advanceRemaining = (float)$advance['advance_remaining'];
                if ($advanceApplied > 0) {
                    $dueAmount = round($dueAmount - $advanceApplied, 2);
                    $paymentStatus = $dueAmount > 0.005 ? 'PARTIAL' : 'PAID';
                }
            }
            $paidAmountFinal = round($actualPaid + $advanceApplied, 2);

            $pdo->prepare("
                UPDATE customers
                SET total_purchases = total_purchases + ?,
                    total_paid = total_paid + ?,
                    outstanding_balance = outstanding_balance + ?
                WHERE id = ?
            ")->execute([$grandTotal, $actualPaid, $dueAmount, $custId]);

            if ($creditLimitOverrideUsed) {
                // Direct insert so the override audit is part of this
                // transaction and rolls back with the conversion.
                $pdo->prepare(
                    "INSERT INTO audit_logs (user_id, action, module, record_id, details, ip_address)
                     VALUES (?, 'CREDIT_LIMIT_OVERRIDE', 'Quotations', ?, ?, ?)"
                )->execute([
                    (int)$session['userId'], $saleId,
                    "ADMIN overrode credit limit for quotation {$quote['quotation_number']} conversion to invoice #{$invoiceNumber}. Reason: {$creditOverrideReason}",
                    $request->getClientIp(),
                ]);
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

            // Status was already claimed CONVERTED at the start of this
            // transaction (conditional update above).

            Auth::logAudit(
                $session['userId'],
                'CONVERT_QUOTATION_TO_SALE',
                'Quotations',
                $saleId,
                "Converted quotation {$quote['quotation_number']} to invoice {$invoiceNumber}",
                $request->getClientIp()
            );

            // B2-03: COGS/profit masked for cashiers (0.0, the same
            // pattern as POS sale responses); ADMIN sees real values.
            $convertPayload = [
                'sale_id'        => $saleId,
                'branch_id'      => $branchId,
                'invoice_number' => $invoiceNumber,
                'cogs_total'     => self::isAdmin($session) ? round($totalCogs, 2) : 0.0,
                'gross_profit'   => self::isAdmin($session) ? round($grossProfit - $loadingFee, 2) : 0.0,
                'subtotal'       => $linesTotal,
                'discount_amount' => $discountAmount,
                'loading_fee'    => $loadingFee,
                'grand_total'    => $grandTotal,
                'customer_id'    => $custId,
                'paid_amount'    => $paidAmountFinal,
                'due_amount'     => $dueAmount,
                'payment_status' => $paymentStatus,
                'advance_applied' => $advanceApplied,
                'advance_remaining' => $advanceRemaining,
                'delivery_status' => $deliveryStatus,
                'delivered_quantity' => round($totalDeliveredQty, 2),
                'remaining_quantity' => round($totalRemainingQty, 2),
            ];
            if ($idempotencyRecordId !== null) {
                Idempotency::complete($pdo, $idempotencyRecordId, 'sale', $saleId, $convertPayload);
            }
            Database::commit();
            // M-25: committed invoice is visible, so the next
            // allocator cannot reuse the number; free both named
            // locks now instead of at connection close.
            self::releaseInvoiceNumberLock($pdo, $invoiceNumber);
            if ($phoneLock !== null) {
                try {
                    $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$phoneLock]);
                } catch (\Throwable $ignored) {
                }
                $phoneLock = null;
            }
            $convertPayload['idempotent_replay'] = false;
            Response::success($convertPayload, "Quotation converted to Invoice {$invoiceNumber} successfully!", 201);
        } catch (\Throwable $e) {
            Database::rollBack();
            // Rolled back: no sale row carries the number, so freeing
            // the allocation lock lets the next bill reuse the
            // sequence (no gap, no duplicate).
            self::releaseInvoiceNumberLock($pdo, $invoiceNumber);
            if ($phoneLock !== null) {
                try {
                    $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$phoneLock]);
                } catch (\Throwable $ignored) {
                }
                $phoneLock = null;
            }
            // Concurrent duplicate with the same key: the winner has
            // committed by the time the unique index rejects us, so
            // replay its conversion instead of erroring.
            if ($idempotencyKey !== null && Idempotency::isUniqueViolation($e)) {
                $record = Idempotency::findRecord($pdo, 'quotation_convert', $idempotencyKey, $idempotencyHash);
                if ($record !== null) {
                    Idempotency::replayRecord($record, 'Quotation conversion already recorded. Returning the original invoice.');
                }
            }
            $msg = $e->getMessage();
            if (str_starts_with($msg, 'CASHIER_POLICY:')) {
                Response::error(trim(str_replace('CASHIER_POLICY:', '', $msg)), 403);
                return;
            }
            foreach (['MOBILE_REQUIRED:', 'CREDIT_LIMIT_EXCEEDED:', 'CREDIT_PAID:'] as $prefix) {
                if (str_starts_with($msg, $prefix)) {
                    Response::error(trim(str_replace($prefix, '', $msg)), 422);
                    return;
                }
            }
            if (str_starts_with($msg, 'CREDIT_OVERRIDE_FORBIDDEN:')) {
                Response::error(trim(str_replace('CREDIT_OVERRIDE_FORBIDDEN:', '', $msg)), 403);
                return;
            }
            if (str_starts_with($msg, 'DELIVERY_422:')) {
                Response::error(trim(str_replace('DELIVERY_422:', '', $msg)), 422);
                return;
            }
            if (str_starts_with($msg, 'Paid amount cannot exceed')) {
                Response::error('Paid amount cannot exceed the quotation total.', 422);
                return;
            }
            // BE-03 allowlist: only known business messages reach the
            // client. Raw exception/SQLSTATE text (table/column names,
            // constraint detail) is logged, never leaked, like sales.
            if (str_starts_with($msg, 'OPEN_SHIFT_REQUIRED:')
                || str_starts_with($msg, 'MOBILE_LOCK:')) {
                Response::error(trim(str_replace(
                    ['OPEN_SHIFT_REQUIRED:', 'MOBILE_LOCK:'], '', $msg
                )), 409);
                return;
            }
            if (str_starts_with($msg, 'Insufficient stock')
                || str_starts_with($msg, 'Insufficient branch stock')) {
                Response::error($msg, 409); // BE-09 insufficient stock = state conflict
                return;
            }
            if (str_starts_with($msg, 'Quotation discount exceeds the goods total')) {
                Response::error($msg, 422);
                return;
            }
            if (preg_match("/^'.*' is (active|inactive|discontinued) and cannot be sold\./", $msg) === 1
                || preg_match('/^Customer ID #\d+ not found\.$/', $msg) === 1) {
                Response::error($msg, 422);
                return;
            }
            error_log('Failed to convert quotation to sale: ' . $msg);
            Response::error('Unable to convert this quotation. Please try again.', 500);
        }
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
     * which was the pre-M-25 behaviour. (Duplicated in
     * SalesController; InvoiceHelper itself is outside this batch.)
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

    /**
     * DELETE /api/quotations/{id}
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
                'SELECT quotation_number, status FROM quotations WHERE id = ? FOR UPDATE'
            );
            $stmt->execute([$id]);
            $quote = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$quote) {
                Database::rollBack();
                Response::error('Quotation not found.', 404);
                return;
            }
            // A converted quotation is the paper trail of a real sale
            // (major 11): it can never be deleted.
            if ($quote['status'] === 'CONVERTED') {
                Database::rollBack();
                Response::error('Converted quotation delete nahi ho sakti; ye sale ka record hai. (A converted quotation cannot be deleted.)', 409);
                return;
            }
            $pdo->prepare("DELETE FROM quotation_items WHERE quotation_id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM quotations WHERE id = ?")->execute([$id]);
            $pdo->prepare(
                'INSERT INTO audit_logs (user_id, action, module, record_id, details, ip_address)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([
                (int)$session['userId'], 'DELETE_QUOTATION', 'Quotations', $id,
                "Deleted quotation {$quote['quotation_number']} (status {$quote['status']})",
                substr($request->getClientIp(), 0, 45),
            ]);
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            error_log('Failed to delete quotation: ' . $e->getMessage());
            Response::error('Unable to delete quotation. Please try again.', 500);
            return;
        }

        Response::success(null, 'Quotation deleted successfully');
    }
}
