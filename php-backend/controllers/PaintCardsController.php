<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Idempotency;
use App\Core\InputValidation;
use App\Core\PhoneNumber;
use App\Core\Policy;
use App\Core\SupplierPaymentException;
use App\Core\SupplierPaymentService;
use App\Core\Request;
use App\Core\Response;
use App\Core\SearchHelper;
use PDO;

/**
 * Paint Card Claims (migration 025).
 *
 * Paint companies hide prize cards (Rs. 100/150/200/500) in paint cans.
 * The painter/customer returns the card, the shop pays cash from the
 * drawer, and the amount becomes a receivable (claim) against the
 * supplier/company until the company pays it back (cash / bank /
 * adjusted in a purchase bill). It is NOT an expense.
 *
 * Drawer rules mirror cash expenses/payments: a cash payout or cash
 * claim receipt needs the signed-in user's own OPEN shift in the
 * branch, and CashDrawerController::drawerCashMetrics counts these
 * rows keyed to that shift, so expected closing cash moves with
 * them. Voiding a return is ADMIN-only and refused once the shift
 * is closed (a closed Z-report is never rewritten) or when the
 * supplier's settlements already cover the money (voiding would
 * make the outstanding claim negative).
 */
class PaintCardsController
{
    /** Own OPEN shift in the branch, locked; null when none. */
    private static function lockOpenShift(PDO $pdo, int $userId, int $branchId): ?int
    {
        $stmt = $pdo->prepare(
            "SELECT id FROM cash_drawer_shifts
             WHERE status = 'OPEN' AND cashier_id = ? AND branch_id = ?
             ORDER BY id DESC LIMIT 1 FOR UPDATE"
        );
        $stmt->execute([$userId, $branchId]);
        $id = $stmt->fetchColumn();
        return $id ? (int)$id : null;
    }

    /** Migration 052 void_shift_id probe. */
    private static function voidShiftColumnExists(PDO $pdo): bool
    {
        try {
            return (bool)$pdo->query(
                "SHOW COLUMNS FROM paint_card_returns LIKE 'void_shift_id'"
            )->fetchColumn();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Strict Y-m-d date or null (no strtotime rollovers). */
    private static function parseDate(mixed $raw): ?string
    {
        if (!is_scalar($raw)) {
            return null;
        }
        $raw = trim((string)$raw);
        $candidate = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
        if ($candidate === false || $candidate->format('Y-m-d') !== $raw) {
            return null;
        }
        return $raw;
    }

    /** Outstanding claim for a supplier inside the caller's branch scope. */
    private static function outstandingClaim(PDO $pdo, int $supplierId, ?int $branchScope): float
    {
        $branchSql = $branchScope !== null ? ' AND branch_id = ?' : '';
        $bindings = $branchScope !== null ? [$supplierId, $branchScope] : [$supplierId];

        $paidStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(card_amount), 0) FROM paint_card_returns
             WHERE supplier_id = ? AND status = 'ACTIVE'" . $branchSql
        );
        $paidStmt->execute($bindings);
        $paidOut = (float)$paidStmt->fetchColumn();

        // BIZ-16: reversed settlements no longer settle the claim.
        $settledStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(amount), 0) FROM paint_card_claim_settlements
             WHERE supplier_id = ? AND status = 'ACTIVE'" . $branchSql
        );
        $settledStmt->execute($bindings);
        $settled = (float)$settledStmt->fetchColumn();

        return round($paidOut - $settled, 2);
    }

    /**
     * GET /api/paint-cards
     * Query: supplier_id, status (ACTIVE|VOID|all), month (YYYY-MM),
     * branch_id (ADMIN only; cashier is pinned to their branch).
     * Returns card returns + recent settlements + per-supplier claim
     * summary + monthly summary + minimal supplier options (id/name/
     * company only: the full suppliers list stays ADMIN-only, but a
     * cashier paying cards needs the company dropdown).
     */
    public function index(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';
        $pdo = Database::getConnection();

        $branchScope = null;
        // B-07: shared strict parser (also rejects huge digit
        // strings that saturated the old (int) cast).
        [$branchOk, $rawBranch] = InputValidation::branchId($request->query('branch_id'), true);
        if (!$branchOk) {
            Response::error('branch_id must be a valid branch id, or all.', 422);
            return;
        }
        if ($rawBranch !== null) {
            if (!$isAdmin && $rawBranch !== (int)$session['branchId']) {
                Response::error('Forbidden: cashiers can only view their own branch.', 403);
                return;
            }
            $branchScope = $rawBranch;
        } elseif (!$isAdmin) {
            if (is_string($request->query('branch_id'))
                && strtolower(trim($request->query('branch_id'))) === 'all') {
                Response::error('Forbidden: cashiers can only view their own branch.', 403);
                return;
            }
            $branchScope = (int)$session['branchId'];
        }

        $supplierId = (int)($request->query('supplier_id', 0));
        $status = strtoupper(trim((string)$request->query('status', 'ACTIVE')));
        if (!in_array($status, ['ACTIVE', 'VOID', 'ALL'], true)) {
            $status = 'ACTIVE';
        }
        $month = trim((string)$request->query('month', date('Y-m')));
        if (preg_match('/^\d{4}-\d{2}$/', $month) !== 1) {
            $month = date('Y-m');
        }
        // FE-01 pagination: limit/offset page the card returns and
        // settlements_limit/settlements_offset page the claim receipts.
        // Defaults (200 / 100, offset 0) preserve the old behaviour for
        // callers that send nothing; `total` / `settlements_total` in
        // the response say how many rows match in all, so the UI can
        // offer Load More instead of silently truncating.
        $limit = max(1, min(500, (int)$request->query('limit', 200)));
        $offset = max(0, (int)$request->query('offset', 0));
        $settlementsLimit = max(1, min(500, (int)$request->query('settlements_limit', 100)));
        $settlementsOffset = max(0, (int)$request->query('settlements_offset', 0));
        $search = trim((string)$request->query('search', ''));

        $where = ' WHERE 1=1';
        $bindings = [];
        if ($branchScope !== null) {
            $where .= ' AND r.branch_id = :branch_scope';
            $bindings[':branch_scope'] = $branchScope;
        }
        if ($supplierId > 0) {
            $where .= ' AND r.supplier_id = :supplier_id';
            $bindings[':supplier_id'] = $supplierId;
        }
        if ($status !== 'ALL') {
            $where .= ' AND r.status = :status COLLATE utf8mb4_unicode_ci';
            $bindings[':status'] = $status;
        }
        if ($search !== '') {
            $where .= ' AND (' . SearchHelper::clause('r.paid_to_name', ':search_1')
                . ' OR ' . SearchHelper::clause('r.paid_to_mobile', ':search_2')
                . ' OR ' . SearchHelper::clause('r.card_number', ':search_3')
                . ' OR ' . SearchHelper::clause('s.company', ':search_4')
                . ' OR ' . SearchHelper::clause('s.name', ':search_5') . ')';
            foreach ([':search_1', ':search_2', ':search_3', ':search_4', ':search_5'] as $k) {
                $bindings[$k] = SearchHelper::contains($search);
            }
        }

        $countStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM paint_card_returns r
             JOIN suppliers s ON s.id = r.supplier_id" . $where
        );
        $countStmt->execute($bindings);
        $total = (int)$countStmt->fetchColumn();

        $stmt = $pdo->prepare(
            "SELECT r.*, s.company AS supplier_company, s.name AS supplier_name,
                    b.name AS branch_name, u.name AS created_by_name
             FROM paint_card_returns r
             JOIN suppliers s ON s.id = r.supplier_id
             LEFT JOIN branches b ON b.id = r.branch_id
             LEFT JOIN users u ON u.id = r.created_by"
            . $where .
            " ORDER BY r.return_date DESC, r.id DESC LIMIT :limit OFFSET :offset"
        );
        foreach ($bindings as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $returns = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($returns as &$r) {
            $r['id'] = (int)$r['id'];
            $r['supplier_id'] = (int)$r['supplier_id'];
            $r['branch_id'] = (int)$r['branch_id'];
            $r['card_amount'] = (float)$r['card_amount'];
        }
        unset($r);

        // Per-supplier claim position (all-time, R-19). The old
        // report ALLOCATED settlements to branches FIFO
        // (oldest-payout branch first): a synthetic branch claim
        // that moved when another branch paid out cards and never
        // matched where claim money was actually received. Branch
        // rows now use the ACTUAL settlement branch, so a branch
        // that received more than it paid out shows a negative
        // branch claim (money received here against another
        // branch's cards) and branch rows still sum to the global
        // claim. The supplier filter applies here and to the
        // monthly summary below, like it does to both lists.
        $claimSupplierSql = $supplierId > 0 ? ' AND r.supplier_id = ?' : '';
        $payoutStmt = $pdo->prepare(
            "SELECT r.supplier_id, r.branch_id, s.company, s.name,
                    COUNT(r.id) AS cards_count,
                    COALESCE(SUM(r.card_amount), 0) AS total_paid_out
             FROM paint_card_returns r
             JOIN suppliers s ON s.id = r.supplier_id
             WHERE r.status = 'ACTIVE'" . $claimSupplierSql . "
             GROUP BY r.supplier_id, r.branch_id, s.company, s.name"
        );
        $payoutStmt->execute($supplierId > 0 ? [$supplierId] : []);
        $settledBySupplierBranch = [];
        $settledStmt = $pdo->prepare(
            "SELECT supplier_id, branch_id, COALESCE(SUM(amount), 0) AS settled
             FROM paint_card_claim_settlements
             WHERE status = 'ACTIVE'"
            . ($supplierId > 0 ? ' AND supplier_id = ?' : '')
            . " GROUP BY supplier_id, branch_id"
        );
        $settledStmt->execute($supplierId > 0 ? [$supplierId] : []);
        foreach ($settledStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $settledBySupplierBranch[(int)$row['supplier_id']][(int)$row['branch_id']]
                = (float)$row['settled'];
        }
        $claims = [];
        $seenClaimKeys = [];
        foreach ($payoutStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $sid = (int)$row['supplier_id'];
            $bid = (int)$row['branch_id'];
            $seenClaimKeys[$sid . ':' . $bid] = true;
            if ($branchScope !== null && $bid !== $branchScope) {
                continue;
            }
            $paidOut = round((float)$row['total_paid_out'], 2);
            $received = round($settledBySupplierBranch[$sid][$bid] ?? 0.0, 2);
            $claims[] = [
                'supplier_id' => $sid,
                'branch_id' => $bid,
                'company' => $row['company'],
                'name' => $row['name'],
                'cards_count' => (int)$row['cards_count'],
                'total_paid_out' => $paidOut,
                'claim_received' => $received,
                'claim_outstanding' => round($paidOut - $received, 2),
            ];
        }
        // Settlement-only branch rows (claim money received in a
        // branch that paid out no cards for this supplier) are
        // real activity and must not vanish from the branch view.
        foreach ($settledBySupplierBranch as $sid => $byBranch) {
            foreach ($byBranch as $bid => $settled) {
                if (isset($seenClaimKeys[$sid . ':' . $bid])
                    || ($branchScope !== null && $bid !== $branchScope)) {
                    continue;
                }
                $nameStmt = $pdo->prepare(
                    'SELECT company, name FROM suppliers WHERE id = ?');
                $nameStmt->execute([$sid]);
                $supplierRow = $nameStmt->fetch(PDO::FETCH_ASSOC) ?: [];
                $received = round((float)$settled, 2);
                $claims[] = [
                    'supplier_id' => $sid,
                    'branch_id' => $bid,
                    'company' => $supplierRow['company'] ?? null,
                    'name' => $supplierRow['name'] ?? null,
                    'cards_count' => 0,
                    'total_paid_out' => 0.0,
                    'claim_received' => $received,
                    'claim_outstanding' => round(-$received, 2),
                ];
            }
        }
        // MariaDB cannot ORDER BY an expression over aggregate aliases,
        // so sort by outstanding claim here instead. When no branch
        // scope is selected the per-branch rows are merged back to
        // one row per supplier for the existing UI.
        if ($branchScope === null) {
            $merged = [];
            foreach ($claims as $c) {
                $sid = $c['supplier_id'];
                if (!isset($merged[$sid])) {
                    $merged[$sid] = $c;
                    $merged[$sid]['branch_id'] = null;
                } else {
                    $merged[$sid]['cards_count'] += $c['cards_count'];
                    $merged[$sid]['total_paid_out'] = round($merged[$sid]['total_paid_out'] + $c['total_paid_out'], 2);
                    $merged[$sid]['claim_received'] = round($merged[$sid]['claim_received'] + $c['claim_received'], 2);
                    $merged[$sid]['claim_outstanding'] = round($merged[$sid]['claim_outstanding'] + $c['claim_outstanding'], 2);
                }
            }
            $claims = array_values($merged);
        }
        usort($claims, static fn($a, $b) => $b['claim_outstanding'] <=> $a['claim_outstanding']);

        // Monthly summary for the requested month, same branch scope.
        $monthBindings = [':month' => $month];
        $monthBranch = '';
        if ($branchScope !== null) {
            $monthBranch = ' AND branch_id = :branch_scope';
            $monthBindings[':branch_scope'] = $branchScope;
        }
        if ($supplierId > 0) {
            $monthBranch .= ' AND supplier_id = :supplier_id';
            $monthBindings[':supplier_id'] = $supplierId;
        }
        $monthReturnsStmt = $pdo->prepare(
            "SELECT COUNT(*) AS cards, COALESCE(SUM(card_amount), 0) AS paid_out
             FROM paint_card_returns
             WHERE status = 'ACTIVE' AND DATE_FORMAT(return_date, '%Y-%m') COLLATE utf8mb4_unicode_ci = :month" . $monthBranch
        );
        $monthReturnsStmt->execute($monthBindings);
        $monthReturns = $monthReturnsStmt->fetch(PDO::FETCH_ASSOC);

        $monthSettledStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(amount), 0) AS received
             FROM paint_card_claim_settlements
             WHERE status = 'ACTIVE'
               AND DATE_FORMAT(settlement_date, '%Y-%m') COLLATE utf8mb4_unicode_ci = :month" . $monthBranch
        );
        $monthSettledStmt->execute($monthBindings);
        $monthReceived = (float)$monthSettledStmt->fetchColumn();

        $totalOutstanding = 0.0;
        foreach ($claims as $c) {
            $totalOutstanding += $c['claim_outstanding'];
        }

        // Recent settlements (same supplier filter when given).
        $settleWhere = ' WHERE 1=1';
        $settleBindings = [];
        if ($branchScope !== null) {
            $settleWhere .= ' AND st.branch_id = :branch_scope';
            $settleBindings[':branch_scope'] = $branchScope;
        }
        if ($supplierId > 0) {
            $settleWhere .= ' AND st.supplier_id = :supplier_id';
            $settleBindings[':supplier_id'] = $supplierId;
        }
        $settleStmt = $pdo->prepare(
            "SELECT st.*, s.company AS supplier_company, s.name AS supplier_name,
                    b.name AS branch_name, u.name AS created_by_name
             FROM paint_card_claim_settlements st
             JOIN suppliers s ON s.id = st.supplier_id
             LEFT JOIN branches b ON b.id = st.branch_id
             LEFT JOIN users u ON u.id = st.created_by"
            . $settleWhere .
            " ORDER BY st.settlement_date DESC, st.id DESC LIMIT :settle_limit OFFSET :settle_offset"
        );
        foreach ($settleBindings as $k => $v) {
            $settleStmt->bindValue($k, $v);
        }
        $settleStmt->bindValue(':settle_limit', $settlementsLimit, PDO::PARAM_INT);
        $settleStmt->bindValue(':settle_offset', $settlementsOffset, PDO::PARAM_INT);
        $settleStmt->execute();

        $settleCountStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM paint_card_claim_settlements st" . $settleWhere
        );
        $settleCountStmt->execute($settleBindings);
        $settlementsTotal = (int)$settleCountStmt->fetchColumn();
        $settlements = $settleStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($settlements as &$st) {
            $st['id'] = (int)$st['id'];
            $st['supplier_id'] = (int)$st['supplier_id'];
            $st['branch_id'] = (int)$st['branch_id'];
            $st['amount'] = (float)$st['amount'];
        }
        unset($st);

        $suppliers = $pdo->query(
            "SELECT id, name, company FROM suppliers
             WHERE status = 'ACTIVE' ORDER BY company ASC, name ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($suppliers as &$s) {
            $s['id'] = (int)$s['id'];
        }
        unset($s);

        Response::success($returns, '', 200, [
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'settlements_total' => $settlementsTotal,
            'claims_by_supplier' => $claims,
            'settlements' => $settlements,
            'suppliers' => $suppliers,
            'summary' => [
                'month' => $month,
                'cards_returned' => (int)$monthReturns['cards'],
                'paid_out' => (float)$monthReturns['paid_out'],
                'claim_received' => $monthReceived,
                'claim_outstanding' => round($totalOutstanding, 2),
                'claim_basis' => 'Branch claim uses the actual settlement branch: payouts in the branch minus claim money received in the branch (negative means claim money was received here against cards paid out in another branch). Branch rows sum to the global claim. Monthly figures and claims honour the branch and supplier filters; status/search apply to the lists only.',
                'summary_filters_applied' => [
                    'branch_id' => $branchScope,
                    'supplier_id' => $supplierId > 0 ? $supplierId : null,
                    'month' => $month,
                ],
            ],
        ]);
    }

    /**
     * POST /api/paint-cards — record a card return + cash payout.
     * Cash always leaves the signed-in user's OPEN shift in the
     * branch today, so return_date must be today (a backdated payout
     * cannot come out of a live drawer). ADMIN may pick the branch,
     * but still needs their own open shift there.
     */
    public function store(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';
        $idempotencyKey = Idempotency::requireKey($request, 'record a paint card return');
        $idempotencyHash = Idempotency::requestHash(
            ['scope' => 'paint_card_return', 'user_id' => (int)$session['userId']],
            $request->body()
        );
        $pdo = Database::getConnection();

        if ($idempotencyKey !== null) {
            $existing = self::findByIdempotencyKey($pdo, 'paint_card_returns', $idempotencyKey);
            if ($existing) {
                Idempotency::assertHashMatches($existing['idempotency_request_hash'] ?? null, $idempotencyHash);
                Response::success(self::returnPayload($existing, true), 'Card return already recorded. Returning the original entry.', 200);
                return;
            }
        }

        $supplierId = (int)$request->body('supplier_id', 0);
        $amount = round((float)$request->body('card_amount', 0), 2);
        $cardNumber = trim((string)$request->body('card_number', '')) ?: null;
        $paidToName = trim((string)$request->body('paid_to_name', ''));
        $paidToMobile = PhoneNumber::normalizePkMobile((string)$request->body('paid_to_mobile', ''));
        $today = date('Y-m-d');
        $returnDate = self::parseDate($request->body('return_date', $today));

        $branchId = (int)$session['branchId'];
        // B-07: strict branch_id ('1abc'/array used to cast to 1).
        [$branchOk, $requestedBranch] = InputValidation::branchId($request->body('branch_id'));
        if (!$branchOk) {
            Response::error('branch_id must be a valid branch number.', 422);
            return;
        }
        if ($requestedBranch !== null && $requestedBranch !== $branchId) {
            if (!$isAdmin) {
                Response::error('Card return branch must be your session branch. Switch branch first.', 422);
                return;
            }
            $branchId = $requestedBranch;
        }

        if ($supplierId <= 0) {
            Response::error('Select the paint company / supplier for this card.', 422);
            return;
        }
        // BIZ-05: company cards only come in Rs. 100/150/200/500, so the
        // preset set is enforced server-side for every role — a
        // cashier (or a tampered request) cannot pay an arbitrary
        // amount out of the drawer. Card number stays optional per
        // the agreed flow (the form collects it only when printed on
        // the card); when given, the duplicate check below stops the
        // same card being paid twice for one company.
        if (!in_array((int)round($amount * 100), [10000, 15000, 20000, 50000], true)) {
            Response::error('Card amount must be Rs. 100, Rs. 150, Rs. 200 or Rs. 500 — company cards only come in these amounts.', 422);
            return;
        }
        if ($paidToName === '') {
            Response::error('Enter the name of the person the card money was paid to.', 422);
            return;
        }
        if ($paidToMobile === null) {
            Response::error('Enter a valid mobile number for the person paid, e.g. 03001234567.', 422);
            return;
        }
        if ($returnDate === null || $returnDate !== $today) {
            Response::error('Card payout is cash from today\'s drawer, so the date must be today.', 422);
            return;
        }
        if ($cardNumber !== null && strlen($cardNumber) > 100) {
            Response::error('Card number is too long.', 422);
            return;
        }

        Database::beginTransaction();
        try {
            $supplierStmt = $pdo->prepare(
                "SELECT id, company, name FROM suppliers WHERE id = ? AND status = 'ACTIVE' LOCK IN SHARE MODE"
            );
            $supplierStmt->execute([$supplierId]);
            $supplier = $supplierStmt->fetch(PDO::FETCH_ASSOC);
            if (!$supplier) {
                Database::rollBack();
                Response::error('Selected paint company / supplier was not found.', 422);
                return;
            }

            if ($cardNumber !== null) {
                $dupStmt = $pdo->prepare(
                    "SELECT id FROM paint_card_returns
                     WHERE supplier_id = ? AND status = 'ACTIVE' AND card_number = ? COLLATE utf8mb4_unicode_ci
                     LIMIT 1 FOR UPDATE"
                );
                $dupStmt->execute([$supplierId, $cardNumber]);
                if ($dupStmt->fetchColumn()) {
                    Database::rollBack();
                    Response::error('This card number is already recorded for this company. The same card cannot be paid twice.', 409);
                    return;
                }
            }

            // M-15 (Abbas decision 2026-12-31): card number stays
            // optional, so a cashier's paint card payouts are capped
            // at Rs. 5,000 per day total (shop-local day, ACTIVE
            // claims only; voided claims free the allowance). The
            // user row lock serializes concurrent claims. ADMIN
            // uncapped. Over-cap: clear error, nothing written.
            if (!$isAdmin) {
                Policy::lockCashierUserRow($pdo, $session);
                if ($idempotencyKey !== null) {
                    $replay = self::findByIdempotencyKey($pdo, 'paint_card_returns', $idempotencyKey);
                    if ($replay) {
                        Database::rollBack();
                        Idempotency::assertHashMatches($replay['idempotency_request_hash'] ?? null, $idempotencyHash);
                        Response::success(self::returnPayload($replay, true), 'Card return already recorded. Returning the original entry.', 200);
                        return;
                    }
                }
                $usedStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(card_amount), 0) FROM paint_card_returns
                     WHERE created_by = ? AND status = 'ACTIVE' AND return_date = ?"
                );
                $usedStmt->execute([(int)$session['userId'], $today]);
                $usedToday = round((float)$usedStmt->fetchColumn(), 2);
                $remaining = round(5000.0 - $usedToday, 2);
                if ($amount > $remaining + 0.005) {
                    Database::rollBack();
                    Response::error(
                        'Cashier paint card ki roz ki had Rs. 5,000 hai. '
                        . 'Aaj Rs. ' . number_format($usedToday, 2) . ' diya ja chuka hai, '
                        . 'sirf Rs. ' . number_format(max(0.0, $remaining), 2) . ' baqi hai. '
                        . 'Is se zyada ke liye ADMIN se kahein. Nothing was paid. '
                        . '(Cashier paint card payouts are capped at Rs. 5,000 per day; Rs. '
                        . number_format(max(0.0, $remaining), 2) . ' remains today. Ask an ADMIN.)',
                        403
                    );
                    return;
                }
            }

            $shiftId = self::lockOpenShift($pdo, (int)$session['userId'], $branchId);
            if ($shiftId === null) {
                Database::rollBack();
                Response::error('No open cash drawer shift found for your branch. Please open a shift before paying card money.', 409);
                return;
            }

            $stmt = $pdo->prepare(
                "INSERT INTO paint_card_returns
                    (supplier_id, branch_id, shift_id, card_amount, card_number,
                     paid_to_name, paid_to_mobile, return_date, created_by,
                     idempotency_key, idempotency_request_hash)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                $supplierId, $branchId, $shiftId, $amount, $cardNumber,
                $paidToName, $paidToMobile, $returnDate, (int)$session['userId'],
                $idempotencyKey, $idempotencyKey !== null ? $idempotencyHash : null,
            ]);
            $id = (int)$pdo->lastInsertId();

            Auth::logAudit(
                (int)$session['userId'],
                'CREATE_PAINT_CARD_RETURN',
                'PaintCards',
                $id,
                "Paid paint card Rs. " . number_format($amount, 2) . " to {$paidToName} ({$paidToMobile}) for {$supplier['company']}"
                    . ($cardNumber !== null ? ", card {$cardNumber}" : '')
                    . ", drawer shift #{$shiftId}",
                $request->getClientIp()
            );

            Database::commit();
        } catch (\PDOException $e) {
            Database::rollBack();
            if ($idempotencyKey !== null
                && ((string)$e->getCode() === '23000' || str_contains($e->getMessage(), '1062'))) {
                $existing = self::findByIdempotencyKey($pdo, 'paint_card_returns', $idempotencyKey);
                if ($existing) {
                    Idempotency::assertHashMatches($existing['idempotency_request_hash'] ?? null, $idempotencyHash);
                    Response::success(self::returnPayload($existing, true), 'Card return already recorded. Returning the original entry.', 200);
                    return;
                }
                Response::error('This card number is already recorded for this company. The same card cannot be paid twice.', 409);
                return;
            }
            throw $e;
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        Response::success([
            'id' => $id,
            'supplier_id' => $supplierId,
            'branch_id' => $branchId,
            'shift_id' => $shiftId,
            'card_amount' => $amount,
            'card_number' => $cardNumber,
            'paid_to_name' => $paidToName,
            'paid_to_mobile' => $paidToMobile,
            'return_date' => $returnDate,
            'status' => 'ACTIVE',
        ], 'Card return recorded. The amount is now claimable from the company.', 201);
    }

    /**
     * POST /api/paint-cards/{id}/void (ADMIN only)
     * Reverses the drawer payout by flipping status to VOID (the
     * drawer metric counts ACTIVE rows only). Refused when the
     * payout shift is already closed, or when settlements against
     * this supplier already cover the money.
     */
    public function voidReturn(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);
        $reason = trim((string)$request->body('reason', '')) ?: null;
        $pdo = Database::getConnection();

        Database::beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT * FROM paint_card_returns WHERE id = ? FOR UPDATE");
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                Database::rollBack();
                Response::error('Card return entry not found.', 404);
                return;
            }
            if ($row['status'] === 'VOID') {
                Database::rollBack();
                Response::error('This card return is already void.', 409);
                return;
            }

            // R-24 correcting entry, as in HawalaController.
            $voidShiftId = null;
            if (!empty($row['shift_id'])) {
                $shiftStmt = $pdo->prepare(
                    "SELECT status FROM cash_drawer_shifts WHERE id = ? FOR UPDATE"
                );
                $shiftStmt->execute([(int)$row['shift_id']]);
                if ($shiftStmt->fetchColumn() === 'OPEN') {
                    $voidShiftId = (int)$row['shift_id'];
                } elseif (!self::voidShiftColumnExists($pdo)) {
                    Database::rollBack();
                    Response::error('This card was paid from a closed drawer shift; its Z-report cannot be rewritten. Run migration 052, then void again: the void will record a correcting cash-in entry in your current open shift.', 409);
                    return;
                } else {
                    $voidShiftId = self::lockOpenShift(
                        $pdo, (int)$session['userId'], (int)$row['branch_id']);
                    if ($voidShiftId === null) {
                        Database::rollBack();
                        Response::error('This card was paid from a closed drawer shift. Open your drawer shift in that branch first: voiding will record the correcting cash-in entry there and leave the closed Z-report unchanged.', 409);
                        return;
                    }
                }
            }

            // Settlements are supplier-level: voiding must not push
            // the outstanding claim below zero.
            $outstanding = self::outstandingClaim($pdo, (int)$row['supplier_id'], null);
            if (round($outstanding - (float)$row['card_amount'], 2) < 0) {
                Database::rollBack();
                Response::error('This card cannot be voided because claim money has already been received against this company. Settle the difference with the company instead.', 409);
                return;
            }

            if (self::voidShiftColumnExists($pdo)) {
                $pdo->prepare(
                    "UPDATE paint_card_returns
                     SET status = 'VOID', void_reason = ?, voided_by = ?,
                         voided_at = NOW(), void_shift_id = ?
                     WHERE id = ?"
                )->execute([$reason, (int)$session['userId'], $voidShiftId, $id]);
            } else {
                $pdo->prepare(
                    "UPDATE paint_card_returns
                     SET status = 'VOID', void_reason = ?, voided_by = ?, voided_at = NOW()
                     WHERE id = ?"
                )->execute([$reason, (int)$session['userId'], $id]);
            }

            Auth::logAudit(
                (int)$session['userId'],
                'VOID_PAINT_CARD_RETURN',
                'PaintCards',
                $id,
                "Voided paint card return #{$id} (Rs. " . number_format((float)$row['card_amount'], 2) . ")"
                    . ($reason !== null ? ": {$reason}" : ''),
                $request->getClientIp()
            );

            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        Response::success(
            ['id' => $id, 'status' => 'VOID',
             'void_shift_id' => $voidShiftId ?? null,
             'correcting_entry' => ($voidShiftId ?? null) !== null
                 && !empty($row['shift_id'])
                 && $voidShiftId !== (int)$row['shift_id']],
            'Card return voided. Drawer cash and company claim are reversed.'
        );
    }

    /**
     * POST /api/paint-cards/settlements — claim money received back
     * from the supplier. Cash goes into the signed-in user's OPEN
     * shift today; Bank / Adjusted in Purchase Bill never touch the
     * drawer (ADMIN may backdate those, cashier today only). The
     * supplier row is locked so concurrent settlements cannot claim
     * more than the outstanding amount.
     */
    public function storeSettlement(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';
        $idempotencyKey = Idempotency::requireKey($request, 'record a paint card settlement');
        $idempotencyHash = Idempotency::requestHash(
            ['scope' => 'paint_card_settlement', 'user_id' => (int)$session['userId']],
            $request->body()
        );
        $pdo = Database::getConnection();

        if ($idempotencyKey !== null) {
            $existing = self::findByIdempotencyKey($pdo, 'paint_card_claim_settlements', $idempotencyKey);
            if ($existing) {
                Idempotency::assertHashMatches($existing['idempotency_request_hash'] ?? null, $idempotencyHash);
                Response::success(self::settlementPayload($existing, true), 'Claim receipt already recorded. Returning the original entry.', 200);
                return;
            }
        }

        $supplierId = (int)$request->body('supplier_id', 0);
        $amount = round((float)$request->body('amount', 0), 2);
        $methodRaw = strtolower(trim((string)$request->body('method', 'Cash')));
        $methods = [
            'cash' => 'Cash',
            'bank' => 'Bank',
            'bank transfer' => 'Bank',
            'adjusted in purchase bill' => 'Adjusted in Purchase Bill',
            'adjusted' => 'Adjusted in Purchase Bill',
            'purchase bill' => 'Adjusted in Purchase Bill',
        ];
        $method = $methods[$methodRaw] ?? null;
        $note = trim((string)$request->body('note', '')) ?: null;
        // BIZ-15: an 'Adjusted in Purchase Bill' settlement must
        // name the bill it was adjusted against, or the claim and
        // the supplier payable can never be reconciled. Accept a
        // purchase_id (validated against this supplier below) or a
        // free-text bill_reference; stored in the note.
        $billReference = trim((string)$request->body('bill_reference', ''));
        $billPurchaseId = (int)$request->body('purchase_id', 0);
        $today = date('Y-m-d');
        $settlementDate = self::parseDate($request->body('settlement_date', $today));

        $branchId = (int)$session['branchId'];
        // B-07: strict branch_id ('1abc'/array used to cast to 1).
        [$branchOk, $requestedBranch] = InputValidation::branchId($request->body('branch_id'));
        if (!$branchOk) {
            Response::error('branch_id must be a valid branch number.', 422);
            return;
        }
        if ($requestedBranch !== null && $requestedBranch !== $branchId) {
            if (!$isAdmin) {
                Response::error('Claim receipt branch must be your session branch. Switch branch first.', 422);
                return;
            }
            $branchId = $requestedBranch;
        }

        if ($supplierId <= 0) {
            Response::error('Select the paint company / supplier the claim was received from.', 422);
            return;
        }
        if ($amount <= 0) {
            Response::error('Enter the claim amount received.', 422);
            return;
        }
        if ($method === null) {
            Response::error('Method must be Cash, Bank, or Adjusted in Purchase Bill.', 422);
            return;
        }
        // R-08: Bank / Adjusted settlements move no drawer cash a
        // cashier can verify, and Adjusted also reduces the
        // supplier payable — ADMIN-only. A cashier records only
        // Cash claim money received into their open shift.
        if (!$isAdmin && $method !== 'Cash') {
            Response::error('Bank aur Adjusted in Purchase Bill settlement sirf ADMIN record kar sakta hai. Cashier sirf Cash claim receipt apni open shift mein record karega. (Bank and Adjusted in Purchase Bill claim settlements are ADMIN-only; a cashier can only record Cash received into the open drawer shift.)', 403);
            return;
        }
        if ($method === 'Adjusted in Purchase Bill'
            && $billReference === '' && $billPurchaseId <= 0) {
            Response::error('Adjusted in Purchase Bill settlement needs the bill reference (purchase bill number) it was adjusted against.', 422);
            return;
        }
        if ($settlementDate === null || $settlementDate > $today) {
            Response::error('Settlement date must be a valid date and cannot be in the future.', 422);
            return;
        }
        if ($method === 'Cash' && $settlementDate !== $today) {
            Response::error('Cash claim money goes into today\'s drawer, so the date must be today.', 422);
            return;
        }
        if (!$isAdmin && $settlementDate !== $today) {
            Response::error('Cashiers can only record claim receipts dated today. Ask an ADMIN for a backdated entry.', 422);
            return;
        }

        Database::beginTransaction();
        try {
            // Lock the supplier row: serializes settlements (and the
            // outstanding check) per company.
            $supplierStmt = $pdo->prepare(
                "SELECT id, company, name FROM suppliers WHERE id = ? AND status = 'ACTIVE' FOR UPDATE"
            );
            $supplierStmt->execute([$supplierId]);
            $supplier = $supplierStmt->fetch(PDO::FETCH_ASSOC);
            if (!$supplier) {
                Database::rollBack();
                Response::error('Selected paint company / supplier was not found.', 422);
                return;
            }

            if ($method === 'Adjusted in Purchase Bill' && $billPurchaseId > 0) {
                $billStmt = $pdo->prepare(
                    "SELECT purchase_number FROM purchases
                     WHERE id = ? AND supplier_id = ? LOCK IN SHARE MODE"
                );
                $billStmt->execute([$billPurchaseId, $supplierId]);
                $billNumber = $billStmt->fetchColumn();
                if ($billNumber === false) {
                    Database::rollBack();
                    Response::error('The referenced purchase bill does not belong to this supplier.', 422);
                    return;
                }
                $billReference = (string)$billNumber;
            }
            if ($method === 'Adjusted in Purchase Bill' && $billReference !== '') {
                $note = trim('Bill ref: ' . $billReference
                    . ($note !== null ? ' — ' . $note : ''));
                $note = substr($note, 0, 255);
            }

            $outstanding = self::outstandingClaim($pdo, $supplierId, null);
            if ($amount > $outstanding) {
                Database::rollBack();
                Response::error(
                    'Claim received (Rs. ' . number_format($amount, 2) . ') is more than the outstanding claim from this company (Rs. '
                    . number_format($outstanding, 2) . '). Check the amount.',
                    422
                );
                return;
            }

            $shiftId = null;
            if ($method === 'Cash') {
                $shiftId = self::lockOpenShift($pdo, (int)$session['userId'], $branchId);
                if ($shiftId === null) {
                    Database::rollBack();
                    Response::error('No open cash drawer shift found for your branch. Please open a shift before recording a cash claim receipt.', 409);
                    return;
                }
            }

            $stmt = $pdo->prepare(
                "INSERT INTO paint_card_claim_settlements
                    (supplier_id, branch_id, shift_id, amount, method,
                     settlement_date, note, created_by,
                     idempotency_key, idempotency_request_hash)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                $supplierId, $branchId, $shiftId, $amount, $method,
                $settlementDate, $note, (int)$session['userId'],
                $idempotencyKey, $idempotencyKey !== null ? $idempotencyHash : null,
            ]);
            $id = (int)$pdo->lastInsertId();

            // M-15: 'Adjusted in Purchase Bill' must reduce the
            // supplier payable, not only the claim receivable.
            // Post the supplier allocation in the same transaction
            // (FIFO to open bills/opening payables, excess advance).
            $adjustment = null;
            if ($method === 'Adjusted in Purchase Bill') {
                $adjustment = SupplierPaymentService::recordPaintAdjustment(
                    $pdo, $supplierId, $branchId,
                    $billPurchaseId > 0 ? $billPurchaseId : null,
                    (int)round($amount * 100), $id,
                    $billReference !== '' ? $billReference : null,
                    (int)$session['userId'], $request->getClientIp()
                );
            }

            Auth::logAudit(
                (int)$session['userId'],
                'CREATE_PAINT_CARD_SETTLEMENT',
                'PaintCards',
                $id,
                "Received paint card claim Rs. " . number_format($amount, 2) . " from {$supplier['company']} via {$method}"
                    . ($shiftId !== null ? ", drawer shift #{$shiftId}" : ''),
                $request->getClientIp()
            );

            Database::commit();
        } catch (\PDOException $e) {
            Database::rollBack();
            if ($idempotencyKey !== null
                && ((string)$e->getCode() === '23000' || str_contains($e->getMessage(), '1062'))) {
                $existing = self::findByIdempotencyKey($pdo, 'paint_card_claim_settlements', $idempotencyKey);
                if ($existing) {
                    Idempotency::assertHashMatches($existing['idempotency_request_hash'] ?? null, $idempotencyHash);
                    Response::success(self::settlementPayload($existing, true), 'Claim receipt already recorded. Returning the original entry.', 200);
                    return;
                }
            }
            throw $e;
        } catch (SupplierPaymentException $e) {
            Database::rollBack();
            Response::error($e->getMessage(), $e->status());
            return;
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        Response::success([
            'id' => $id,
            'supplier_id' => $supplierId,
            'branch_id' => $branchId,
            'shift_id' => $shiftId,
            'amount' => $amount,
            'method' => $method,
            'settlement_date' => $settlementDate,
            'claim_outstanding' => round($outstanding - $amount, 2),
            'supplier_payable_reduced' => $adjustment['allocated_amount'] ?? null,
            'supplier_advance' => $adjustment['advance_amount'] ?? null,
            'supplier_payable_balance' => $adjustment['new_balance'] ?? null,
        ], 'Claim receipt recorded.', 201);
    }

    /**
     * POST /api/paint-cards/settlements/{id}/reverse (ADMIN only,
     * BIZ-16). A wrong claim receipt used to be permanent. The row
     * flips to REVERSED with reason/audit and stops settling the
     * claim. Cash: if the receiving shift is still OPEN,
     * reversal_shift_id is that same shift so DrawerCashHelper
     * nets the cash-in to zero there (R-02; leaving it NULL kept
     * counting the reversed cash-in). If it is closed, the cash
     * is handed back from the ADMIN's current OPEN shift in the
     * branch (reversal_shift_id) so the closed Z-report never
     * changes. Bank / Adjusted settlements never touched the
     * drawer (reversal_shift_id NULL).
     */
    public function reverseSettlement(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);
        $reason = trim((string)$request->body('reason', ''));
        if ($reason === '') {
            Response::error('A reason is required to reverse a claim settlement.', 422);
            return;
        }
        $pdo = Database::getConnection();
        Database::beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "SELECT * FROM paint_card_claim_settlements WHERE id = ? FOR UPDATE"
            );
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                Database::rollBack();
                Response::error('Claim settlement entry not found.', 404);
                return;
            }
            if (($row['status'] ?? 'ACTIVE') === 'REVERSED') {
                Database::rollBack();
                Response::error('This claim settlement is already reversed.', 409);
                return;
            }
            $reversalShiftId = null;
            if ($row['method'] === 'Cash' && !empty($row['shift_id'])) {
                $shiftStmt = $pdo->prepare(
                    "SELECT status FROM cash_drawer_shifts WHERE id = ? FOR UPDATE"
                );
                $shiftStmt->execute([(int)$row['shift_id']]);
                if ($shiftStmt->fetchColumn() === 'OPEN') {
                    // R-02: same-shift reversal nets in the
                    // original shift (mirrors the customer/supplier
                    // reversal_shift_id convention DrawerCashHelper
                    // counts). NULL here left the cash-in counted.
                    $reversalShiftId = (int)$row['shift_id'];
                } else {
                    $reversalShiftId = self::lockOpenShift(
                        $pdo, (int)$session['userId'], (int)$row['branch_id']);
                    if ($reversalShiftId === null) {
                        Database::rollBack();
                        Response::error('This cash was received in a closed shift. Open your drawer shift in that branch first so the reversal cash-out is recorded there.', 409);
                        return;
                    }
                }
            }
            // M-15: reversing an Adjusted settlement also reopens
            // the supplier payable it reduced (same transaction).
            if ($row['method'] === 'Adjusted in Purchase Bill') {
                SupplierPaymentService::reversePaintAdjustment(
                    $pdo, (int)$row['supplier_id'], $id,
                    substr($reason, 0, 255), (int)$session['userId'],
                    $request->getClientIp()
                );
            }
            $pdo->prepare(
                "UPDATE paint_card_claim_settlements
                 SET status = 'REVERSED', reversal_reason = ?,
                     reversed_by = ?, reversed_at = NOW(),
                     reversal_shift_id = ?
                 WHERE id = ?"
            )->execute([
                substr($reason, 0, 255), (int)$session['userId'],
                $reversalShiftId, $id,
            ]);
            Auth::logAudit(
                (int)$session['userId'],
                'REVERSE_PAINT_CARD_SETTLEMENT',
                'PaintCards',
                $id,
                "Reversed paint card claim settlement #{$id} (Rs. "
                    . number_format((float)$row['amount'], 2)
                    . " via {$row['method']}): {$reason}"
                    . ($reversalShiftId === null ? ''
                        : (!empty($row['shift_id']) && $reversalShiftId === (int)$row['shift_id']
                            ? ", drawer cash netted in original open shift #{$reversalShiftId}"
                            : ", cash out of drawer shift #{$reversalShiftId}")),
                $request->getClientIp()
            );
            Database::commit();
        } catch (SupplierPaymentException $e) {
            Database::rollBack();
            Response::error($e->getMessage(), $e->status());
            return;
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }
        Response::success(
            ['id' => $id, 'status' => 'REVERSED'],
            'Claim settlement reversed. The amount is claimable from the company again.'
        );
    }

    private static function findByIdempotencyKey(PDO $pdo, string $table, string $key): ?array
    {
        $stmt = $pdo->prepare("SELECT * FROM {$table} WHERE idempotency_key = ? COLLATE utf8mb4_unicode_ci LIMIT 1");
        $stmt->execute([$key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private static function returnPayload(array $row, bool $replay): array
    {
        return [
            'id' => (int)$row['id'],
            'supplier_id' => (int)$row['supplier_id'],
            'branch_id' => (int)$row['branch_id'],
            'shift_id' => $row['shift_id'] !== null ? (int)$row['shift_id'] : null,
            'card_amount' => (float)$row['card_amount'],
            'card_number' => $row['card_number'],
            'paid_to_name' => $row['paid_to_name'],
            'paid_to_mobile' => $row['paid_to_mobile'],
            'return_date' => $row['return_date'],
            'status' => $row['status'],
            'idempotent_replay' => $replay,
        ];
    }

    private static function settlementPayload(array $row, bool $replay): array
    {
        return [
            'id' => (int)$row['id'],
            'supplier_id' => (int)$row['supplier_id'],
            'branch_id' => (int)$row['branch_id'],
            'shift_id' => $row['shift_id'] !== null ? (int)$row['shift_id'] : null,
            'amount' => (float)$row['amount'],
            'method' => $row['method'],
            'settlement_date' => $row['settlement_date'],
            'status' => $row['status'] ?? 'ACTIVE',
            'reversal_reason' => $row['reversal_reason'] ?? null,
            'reversed_at' => $row['reversed_at'] ?? null,
            'idempotent_replay' => $replay,
        ];
    }
}
