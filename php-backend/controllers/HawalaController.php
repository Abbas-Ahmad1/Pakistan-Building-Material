<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\CnicCrypto;
use App\Core\Database;
use App\Core\Idempotency;
use App\Core\InputValidation;
use App\Core\PhoneNumber;
use App\Core\Request;
use App\Core\Response;
use App\Core\SearchHelper;
use PDO;

/**
 * Hawala Hundi (migration 027).
 *
 * A person in Saudi Arabia sends money through the hawala operator
 * (the client); the shop pays that person's receiver/family here out
 * of shop cash. The client later settles with the shop, or keeps
 * advance money with the shop to pay people from. It is neither a
 * sale nor an expense: payouts create a receivable from the client
 * until advance/settlement money covers them.
 *
 * Client balance = advance + settlement - ACTIVE payments.
 * Positive = client money still with the shop; negative = shop
 * receivable from the client.
 *
 * Drawer rules mirror paint card claims: a cash payout or cash
 * client-money receipt needs the signed-in user's own OPEN shift in
 * the branch, and DrawerCashHelper counts these rows keyed to that
 * shift. Voiding a cash payment is ADMIN-only and refused once the
 * shift is closed.
 *
 * Orders (migration 028): an order lists several receivers (name,
 * mobile, address, amount), each PENDING until ticked. Ticking a
 * CASH order pays that receiver from the open shift (PAID +
 * paid_at/paid_by/shift); unticking is ADMIN-only while that shift
 * is still OPEN. A non-cash order (migration 046: BANK /
 * JAZZCASH / EASYPAISA) is paid outside the drawer: ticking needs
 * NO open shift, records shift_id NULL, and must never cut drawer
 * cash, the dashboard Today's Sales cash cut or the daily report's
 * hawala_cash_out / net cash movement (R-01). Unticking a non-cash
 * receiver is ADMIN-only but has no shift restriction. Summary
 * total_paid_out includes PAID order receivers, so the client
 * balance/receivable covers both direct payments and orders.
 *
 * Receiver CNIC proof (migration 029): a tick alone is no proof the
 * receiver got the cash, so paying requires the receiver CNIC
 * (13 digits, #####-#######-#). It may be recorded at order
 * creation or entered at payment; unticking keeps it. ADMIN sees
 * the full number, cashiers see it masked.
 *
 * CNIC encryption at rest (SEC-03, migration 031): when
 * CNIC_ENCRYPTION_KEY is set, new CNIC writes are stored as
 * AES-256-GCM ciphertext (App\Core\CnicCrypto) with a keyed HMAC
 * in receiver_cnic_hash for exact lookup; legacy plaintext rows
 * stay readable and masking is unchanged. With no key set,
 * behaviour is exactly as before (plaintext), and migration status
 * warns about it in production -- the demo must not break.
 */
class HawalaController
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

    /**
     * H-02: serialize every hawala money write (payouts and client
     * funds) on one named lock so a cashier balance check can never
     * race a concurrent payout/fund entry. Freed at request end,
     * after commit/rollback (same pattern as InvoiceHelper).
     */
    private static function lockClientBalance(PDO $pdo): void
    {
        $lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 10)');
        $lockStmt->execute(['hawala_client_balance']);
        if ((int)$lockStmt->fetchColumn() !== 1) {
            throw new \RuntimeException('Wadi-AL-Maidan Group balance is busy with another entry. Please retry.');
        }
    }

    /**
     * Global single-client balance, exactly as index() computes it:
     * ACTIVE client funds (advance + settlement) minus ACTIVE direct
     * payments minus PAID receivers on ACTIVE orders. Positive =
     * client money still with the shop.
     */
    private static function globalClientBalance(PDO $pdo): float
    {
        $funds = (float)$pdo->query(
            "SELECT COALESCE(SUM(amount), 0) FROM hawala_client_funds WHERE status = 'ACTIVE'"
        )->fetchColumn();
        $paidOut = (float)$pdo->query(
            "SELECT COALESCE(SUM(amount), 0) FROM hawala_payments WHERE status = 'ACTIVE'"
        )->fetchColumn();
        if (self::ordersTablesExist($pdo)) {
            $paidOut += (float)$pdo->query(
                "SELECT COALESCE(SUM(r.amount), 0)
                 FROM hawala_order_receivers r
                 INNER JOIN hawala_orders o ON o.id = r.order_id AND o.status = 'ACTIVE'
                 WHERE r.status = 'PAID'"
            )->fetchColumn();
        }
        return round($funds - $paidOut, 2);
    }

    /**
     * H-02 (owner decision 2026-12-31): a cashier may pay out only
     * up to the client's available balance; above that an ADMIN
     * must pay. Returns the visible error message, or null when the
     * payout may proceed. ADMIN is unrestricted.
     */
    private static function cashierPayoutBlocker(PDO $pdo, bool $isAdmin, float $amount): ?string
    {
        if ($isAdmin) {
            return null;
        }
        $available = max(0.0, self::globalClientBalance($pdo));
        if ($amount <= $available + 0.004) {
            return null;
        }
        return 'This payout of Rs. ' . number_format($amount, 2)
            . ' is more than the client balance available (Rs. '
            . number_format($available, 2) . '). A cashier can pay only up to the client balance; '
            . 'ask an ADMIN to make this payment, or record the client advance/settlement first. '
            . 'Nothing was paid.';
    }

    /** Strict Y-m-d date or null (no strtotime rollovers). */
    /** Migration 052 probes (unpay events / void_shift_id). */
    private static function unpayEventsExist(PDO $pdo): bool
    {
        try {
            return (bool)$pdo->query(
                "SHOW TABLES LIKE 'hawala_receiver_unpay_events'"
            )->fetchColumn();
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function voidShiftColumnExists(PDO $pdo, string $table): bool
    {
        return self::hawalaColumnExists($pdo, $table, 'void_shift_id');
    }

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

    /** Branch for a write: session branch; ADMIN may pick another. */
    private static function writeBranch(Request $request, array $session, bool $isAdmin): ?int
    {
        $branchId = (int)$session['branchId'];
        // B-07: strict branch_id ('1abc'/array used to cast to 1,
        // letting a tampered body pick branch 1); invalid is null
        // like a cashier mismatch, which callers already 422.
        [$branchOk, $requested] = InputValidation::branchId($request->body('branch_id'));
        if (!$branchOk) {
            return null;
        }
        if ($requested !== null && $requested !== $branchId) {
            if (!$isAdmin) {
                return null;
            }
            $branchId = $requested;
        }
        return $branchId;
    }

    /**
     * Normalize a CNIC to #####-#######-# or null when invalid.
     * Empty input also returns null; callers that allow an optional
     * CNIC check emptiness first.
     */
    private static function normalizeCnic(mixed $raw): ?string
    {
        if (!is_scalar($raw)) {
            return null;
        }
        $digits = preg_replace('/[\s\-]+/', '', trim((string)$raw));
        if ($digits === null || preg_match('/^\d{13}$/', $digits) !== 1) {
            return null;
        }
        return substr($digits, 0, 5) . '-' . substr($digits, 5, 7) . '-' . substr($digits, 12, 1);
    }

    /**
     * Full CNIC for ADMIN, masked (35202-*******-1) for cashiers.
     * Takes the STORED value: encrypted rows (SEC-03) are decrypted
     * first, legacy plaintext passes through. An encrypted row that
     * cannot be read (key missing/wrong) shows the masked
     * placeholder to everyone -- never the ciphertext.
     */
    private static function cnicForRole(?string $storedCnic, bool $isAdmin): ?string
    {
        if ($storedCnic === null || $storedCnic === '') {
            return null;
        }
        try {
            $cnic = CnicCrypto::decryptFromStorage($storedCnic);
        } catch (\RuntimeException $e) {
            return '*****-*******-*';
        }
        if ($cnic === null || $cnic === '') {
            return null;
        }
        if ($isAdmin) {
            return $cnic;
        }
        $digits = preg_replace('/\D+/', '', $cnic) ?? '';
        if (strlen($digits) !== 13) {
            return '*****-*******-*';
        }
        return substr($digits, 0, 5) . '-*******-' . substr($digits, 12, 1);
    }

    /** Whether a hawala table has a column (migration probe, cached). */
    private static function hawalaColumnExists(PDO $pdo, string $table, string $column): bool
    {
        static $cache = [];
        $key = $table . '.' . $column;
        if (!isset($cache[$key])) {
            // Internal literals only; never request input.
            if (preg_match('/^[a-z_]+$/', $table) !== 1
                || preg_match('/^[a-z_]+$/', $column) !== 1) {
                $cache[$key] = false;
            } else {
                try {
                    $cache[$key] = (bool)$pdo->query(
                        "SHOW COLUMNS FROM {$table} LIKE '{$column}'"
                    )->fetchColumn();
                } catch (\Throwable $e) {
                    $cache[$key] = false;
                }
            }
        }
        return $cache[$key];
    }

    /** Whether migration 029 has run on this database. */
    private static function cnicColumnExists(PDO $pdo): bool
    {
        return self::hawalaColumnExists($pdo, 'hawala_order_receivers', 'receiver_cnic');
    }

    /** Whether migration 030 has run on this database. */
    private static function paymentCnicColumnExists(PDO $pdo): bool
    {
        return self::hawalaColumnExists($pdo, 'hawala_payments', 'receiver_cnic');
    }

    /** Whether migration 031 has run for order receivers. */
    private static function cnicHashColumnExists(PDO $pdo): bool
    {
        return self::hawalaColumnExists($pdo, 'hawala_order_receivers', 'receiver_cnic_hash');
    }

    /** Whether migration 031 has run for direct payments. */
    private static function paymentCnicHashColumnExists(PDO $pdo): bool
    {
        return self::hawalaColumnExists($pdo, 'hawala_payments', 'receiver_cnic_hash');
    }

    /**
     * Why a CNIC write must be refused right now, as
     * [message, HTTP status], or null when it may proceed.
     * No key configured = refused (fail-closed, M-05b) unless the
     * operator explicitly set ALLOW_PLAINTEXT_CNIC=1 (local/demo).
     * Key configured but invalid, or valid but migration 031 has
     * not widened the column/added the hash: refuse, rather than
     * silently storing plaintext (or truncating ciphertext into
     * VARCHAR(15)) on a server the operator believes encrypts.
     *
     * @return ?array{0: string, 1: int}
     */
    private static function cnicWriteBlocker(bool $hashColumnExists): ?array
    {
        if (!CnicCrypto::keyConfigured()) {
            if (CnicCrypto::plaintextAllowed()) {
                return null;
            }
            return [
                'CNIC_ENCRYPTION_KEY is not set on this server, so this CNIC '
                . 'cannot be stored safely and nothing was recorded. Ask the '
                . 'ADMIN to set the key in php-backend/.env first '
                . '(local/demo only: ALLOW_PLAINTEXT_CNIC=1 explicitly opts out).',
                503,
            ];
        }
        if (!CnicCrypto::encryptionEnabled()) {
            return [
                'CNIC_ENCRYPTION_KEY is set on this server but is not a valid '
                . '32-byte key (64 hex characters or base64), so the CNIC cannot '
                . 'be stored safely. Fix the key in php-backend/.env first; '
                . 'nothing was recorded.',
                503,
            ];
        }
        if (!$hashColumnExists) {
            return [
                'CNIC encryption is configured but migration 031 has not run '
                . 'on this server yet. Please run migration 031 first; '
                . 'nothing was recorded.',
                409,
            ];
        }
        return null;
    }

    /**
     * GET /api/hawala
     * Query: status (ACTIVE|VOID|ALL), month (YYYY-MM),
     * branch_id (ADMIN only; cashier is pinned to their branch).
     * Returns payments + recent client funds + summary calculations.
     */
    public function index(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';
        $pdo = Database::getConnection();

        // R-15: branch_id is validated, never cast ('2abc' used to
        // scope to branch 2, 'abc' to branch 0 with empty lists).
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

        $status = strtoupper(trim((string)$request->query('status', 'ACTIVE')));
        if (!in_array($status, ['ACTIVE', 'VOID', 'ALL'], true)) {
            $status = 'ACTIVE';
        }
        $month = trim((string)$request->query('month', date('Y-m')));
        if (preg_match('/^\d{4}-\d{2}$/', $month) !== 1) {
            $month = date('Y-m');
        }
        // Date-range filter (Abbas 2026-12-31): optional
        // date_from/date_to (Y-m-d, inclusive). Lists and activity
        // summary cards respect it; the global client balance /
        // receivable always stays all-time and labelled global.
        $dateFromRaw = trim((string)$request->query('date_from', ''));
        $dateToRaw = trim((string)$request->query('date_to', ''));
        $dateFrom = $dateFromRaw === '' ? null : self::parseDate($dateFromRaw);
        $dateTo = $dateToRaw === '' ? null : self::parseDate($dateToRaw);
        if (($dateFromRaw !== '' && $dateFrom === null)
            || ($dateToRaw !== '' && $dateTo === null)) {
            Response::error('Date filter must use valid dates (YYYY-MM-DD).', 422);
            return;
        }
        if ($dateFrom !== null && $dateTo !== null && $dateFrom > $dateTo) {
            Response::error('Date filter start date must be on or before the end date.', 422);
            return;
        }
        $hasRange = $dateFrom !== null || $dateTo !== null;
        // SQL fragments per date column; bindings added per query.
        $rangeSql = static function (string $column, string $suffix = '') use ($dateFrom, $dateTo): string {
            $sql = '';
            if ($dateFrom !== null) {
                $sql .= " AND {$column} >= :date_from{$suffix}";
            }
            if ($dateTo !== null) {
                // paid_at is DATETIME: compare by calendar date.
                $sql .= str_contains($column, 'paid_at')
                    ? " AND DATE({$column}) <= :date_to{$suffix}"
                    : " AND {$column} <= :date_to{$suffix}";
            }
            return $sql;
        };
        $rangeBindingsFor = static function (string $suffix) use ($dateFrom, $dateTo): array {
            $b = [];
            if ($dateFrom !== null) {
                $b[":date_from{$suffix}"] = $dateFrom;
            }
            if ($dateTo !== null) {
                $b[":date_to{$suffix}"] = $dateTo;
            }
            return $b;
        };
        $rangeBindings = [];
        if ($dateFrom !== null) {
            $rangeBindings[':date_from'] = $dateFrom;
        }
        if ($dateTo !== null) {
            $rangeBindings[':date_to'] = $dateTo;
        }
        // FE-01 pagination: limit/offset page the direct payments,
        // orders_limit/orders_offset page the orders (so a pending
        // order older than the newest page stays reachable), and
        // funds_limit/funds_offset page the client funds. Defaults
        // (200 / 100 / 100, offset 0) preserve the old behaviour;
        // total / orders_total / funds_total report full match counts.
        // `search` matches sender/receiver name or receiver mobile on
        // payments and orders — never CNIC (masked data must not be
        // searchable, or the match itself would leak it).
        $limit = max(1, min(500, (int)$request->query('limit', 200)));
        $offset = max(0, (int)$request->query('offset', 0));
        $ordersLimit = max(1, min(500, (int)$request->query('orders_limit', 100)));
        $ordersOffset = max(0, (int)$request->query('orders_offset', 0));
        $fundsLimit = max(1, min(500, (int)$request->query('funds_limit', 100)));
        $fundsOffset = max(0, (int)$request->query('funds_offset', 0));
        $search = trim((string)$request->query('search', ''));

        $where = ' WHERE 1=1';
        $bindings = [];
        if ($branchScope !== null) {
            $where .= ' AND p.branch_id = :branch_scope';
            $bindings[':branch_scope'] = $branchScope;
        }
        if ($status !== 'ALL') {
            $where .= ' AND p.status = :status COLLATE utf8mb4_unicode_ci';
            $bindings[':status'] = $status;
        }
        $where .= $rangeSql('p.payment_date');
        $bindings = array_merge($bindings, $rangeBindings);
        if ($search !== '') {
            $where .= ' AND (' . SearchHelper::clause('p.sender_name', ':search_1')
                . ' OR ' . SearchHelper::clause('p.receiver_name', ':search_2')
                . ' OR ' . SearchHelper::clause('p.receiver_mobile', ':search_3') . ')';
            foreach ([':search_1', ':search_2', ':search_3'] as $k) {
                $bindings[$k] = SearchHelper::contains($search);
            }
        }

        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM hawala_payments p" . $where);
        $countStmt->execute($bindings);
        $total = (int)$countStmt->fetchColumn();

        $stmt = $pdo->prepare(
            "SELECT p.*, b.name AS branch_name, u.name AS created_by_name
             FROM hawala_payments p
             LEFT JOIN branches b ON b.id = p.branch_id
             LEFT JOIN users u ON u.id = p.created_by"
            . $where .
            " ORDER BY p.payment_date DESC, p.id DESC LIMIT :limit OFFSET :offset"
        );
        foreach ($bindings as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $payments = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($payments as &$p) {
            $p['id'] = (int)$p['id'];
            $p['branch_id'] = (int)$p['branch_id'];
            $p['amount'] = (float)$p['amount'];
            $p['receiver_cnic'] = self::cnicForRole($p['receiver_cnic'] ?? null, $isAdmin);
            // Lookup hash is server-side only (also stripped
            // centrally in Response); never send it to any role.
            unset($p['receiver_cnic_hash']);
        }
        unset($p);

        // Summary (all-time, same branch scope).
        $scopeSql = $branchScope !== null ? ' AND branch_id = :branch_scope' : '';
        $scopeBindings = $branchScope !== null ? [':branch_scope' => $branchScope] : [];

        $paidStmt = $pdo->prepare(
            "SELECT COUNT(*) AS payments_count, COALESCE(SUM(amount), 0) AS total_paid_out
             FROM hawala_payments WHERE status = 'ACTIVE'" . $scopeSql . $rangeSql('payment_date')
        );
        $paidStmt->execute(array_merge($scopeBindings, $rangeBindings));
        $paid = $paidStmt->fetch(PDO::FETCH_ASSOC);
        $directPaidOut = (float)$paid['total_paid_out'];

        // Order receivers (migration 028): PAID rows are cash already
        // handed over, so they count in total_paid_out exactly like
        // direct payments; PENDING rows are still to pay. Guarded so
        // the page keeps working until migration 028 runs.
        $ordersExist = self::ordersTablesExist($pdo);
        $orderPaidOut = 0.0;
        $orderPaidCount = 0;
        $pendingReceiversAmount = 0.0;
        $pendingReceiversCount = 0;
        $totalOrdered = 0.0;
        $totalOrdersCount = 0;
        if ($ordersExist) {
            $recvScopeSql = $branchScope !== null ? ' AND r.branch_id = :branch_scope' : '';
            // PAID receivers count in the range they were paid;
            // PENDING receivers count with their order's date.
            $recvRangeSql = $hasRange
                ? " AND ((r.status = 'PAID'" . $rangeSql('r.paid_at', '_paid') . ")"
                    . " OR (r.status = 'PENDING'" . $rangeSql('o.order_date', '_ord') . "))"
                : '';
            $recvStmt = $pdo->prepare(
                "SELECT r.status, COUNT(*) AS cnt, COALESCE(SUM(r.amount), 0) AS total
                 FROM hawala_order_receivers r
                 INNER JOIN hawala_orders o ON o.id = r.order_id AND o.status = 'ACTIVE'
                 WHERE r.status IN ('PAID', 'PENDING')" . $recvScopeSql . $recvRangeSql . "
                 GROUP BY r.status"
            );
            $recvStmt->execute(array_merge(
                $scopeBindings,
                $rangeBindingsFor('_paid'),
                $rangeBindingsFor('_ord')
            ));
            foreach ($recvStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if ($row['status'] === 'PAID') {
                    $orderPaidOut = (float)$row['total'];
                    $orderPaidCount = (int)$row['cnt'];
                } elseif ($row['status'] === 'PENDING') {
                    $pendingReceiversAmount = (float)$row['total'];
                    $pendingReceiversCount = (int)$row['cnt'];
                }
            }

            $orderedStmt = $pdo->prepare(
                "SELECT COUNT(*) AS orders_count, COALESCE(SUM(total_amount), 0) AS orders_amount
                 FROM hawala_orders
                 WHERE status = 'ACTIVE'" . $scopeSql . $rangeSql('order_date')
            );
            $orderedStmt->execute(array_merge($scopeBindings, $rangeBindings));
            $ordered = $orderedStmt->fetch(PDO::FETCH_ASSOC);
            $totalOrdersCount = (int)$ordered['orders_count'];
            $totalOrdered = (float)$ordered['orders_amount'];
        }
        // R-05: untick legs. The original payout stays in its
        // paid period and the untick subtracts in its own period,
        // so neither period restates when an untick happens later.
        $unpayOriginalInRange = 0.0;
        $unpayReversalInRange = 0.0;
        if ($ordersExist && self::unpayEventsExist($pdo)) {
            $evScope = $branchScope !== null ? ' AND branch_id = :branch_scope' : '';
            $evBindings = $scopeBindings;
            $origRange = '';
            $unpaidRange = '';
            if ($dateFrom !== null) {
                $origRange .= ' AND DATE(original_paid_at) >= :ev_from';
                $unpaidRange .= ' AND DATE(unpaid_at) >= :ev_from2';
                $evBindings[':ev_from'] = $dateFrom;
                $evBindings[':ev_from2'] = $dateFrom;
            }
            if ($dateTo !== null) {
                $origRange .= ' AND DATE(original_paid_at) <= :ev_to';
                $unpaidRange .= ' AND DATE(unpaid_at) <= :ev_to2';
                $evBindings[':ev_to'] = $dateTo;
                $evBindings[':ev_to2'] = $dateTo;
            }
            $evStmt = $pdo->prepare(
                "SELECT
                    COALESCE(SUM(CASE WHEN 1=1{$origRange} THEN amount ELSE 0 END), 0) AS orig_total,
                    COALESCE(SUM(CASE WHEN 1=1{$unpaidRange} THEN amount ELSE 0 END), 0) AS unpaid_total
                 FROM hawala_receiver_unpay_events WHERE 1=1" . $evScope
            );
            // CASE placeholders above are only present when the
            // matching binding exists; drop unused bindings.
            $used = [];
            foreach ($evBindings as $k => $v) {
                if (str_contains($origRange . $unpaidRange, $k) || $k === ':branch_scope') {
                    $used[$k] = $v;
                }
            }
            $evStmt->execute($used);
            $evRow = $evStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $unpayOriginalInRange = (float)($evRow['orig_total'] ?? 0);
            $unpayReversalInRange = (float)($evRow['unpaid_total'] ?? 0);
            $orderPaidOut = round(
                $orderPaidOut + $unpayOriginalInRange - $unpayReversalInRange, 2);
        }
        $totalPaidOut = round($directPaidOut + $orderPaidOut, 2);

        // R-15 reconciliation memos: the lists honour the status
        // filter (VOID rows visible) while summary cards are
        // ACTIVE activity; these figures let the two be tied out
        // instead of looking contradictory.
        $voidDirectInRange = 0.0;
        $voidStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(amount), 0) FROM hawala_payments
             WHERE status = 'VOID'" . $scopeSql . $rangeSql('payment_date')
        );
        $voidStmt->execute(array_merge($scopeBindings, $rangeBindings));
        $voidDirectInRange = (float)$voidStmt->fetchColumn();
        $reversedFundsInRange = 0.0;
        $revFundStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(amount), 0) FROM hawala_client_funds
             WHERE status = 'REVERSED'" . $scopeSql . $rangeSql('fund_date')
        );
        $revFundStmt->execute(array_merge($scopeBindings, $rangeBindings));
        $reversedFundsInRange = (float)$revFundStmt->fetchColumn();

        // BIZ-16: reversed client funds no longer count.
        $fundStmt = $pdo->prepare(
            "SELECT type, COALESCE(SUM(amount), 0) AS total
             FROM hawala_client_funds WHERE status = 'ACTIVE'" . $scopeSql . $rangeSql('fund_date') . " GROUP BY type"
        );
        $fundStmt->execute(array_merge($scopeBindings, $rangeBindings));
        $totalAdvance = 0.0;
        $totalSettlement = 0.0;
        foreach ($fundStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($row['type'] === 'ADVANCE') {
                $totalAdvance = (float)$row['total'];
            } elseif ($row['type'] === 'SETTLEMENT') {
                $totalSettlement = (float)$row['total'];
            }
        }

        $monthBindings = array_merge([':month' => $month], $scopeBindings);
        $monthStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(amount), 0) FROM hawala_payments
             WHERE status = 'ACTIVE'
               AND DATE_FORMAT(payment_date, '%Y-%m') COLLATE utf8mb4_unicode_ci = :month" . $scopeSql
        );
        $monthStmt->execute($monthBindings);
        $monthPaid = (float)$monthStmt->fetchColumn();
        if ($ordersExist) {
            $recvMonthScopeSql = $branchScope !== null ? ' AND r.branch_id = :branch_scope' : '';
            $recvMonthStmt = $pdo->prepare(
                "SELECT COALESCE(SUM(r.amount), 0) FROM hawala_order_receivers r
                 INNER JOIN hawala_orders o ON o.id = r.order_id AND o.status = 'ACTIVE'
                 WHERE r.status = 'PAID'
                   AND DATE_FORMAT(r.paid_at, '%Y-%m') COLLATE utf8mb4_unicode_ci = :month" . $recvMonthScopeSql
            );
            $recvMonthStmt->execute($monthBindings);
            $monthPaid += (float)$recvMonthStmt->fetchColumn();
            if (self::unpayEventsExist($pdo)) {
                $evMonthStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(CASE
                                WHEN DATE_FORMAT(original_paid_at, '%Y-%m') COLLATE utf8mb4_unicode_ci = :month THEN amount ELSE 0 END), 0)
                          - COALESCE(SUM(CASE
                                WHEN DATE_FORMAT(unpaid_at, '%Y-%m') COLLATE utf8mb4_unicode_ci = :month2 THEN amount ELSE 0 END), 0)
                     FROM hawala_receiver_unpay_events WHERE 1=1"
                    . ($branchScope !== null ? ' AND branch_id = :branch_scope' : '')
                );
                $evMonthStmt->execute(array_merge(
                    $monthBindings, [':month2' => $month]));
                $monthPaid += (float)$evMonthStmt->fetchColumn();
            }
        }

        // Branch activity balance is all-time even when a date
        // range filters the cards, so it never reads as a range net.
        if ($hasRange) {
            $allPaidStmt = $pdo->prepare(
                "SELECT COALESCE(SUM(amount), 0) FROM hawala_payments
                 WHERE status = 'ACTIVE'" . $scopeSql
            );
            $allPaidStmt->execute($scopeBindings);
            $allPaidOut = (float)$allPaidStmt->fetchColumn();
            if ($ordersExist) {
                $allRecvStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(r.amount), 0)
                     FROM hawala_order_receivers r
                     INNER JOIN hawala_orders o ON o.id = r.order_id AND o.status = 'ACTIVE'
                     WHERE r.status = 'PAID'"
                    . ($branchScope !== null ? ' AND r.branch_id = :branch_scope' : '')
                );
                $allRecvStmt->execute($scopeBindings);
                $allPaidOut += (float)$allRecvStmt->fetchColumn();
            }
            $allFundStmt = $pdo->prepare(
                "SELECT COALESCE(SUM(amount), 0) FROM hawala_client_funds
                 WHERE status = 'ACTIVE'" . $scopeSql
            );
            $allFundStmt->execute($scopeBindings);
            $allAdvanceSettlement = (float)$allFundStmt->fetchColumn();
            $clientBalance = round($allAdvanceSettlement - $allPaidOut, 2);
        } else {
            $clientBalance = round($totalAdvance + $totalSettlement - $totalPaidOut, 2);
            $allPaidOut = $totalPaidOut;
            $allAdvanceSettlement = $totalAdvance + $totalSettlement;
        }

        // Recent client funds, same branch scope.
        $fundWhere = ' WHERE 1=1';
        $fundBindings = [];
        if ($branchScope !== null) {
            $fundWhere .= ' AND f.branch_id = :branch_scope';
            $fundBindings[':branch_scope'] = $branchScope;
        }
        $fundWhere .= $rangeSql('f.fund_date');
        $fundBindings = array_merge($fundBindings, $rangeBindings);
        $fundsStmt = $pdo->prepare(
            "SELECT f.*, b.name AS branch_name, u.name AS created_by_name
             FROM hawala_client_funds f
             LEFT JOIN branches b ON b.id = f.branch_id
             LEFT JOIN users u ON u.id = f.created_by"
            . $fundWhere .
            " ORDER BY f.fund_date DESC, f.id DESC LIMIT :funds_limit OFFSET :funds_offset"
        );
        foreach ($fundBindings as $k => $v) {
            $fundsStmt->bindValue($k, $v);
        }
        $fundsStmt->bindValue(':funds_limit', $fundsLimit, PDO::PARAM_INT);
        $fundsStmt->bindValue(':funds_offset', $fundsOffset, PDO::PARAM_INT);
        $fundsStmt->execute();

        $fundsCountStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM hawala_client_funds f" . $fundWhere
        );
        $fundsCountStmt->execute($fundBindings);
        $fundsTotal = (int)$fundsCountStmt->fetchColumn();
        $funds = $fundsStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($funds as &$f) {
            $f['id'] = (int)$f['id'];
            $f['branch_id'] = (int)$f['branch_id'];
            $f['amount'] = (float)$f['amount'];
        }
        unset($f);

        // Orders with their receiver checklist, newest first, same
        // branch scope and status filter as payments.
        $orders = [];
        $ordersTotal = 0;
        if ($ordersExist) {
            $orderWhere = ' WHERE 1=1';
            $orderBindings = [];
            if ($branchScope !== null) {
                $orderWhere .= ' AND o.branch_id = :branch_scope';
                $orderBindings[':branch_scope'] = $branchScope;
            }
            if ($status !== 'ALL') {
                $orderWhere .= ' AND o.status = :status COLLATE utf8mb4_unicode_ci';
                $orderBindings[':status'] = $status;
            }
            // R-15: an order whose receiver was PAID in the range
            // counts in the summary paid figure, so it must also
            // appear in the list even when order_date is outside
            // the range (and vice versa for pending by order_date).
            if ($hasRange) {
                $orderWhere .= ' AND (1=1' . $rangeSql('o.order_date')
                    . ' OR EXISTS (SELECT 1 FROM hawala_order_receivers pr'
                    . ' WHERE pr.order_id = o.id AND pr.status = \'PAID\''
                    . $rangeSql('pr.paid_at', '_listpaid') . '))';
                $orderBindings = array_merge(
                    $orderBindings, $rangeBindings, $rangeBindingsFor('_listpaid'));
            }
            if ($search !== '') {
                $orderWhere .= ' AND (' . SearchHelper::clause('o.sender_name', ':osearch_1')
                    . ' OR EXISTS (SELECT 1 FROM hawala_order_receivers sr'
                    . ' WHERE sr.order_id = o.id AND ('
                    . SearchHelper::clause('sr.receiver_name', ':osearch_2')
                    . ' OR ' . SearchHelper::clause('sr.receiver_mobile', ':osearch_3')
                    . ')))';
                foreach ([':osearch_1', ':osearch_2', ':osearch_3'] as $k) {
                    $orderBindings[$k] = SearchHelper::contains($search);
                }
            }

            $ordersCountStmt = $pdo->prepare(
                "SELECT COUNT(*) FROM hawala_orders o" . $orderWhere
            );
            $ordersCountStmt->execute($orderBindings);
            $ordersTotal = (int)$ordersCountStmt->fetchColumn();
            $ordersStmt = $pdo->prepare(
                "SELECT o.*, b.name AS branch_name, u.name AS created_by_name
                 FROM hawala_orders o
                 LEFT JOIN branches b ON b.id = o.branch_id
                 LEFT JOIN users u ON u.id = o.created_by"
                . $orderWhere .
                " ORDER BY o.order_date DESC, o.id DESC LIMIT :orders_limit OFFSET :orders_offset"
            );
            foreach ($orderBindings as $k => $v) {
                $ordersStmt->bindValue($k, $v);
            }
            $ordersStmt->bindValue(':orders_limit', $ordersLimit, PDO::PARAM_INT);
            $ordersStmt->bindValue(':orders_offset', $ordersOffset, PDO::PARAM_INT);
            $ordersStmt->execute();
            $orderRows = $ordersStmt->fetchAll(PDO::FETCH_ASSOC);

            if ($orderRows) {
                $orderIds = array_map(static fn($o) => (int)$o['id'], $orderRows);
                $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
                $recvStmt = $pdo->prepare(
                    "SELECT r.*, u.name AS paid_by_name
                     FROM hawala_order_receivers r
                     LEFT JOIN users u ON u.id = r.paid_by
                     WHERE r.order_id IN ({$placeholders})
                     ORDER BY r.order_id ASC, r.id ASC"
                );
                $recvStmt->execute($orderIds);
                $receiversByOrder = [];
                foreach ($recvStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $receiversByOrder[(int)$r['order_id']][] = self::receiverPayload($r, $isAdmin);
                }
                foreach ($orderRows as $o) {
                    $orders[] = self::orderPayload($o, $receiversByOrder[(int)$o['id']] ?? [], $isAdmin);
                }
            }
        }

        // BIZ-17: there is ONE hawala client (no client identity in
        // the schema — adding client IDs is an owner decision, not
        // built here), so the client balance is GLOBAL across
        // branches. The branch-scoped figures above are branch
        // ACTIVITY only; presenting them as "the client balance"
        // for one branch was misleading when funds were received in
        // another branch. Always return the true global balance
        // alongside, clearly labelled.
        $globalPaidOut = (float)$pdo->query(
            "SELECT COALESCE(SUM(amount), 0) FROM hawala_payments WHERE status = 'ACTIVE'"
        )->fetchColumn();
        if ($ordersExist) {
            $globalPaidOut += (float)$pdo->query(
                "SELECT COALESCE(SUM(r.amount), 0)
                 FROM hawala_order_receivers r
                 INNER JOIN hawala_orders o ON o.id = r.order_id AND o.status = 'ACTIVE'
                 WHERE r.status = 'PAID'"
            )->fetchColumn();
        }
        $globalFunds = (float)$pdo->query(
            "SELECT COALESCE(SUM(amount), 0) FROM hawala_client_funds WHERE status = 'ACTIVE'"
        )->fetchColumn();
        $globalClientBalance = round($globalFunds - $globalPaidOut, 2);

        Response::success($payments, '', 200, [
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'orders_total' => $ordersTotal,
            'funds_total' => $fundsTotal,
            'funds' => $funds,
            'orders' => $orders,
            // SEC-03: ADMIN-only nudge when CNICs are being stored
            // in plaintext (or the key is invalid); cashiers and the
            // public endpoints never see key configuration state.
            'cnic_encryption_warning' => $isAdmin
                ? CnicCrypto::configurationWarning()
                : null,
            'summary' => [
                'month' => $month,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'range_paid_out' => round($totalPaidOut, 2),
                'total_paid_out' => round($totalPaidOut, 2),
                'direct_paid_out' => round($directPaidOut, 2),
                'order_paid_out' => round($orderPaidOut, 2),
                'total_advance' => round($totalAdvance, 2),
                'total_settlement' => round($totalSettlement, 2),
                'total_received_from_client' => round($totalAdvance + $totalSettlement, 2),
                // Branch-scoped activity balance (kept for the
                // existing UI) + the true single-client GLOBAL
                // balance, which is the figure that matters (BIZ-17).
                // M-16: the global figures are ADMIN-only. A cashier
                // gets only available_to_pay (the H-02 payout ceiling
                // they need for the pay decision), never other
                // branches' breakdown or the receivable position.
                'client_balance' => $clientBalance,
                'branch_activity_balance' => $clientBalance,
                'global_client_balance' => $isAdmin ? $globalClientBalance : null,
                'global_pending_receivable' => $isAdmin ? round(max(0, -$globalClientBalance), 2) : null,
                'available_to_pay' => round(max(0.0, $globalClientBalance), 2),
                'client_balance_scope' => $isAdmin ? 'GLOBAL_SINGLE_CLIENT' : 'AVAILABLE_TO_PAY_ONLY',
                'client_balance_note' => $isAdmin
                    ? 'One Wadi-AL-Maidan Group client for the whole shop: the client balance is global across all branches. Branch figures show that branch activity only.'
                    : 'Available to pay is the client balance you may pay out from. Above it, an ADMIN must pay.',
                'pending_receivable' => round(max(0, $allPaidOut - $allAdvanceSettlement), 2),
                'payments_count' => (int)$paid['payments_count'],
                'order_receivers_paid_count' => $orderPaidCount,
                'total_orders_count' => $totalOrdersCount,
                'total_orders_amount' => round($totalOrdered, 2),
                'total_ordered' => round($totalOrdered, 2),
                'pending_receivers_amount' => round($pendingReceiversAmount, 2),
                'pending_receivers_count' => $pendingReceiversCount,
                'month_paid_out' => round($monthPaid, 2),
                // R-15 basis labels: exactly what each card counts,
                // so list-vs-summary differences are explainable.
                'summary_basis' => 'ACTIVE_ACTIVITY_EVENT_DATED',
                'summary_basis_note' => 'Summary cards count ACTIVE activity in the date range (direct payments by payment_date, order receivers by paid_at with untick legs on original/unpaid dates, pending receivers and orders by order_date, client funds by fund_date). The status/search filters apply to the lists only; void_direct_paid_out_in_range and reversed_client_funds_in_range reconcile the VOID/REVERSED rows the lists can show. month_paid_out is the named month regardless of the date range. Client balance is all-time global.',
                'list_status_filter' => $status,
                'list_search_applied_to_summary' => false,
                'void_direct_paid_out_in_range' => round($voidDirectInRange, 2),
                'reversed_client_funds_in_range' => round($reversedFundsInRange, 2),
                'unpay_original_in_range' => round($unpayOriginalInRange, 2),
                'unpay_reversal_in_range' => round($unpayReversalInRange, 2),
            ],
        ]);
    }

    /**
     * POST /api/hawala/payments — pay a receiver from shop cash.
     * Cash always leaves the signed-in user's OPEN shift in the
     * branch today, so payment_date must be today.
     */
    public function storePayment(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';
        $idempotencyKey = Idempotency::requireKey($request, 'record a Wadi-AL-Maidan Group payment');
        $idempotencyHash = Idempotency::requestHash(
            ['scope' => 'hawala_payment', 'user_id' => (int)$session['userId']],
            $request->body()
        );
        $pdo = Database::getConnection();

        if ($idempotencyKey !== null) {
            $existing = self::findByIdempotencyKey($pdo, 'hawala_payments', $idempotencyKey);
            if ($existing) {
                Idempotency::assertHashMatches($existing['idempotency_request_hash'] ?? null, $idempotencyHash);
                Response::success(self::paymentPayload($existing, true, $isAdmin), 'Wadi-AL-Maidan Group payment already recorded. Returning the original entry.', 200);
                return;
            }
        }

        $senderName = trim((string)$request->body('sender_name', ''));
        $receiverName = trim((string)$request->body('receiver_name', ''));
        $receiverMobile = PhoneNumber::normalizePkMobile((string)$request->body('receiver_mobile', ''));
        $rawCnic = $request->body('receiver_cnic', $request->body('cnic'));
        $receiverCnic = ($rawCnic === null || trim((string)$rawCnic) === '')
            ? null
            : self::normalizeCnic($rawCnic);
        $cnicProvided = $rawCnic !== null && trim((string)$rawCnic) !== '';
        $amount = round((float)$request->body('amount', 0), 2);
        $note = trim((string)$request->body('note', '')) ?: null;
        $today = date('Y-m-d');
        $paymentDate = self::parseDate($request->body('payment_date', $today));
        $branchId = self::writeBranch($request, $session, $isAdmin);

        if ($branchId === null) {
            Response::error('Wadi-AL-Maidan Group payment branch must be your session branch. Switch branch first.', 422);
            return;
        }
        if ($senderName === '') {
            Response::error('Enter the sender name (the person who sent money from Saudi Arabia).', 422);
            return;
        }
        if ($receiverName === '') {
            Response::error('Enter the receiver name (the person being paid here).', 422);
            return;
        }
        if ($receiverMobile === null) {
            Response::error('Enter a valid receiver mobile number, e.g. 03001234567.', 422);
            return;
        }
        if ($cnicProvided && $receiverCnic === null) {
            Response::error('Receiver CNIC must be 13 digits, e.g. 35202-1234567-1, or leave it empty.', 422);
            return;
        }
        if ($receiverCnic !== null && !self::paymentCnicColumnExists($pdo)) {
            Response::error('Wadi-AL-Maidan Group payment CNIC is not set up on this server yet. Please run migration 030 first.', 409);
            return;
        }
        if ($receiverCnic !== null) {
            $blocker = self::cnicWriteBlocker(self::paymentCnicHashColumnExists($pdo));
            if ($blocker !== null) {
                Response::error($blocker[0], $blocker[1]);
                return;
            }
        }
        // SEC-03: ciphertext + lookup hash when a key is configured,
        // plaintext + null hash when it is not (legacy behaviour).
        $storedCnic = CnicCrypto::encryptForStorage($receiverCnic);
        $cnicHash = CnicCrypto::lookupHash($receiverCnic);
        if ($amount <= 0) {
            Response::error('Enter the amount paid to the receiver.', 422);
            return;
        }
        if ($paymentDate === null || $paymentDate !== $today) {
            Response::error('Wadi-AL-Maidan Group payout is cash from today\'s drawer, so the date must be today.', 422);
            return;
        }

        Database::beginTransaction();
        try {
            self::lockClientBalance($pdo);
            $blocker = self::cashierPayoutBlocker($pdo, $isAdmin, $amount);
            if ($blocker !== null) {
                Database::rollBack();
                Response::error($blocker, 403);
                return;
            }
            $shiftId = self::lockOpenShift($pdo, (int)$session['userId'], $branchId);
            if ($shiftId === null) {
                Database::rollBack();
                Response::error('No open cash drawer shift found for your branch. Please open a shift before paying Wadi-AL-Maidan Group money.', 409);
                return;
            }

            if (self::paymentCnicColumnExists($pdo)
                && self::paymentCnicHashColumnExists($pdo)) {
                $stmt = $pdo->prepare(
                    "INSERT INTO hawala_payments
                        (branch_id, shift_id, sender_name, receiver_name, receiver_mobile,
                         receiver_cnic, receiver_cnic_hash, amount, payment_date, note,
                         created_by, idempotency_key, idempotency_request_hash)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt->execute([
                    $branchId, $shiftId, $senderName, $receiverName, $receiverMobile,
                    $storedCnic, $cnicHash, $amount, $paymentDate, $note,
                    (int)$session['userId'],
                    $idempotencyKey, $idempotencyKey !== null ? $idempotencyHash : null,
                ]);
            } elseif (self::paymentCnicColumnExists($pdo)) {
                $stmt = $pdo->prepare(
                    "INSERT INTO hawala_payments
                        (branch_id, shift_id, sender_name, receiver_name, receiver_mobile,
                         receiver_cnic, amount, payment_date, note, created_by,
                         idempotency_key, idempotency_request_hash)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt->execute([
                    $branchId, $shiftId, $senderName, $receiverName, $receiverMobile,
                    $storedCnic, $amount, $paymentDate, $note, (int)$session['userId'],
                    $idempotencyKey, $idempotencyKey !== null ? $idempotencyHash : null,
                ]);
            } else {
                $stmt = $pdo->prepare(
                    "INSERT INTO hawala_payments
                        (branch_id, shift_id, sender_name, receiver_name, receiver_mobile,
                         amount, payment_date, note, created_by,
                         idempotency_key, idempotency_request_hash)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt->execute([
                    $branchId, $shiftId, $senderName, $receiverName, $receiverMobile,
                    $amount, $paymentDate, $note, (int)$session['userId'],
                    $idempotencyKey, $idempotencyKey !== null ? $idempotencyHash : null,
                ]);
            }
            $id = (int)$pdo->lastInsertId();

            Auth::logAudit(
                (int)$session['userId'],
                'CREATE_HAWALA_PAYMENT',
                'Wadi-AL-Maidan Group',
                $id,
                "Paid Wadi-AL-Maidan Group Rs. " . number_format($amount, 2) . " to {$receiverName} ({$receiverMobile}" . ($receiverCnic !== null ? ", CNIC " . self::cnicForRole($receiverCnic, false) : "") . "), sent by {$senderName}, drawer shift #{$shiftId}",
                $request->getClientIp()
            );

            Database::commit();
        } catch (\PDOException $e) {
            Database::rollBack();
            if ($idempotencyKey !== null
                && ((string)$e->getCode() === '23000' || str_contains($e->getMessage(), '1062'))) {
                $existing = self::findByIdempotencyKey($pdo, 'hawala_payments', $idempotencyKey);
                if ($existing) {
                    Idempotency::assertHashMatches($existing['idempotency_request_hash'] ?? null, $idempotencyHash);
                    Response::success(self::paymentPayload($existing, true, $isAdmin), 'Wadi-AL-Maidan Group payment already recorded. Returning the original entry.', 200);
                    return;
                }
            }
            throw $e;
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        Response::success([
            'id' => $id,
            'branch_id' => $branchId,
            'shift_id' => $shiftId,
            'sender_name' => $senderName,
            'receiver_name' => $receiverName,
            'receiver_mobile' => $receiverMobile,
            'receiver_cnic' => self::cnicForRole($receiverCnic, $isAdmin),
            'amount' => $amount,
            'payment_date' => $paymentDate,
            'status' => 'ACTIVE',
        ], 'Wadi-AL-Maidan Group payment recorded. The amount is now receivable from the client until settled.', 201);
    }

    /**
     * POST /api/hawala/funds — client money received.
     * ADVANCE = kept with the shop in advance; SETTLEMENT = sent
     * after payments. Cash goes into the signed-in user's OPEN
     * shift today; Bank never touches the drawer (ADMIN may
     * backdate Bank, cashier today only).
     */
    public function storeFund(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';
        $idempotencyKey = Idempotency::requireKey($request, 'record Wadi-AL-Maidan Group client funds');
        $idempotencyHash = Idempotency::requestHash(
            ['scope' => 'hawala_fund', 'user_id' => (int)$session['userId']],
            $request->body()
        );
        $pdo = Database::getConnection();

        if ($idempotencyKey !== null) {
            $existing = self::findByIdempotencyKey($pdo, 'hawala_client_funds', $idempotencyKey);
            if ($existing) {
                Idempotency::assertHashMatches($existing['idempotency_request_hash'] ?? null, $idempotencyHash);
                Response::success(self::fundPayload($existing, true), 'Client money already recorded. Returning the original entry.', 200);
                return;
            }
        }

        $type = strtoupper(trim((string)$request->body('type', '')));
        $amount = round((float)$request->body('amount', 0), 2);
        $methodRaw = strtolower(trim((string)$request->body('method', 'Cash')));
        $methods = [
            'cash' => 'Cash',
            'bank' => 'Bank',
            'bank transfer' => 'Bank',
        ];
        $method = $methods[$methodRaw] ?? null;
        $note = trim((string)$request->body('note', '')) ?: null;
        $today = date('Y-m-d');
        $fundDate = self::parseDate($request->body('fund_date', $today));
        $branchId = self::writeBranch($request, $session, $isAdmin);

        if ($branchId === null) {
            Response::error('Client money branch must be your session branch. Switch branch first.', 422);
            return;
        }
        if (!in_array($type, ['ADVANCE', 'SETTLEMENT'], true)) {
            Response::error('Select whether this is Advance money or a Settlement from the client.', 422);
            return;
        }
        if ($amount <= 0) {
            Response::error('Enter the amount received from the client.', 422);
            return;
        }
        if ($method === null) {
            Response::error('Method must be Cash or Bank.', 422);
            return;
        }
        // H-02: a fake Bank settlement erases a receivable without
        // any drawer cash moving, so Bank client money is ADMIN-only.
        // Cashiers record Cash into their own open shift, where the
        // drawer count reconciles it.
        if (!$isAdmin && $method === 'Bank') {
            Response::error('Bank client money can only be recorded by an ADMIN. Record Cash in your open shift, or ask an ADMIN to record this bank entry. Nothing was recorded.', 403);
            return;
        }
        if ($fundDate === null || $fundDate > $today) {
            Response::error('Date must be a valid date and cannot be in the future.', 422);
            return;
        }
        if ($method === 'Cash' && $fundDate !== $today) {
            Response::error('Cash client money goes into today\'s drawer, so the date must be today.', 422);
            return;
        }
        if (!$isAdmin && $fundDate !== $today) {
            Response::error('Cashiers can only record client money dated today. Ask an ADMIN for a backdated entry.', 422);
            return;
        }

        Database::beginTransaction();
        try {
            self::lockClientBalance($pdo);
            $shiftId = null;
            if ($method === 'Cash') {
                $shiftId = self::lockOpenShift($pdo, (int)$session['userId'], $branchId);
                if ($shiftId === null) {
                    Database::rollBack();
                    Response::error('No open cash drawer shift found for your branch. Please open a shift before recording cash client money.', 409);
                    return;
                }
            }

            $stmt = $pdo->prepare(
                "INSERT INTO hawala_client_funds
                    (branch_id, shift_id, type, amount, method, fund_date, note,
                     created_by, idempotency_key, idempotency_request_hash)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                $branchId, $shiftId, $type, $amount, $method, $fundDate, $note,
                (int)$session['userId'],
                $idempotencyKey, $idempotencyKey !== null ? $idempotencyHash : null,
            ]);
            $id = (int)$pdo->lastInsertId();

            Auth::logAudit(
                (int)$session['userId'],
                'CREATE_HAWALA_FUND',
                'Wadi-AL-Maidan Group',
                $id,
                "Received Wadi-AL-Maidan Group client {$type} Rs. " . number_format($amount, 2) . " via {$method}"
                    . ($shiftId !== null ? ", drawer shift #{$shiftId}" : ''),
                $request->getClientIp()
            );

            Database::commit();
        } catch (\PDOException $e) {
            Database::rollBack();
            if ($idempotencyKey !== null
                && ((string)$e->getCode() === '23000' || str_contains($e->getMessage(), '1062'))) {
                $existing = self::findByIdempotencyKey($pdo, 'hawala_client_funds', $idempotencyKey);
                if ($existing) {
                    Idempotency::assertHashMatches($existing['idempotency_request_hash'] ?? null, $idempotencyHash);
                    Response::success(self::fundPayload($existing, true), 'Client money already recorded. Returning the original entry.', 200);
                    return;
                }
            }
            throw $e;
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        Response::success([
            'id' => $id,
            'branch_id' => $branchId,
            'shift_id' => $shiftId,
            'type' => $type,
            'amount' => $amount,
            'method' => $method,
            'fund_date' => $fundDate,
        ], $type === 'ADVANCE' ? 'Advance money recorded.' : 'Settlement recorded.', 201);
    }

    /**
     * POST /api/hawala/payments/{id}/void (ADMIN only)
     * Reverses the drawer payout by flipping status to VOID (the
     * drawer metric counts ACTIVE rows only). Refused when the
     * payout shift is already closed.
     */
    public function voidPayment(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);
        $reason = trim((string)$request->body('reason', '')) ?: null;
        $pdo = Database::getConnection();

        Database::beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT * FROM hawala_payments WHERE id = ? FOR UPDATE");
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                Database::rollBack();
                Response::error('Wadi-AL-Maidan Group payment entry not found.', 404);
                return;
            }
            if ($row['status'] === 'VOID') {
                Database::rollBack();
                Response::error('This Wadi-AL-Maidan Group payment is already void.', 409);
                return;
            }

            // R-24: voiding after the payout shift closed is a
            // correcting entry: the closed Z keeps the cash-out,
            // the cash back in is recorded in the ADMIN's current
            // OPEN shift (void_shift_id, migration 052). Voiding
            // while open nets in the original shift.
            $voidShiftId = null;
            if (!empty($row['shift_id'])) {
                $shiftStmt = $pdo->prepare(
                    "SELECT status FROM cash_drawer_shifts WHERE id = ? FOR UPDATE"
                );
                $shiftStmt->execute([(int)$row['shift_id']]);
                if ($shiftStmt->fetchColumn() === 'OPEN') {
                    $voidShiftId = (int)$row['shift_id'];
                } elseif (!self::voidShiftColumnExists($pdo, 'hawala_payments')) {
                    Database::rollBack();
                    Response::error('This Wadi-AL-Maidan Group payment was paid from a closed drawer shift; its Z-report cannot be rewritten. Run migration 052, then void it again: the void will record a correcting cash-in entry in your current open shift instead of rewriting the closed Z-report.', 409);
                    return;
                } else {
                    $voidShiftId = self::lockOpenShift(
                        $pdo, (int)$session['userId'], (int)$row['branch_id']);
                    if ($voidShiftId === null) {
                        Database::rollBack();
                        Response::error('This payment was paid from a closed drawer shift. Open your drawer shift in that branch first: voiding will record the correcting cash-in entry there and leave the closed Z-report unchanged.', 409);
                        return;
                    }
                }
            }

            if (self::voidShiftColumnExists($pdo, 'hawala_payments')) {
                $pdo->prepare(
                    "UPDATE hawala_payments
                     SET status = 'VOID', void_reason = ?, voided_by = ?,
                         voided_at = NOW(), void_shift_id = ?
                     WHERE id = ?"
                )->execute([$reason, (int)$session['userId'], $voidShiftId, $id]);
            } else {
                $pdo->prepare(
                    "UPDATE hawala_payments
                     SET status = 'VOID', void_reason = ?, voided_by = ?, voided_at = NOW()
                     WHERE id = ?"
                )->execute([$reason, (int)$session['userId'], $id]);
            }

            Auth::logAudit(
                (int)$session['userId'],
                'VOID_HAWALA_PAYMENT',
                'Wadi-AL-Maidan Group',
                $id,
                "Voided Wadi-AL-Maidan Group payment #{$id} (Rs. " . number_format((float)$row['amount'], 2) . " to {$row['receiver_name']})"
                    . ($voidShiftId !== null && !empty($row['shift_id'])
                        && $voidShiftId !== (int)$row['shift_id']
                        ? ", correcting cash-in in shift #{$voidShiftId} (original shift #{$row['shift_id']} closed, Z unchanged)"
                        : '')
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
            'Wadi-AL-Maidan Group payment voided. Drawer cash and client balance are reversed.'
        );
    }

    /**
     * POST /api/hawala/orders — new order with receiver checklist.
     * Body: sender_name, order_date, note,
     * receivers: [{name, mobile, address, amount, cnic?}, ...] (CNIC optional here, required at payment).
     * total_amount is computed here as the sum of receiver amounts;
     * every receiver starts PENDING (unchecked), no cash moves yet.
     */
    public function storeOrder(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';
        $idempotencyKey = Idempotency::requireKey($request, 'create a Wadi-AL-Maidan Group order');
        $idempotencyHash = Idempotency::requestHash(
            ['scope' => 'hawala_order', 'user_id' => (int)$session['userId']],
            $request->body()
        );
        $pdo = Database::getConnection();

        if (!self::ordersTablesExist($pdo)) {
            Response::error('Wadi-AL-Maidan Group orders are not set up on this server yet. Please run migration 028 first.', 409);
            return;
        }
        if ($idempotencyKey !== null) {
            $existing = self::findByIdempotencyKey($pdo, 'hawala_orders', $idempotencyKey);
            if ($existing) {
                Idempotency::assertHashMatches($existing['idempotency_request_hash'] ?? null, $idempotencyHash);
                Response::success(
                    self::orderPayload($existing, self::receiversForOrder($pdo, (int)$existing['id'], $isAdmin), $isAdmin),
                    'Wadi-AL-Maidan Group order already recorded. Returning the original entry.',
                    200
                );
                return;
            }
        }

        $senderName = trim((string)$request->body('sender_name', ''));
        $note = trim((string)$request->body('note', '')) ?: null;
        $today = date('Y-m-d');
        $orderDate = self::parseDate($request->body('order_date', $today));
        $branchId = self::writeBranch($request, $session, $isAdmin);
        $rawReceivers = $request->body('receivers');

        if ($branchId === null) {
            Response::error('Wadi-AL-Maidan Group order branch must be your session branch. Switch branch first.', 422);
            return;
        }
        if ($senderName === '') {
            Response::error('Enter the sender name (the person who sent money from Saudi Arabia).', 422);
            return;
        }
        if ($orderDate === null || $orderDate > $today) {
            Response::error('Order date must be a valid date and cannot be in the future.', 422);
            return;
        }
        if (!is_array($rawReceivers) || count($rawReceivers) === 0) {
            Response::error('Add at least one receiver to the order.', 422);
            return;
        }
        if (count($rawReceivers) > 100) {
            Response::error('An order can have at most 100 receivers. Split it into two orders.', 422);
            return;
        }

        $receivers = [];
        $totalAmount = 0.0;
        foreach (array_values($rawReceivers) as $i => $raw) {
            $n = $i + 1;
            if (!is_array($raw)) {
                Response::error("Receiver {$n} details are missing. Check the receiver list and try again.", 422);
                return;
            }
            $name = trim((string)($raw['receiver_name'] ?? $raw['name'] ?? ''));
            $mobile = PhoneNumber::normalizePkMobile((string)($raw['receiver_mobile'] ?? $raw['mobile'] ?? ''));
            $address = trim((string)($raw['receiver_address'] ?? $raw['address'] ?? '')) ?: null;
            $rawCnic = $raw['receiver_cnic'] ?? $raw['cnic'] ?? null;
            $cnic = null;
            if ($rawCnic !== null && trim((string)$rawCnic) !== '') {
                $cnic = self::normalizeCnic($rawCnic);
                if ($cnic === null) {
                    Response::error("Enter a valid 13-digit CNIC for receiver {$n} ({$name}), e.g. 35202-1234567-1, or leave it blank.", 422);
                    return;
                }
            }
            $amount = round((float)($raw['amount'] ?? 0), 2);
            if ($name === '') {
                Response::error("Enter receiver {$n} name.", 422);
                return;
            }
            if ($mobile === null) {
                Response::error("Enter a valid mobile number for receiver {$n} ({$name}), e.g. 03001234567.", 422);
                return;
            }
            if ($amount <= 0) {
                Response::error("Enter the amount for receiver {$n} ({$name}).", 422);
                return;
            }
            $receivers[] = [
                'receiver_name' => $name,
                'receiver_mobile' => $mobile,
                'receiver_address' => $address,
                'receiver_cnic' => $cnic,
                'amount' => $amount,
            ];
            $totalAmount += $amount;
        }
        $totalAmount = round($totalAmount, 2);

        if (array_filter(array_column($receivers, 'receiver_cnic'))) {
            $blocker = self::cnicWriteBlocker(self::cnicHashColumnExists($pdo));
            if ($blocker !== null) {
                Response::error($blocker[0], $blocker[1]);
                return;
            }
        }

        Database::beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "INSERT INTO hawala_orders
                    (branch_id, sender_name, total_amount, order_date, note, created_by,
                     idempotency_key, idempotency_request_hash)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([
                $branchId, $senderName, $totalAmount, $orderDate, $note,
                (int)$session['userId'],
                $idempotencyKey, $idempotencyKey !== null ? $idempotencyHash : null,
            ]);
            $orderId = (int)$pdo->lastInsertId();

            $hasCnicColumn = self::cnicColumnExists($pdo);
            if (!$hasCnicColumn && array_filter(array_column($receivers, 'receiver_cnic'))) {
                Database::rollBack();
                Response::error('Receiver CNIC is not set up on this server yet. Please run migration 029 first.', 409);
                return;
            }
            $hasCnicHashColumn = $hasCnicColumn && self::cnicHashColumnExists($pdo);
            if ($hasCnicHashColumn) {
                $recvSql = "INSERT INTO hawala_order_receivers
                    (order_id, branch_id, receiver_name, receiver_mobile, receiver_cnic,
                     receiver_cnic_hash, receiver_address, amount, created_by)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
            } elseif ($hasCnicColumn) {
                $recvSql = "INSERT INTO hawala_order_receivers
                    (order_id, branch_id, receiver_name, receiver_mobile, receiver_cnic,
                     receiver_address, amount, created_by)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?)";
            } else {
                $recvSql = "INSERT INTO hawala_order_receivers
                    (order_id, branch_id, receiver_name, receiver_mobile,
                     receiver_address, amount, created_by)
                   VALUES (?, ?, ?, ?, ?, ?, ?)";
            }
            $recvStmt = $pdo->prepare($recvSql);
            foreach ($receivers as $r) {
                $values = [
                    $orderId, $branchId, $r['receiver_name'], $r['receiver_mobile'],
                ];
                if ($hasCnicColumn) {
                    // SEC-03: ciphertext when a key is configured,
                    // plaintext when it is not (blocker above already
                    // refused an invalid key / missing migration 031).
                    $values[] = CnicCrypto::encryptForStorage($r['receiver_cnic']);
                }
                if ($hasCnicHashColumn) {
                    $values[] = CnicCrypto::lookupHash($r['receiver_cnic']);
                }
                $values[] = $r['receiver_address'];
                $values[] = $r['amount'];
                $values[] = (int)$session['userId'];
                $recvStmt->execute($values);
            }

            Auth::logAudit(
                (int)$session['userId'],
                'CREATE_HAWALA_ORDER',
                'Wadi-AL-Maidan Group',
                $orderId,
                "Created Wadi-AL-Maidan Group order #{$orderId} Rs. " . number_format($totalAmount, 2)
                    . " from {$senderName} for " . count($receivers) . ' receiver(s)',
                $request->getClientIp()
            );

            Database::commit();
        } catch (\PDOException $e) {
            Database::rollBack();
            if ($idempotencyKey !== null
                && ((string)$e->getCode() === '23000' || str_contains($e->getMessage(), '1062'))) {
                $existing = self::findByIdempotencyKey($pdo, 'hawala_orders', $idempotencyKey);
                if ($existing) {
                    Idempotency::assertHashMatches($existing['idempotency_request_hash'] ?? null, $idempotencyHash);
                    Response::success(
                        self::orderPayload($existing, self::receiversForOrder($pdo, (int)$existing['id'], $isAdmin), $isAdmin),
                        'Wadi-AL-Maidan Group order already recorded. Returning the original entry.',
                        200
                    );
                    return;
                }
            }
            throw $e;
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        $rowStmt = $pdo->prepare("SELECT * FROM hawala_orders WHERE id = ?");
        $rowStmt->execute([$orderId]);
        Response::success(
            self::orderPayload($rowStmt->fetch(PDO::FETCH_ASSOC), self::receiversForOrder($pdo, $orderId, $isAdmin), $isAdmin),
            'Wadi-AL-Maidan Group order recorded. Tick each receiver when you hand over the cash.',
            201
        );
    }

    /**
     * POST /api/hawala/receivers/{id}/pay — tick the checkbox.
     * CASH order: cash leaves the signed-in user's OPEN shift in
     * the receiver's branch. Non-cash order (BANK / JAZZCASH /
     * EASYPAISA, migration 046): paid outside the drawer, so no
     * open shift is required and shift_id stays NULL (R-01).
     * Either way the receiver becomes PAID with paid_at/paid_by.
     */
    public function payReceiver(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $isAdmin = ($session['role'] ?? '') === 'ADMIN';
        $id = (int)($params['id'] ?? 0);
        $pdo = Database::getConnection();

        if (!self::ordersTablesExist($pdo)) {
            Response::error('Wadi-AL-Maidan Group orders are not set up on this server yet. Please run migration 028 first.', 409);
            return;
        }

        // BE-14: cash payout requires a stable key (frontend sends
        // one per pay attempt); a retry replays the original Paid
        // result instead of a bare already-Paid 409. The CNIC in the
        // body is part of the request hash, never stored in the
        // replay payload beyond the role-masked form.
        $idempotencyKey = Idempotency::requireKey($request, 'pay a Wadi-AL-Maidan Group receiver');
        $idempotencyHash = Idempotency::requestHash(
            ['scope' => 'hawala_receiver_pay', 'user_id' => (int)$session['userId'],
             'receiver_id' => $id],
            $request->body()
        );
        $record = Idempotency::findRecord($pdo, 'hawala_receiver_pay', $idempotencyKey, $idempotencyHash);
        if ($record !== null) {
            Idempotency::replayRecord($record, 'Receiver already marked Paid. Returning the original payment.');
        }

        Database::beginTransaction();
        try {
            self::lockClientBalance($pdo);
            $idempotencyRecordId = Idempotency::claim(
                $pdo, 'hawala_receiver_pay', $idempotencyKey, $idempotencyHash, (int)$session['userId']
            );
            // R-01: the order-level payment method (migration 046)
            // decides whether drawer cash moves. Probe the columns
            // so a pre-046 database keeps the old all-Cash behaviour
            // instead of erroring on a missing column.
            $methodExpr = self::hawalaColumnExists($pdo, 'hawala_orders', 'payment_method')
                ? 'o.payment_method' : "'CASH'";
            $accountExpr = self::hawalaColumnExists($pdo, 'hawala_orders', 'payment_account_number')
                ? 'o.payment_account_number' : 'NULL';
            $stmt = $pdo->prepare(
                "SELECT r.*, o.status AS order_status, o.sender_name,
                        {$methodExpr} AS order_payment_method,
                        {$accountExpr} AS order_payment_account_number
                 FROM hawala_order_receivers r
                 INNER JOIN hawala_orders o ON o.id = r.order_id
                 WHERE r.id = ? FOR UPDATE"
            );
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                Database::rollBack();
                Response::error('Wadi-AL-Maidan Group receiver not found.', 404);
                return;
            }
            if (!$isAdmin && (int)$row['branch_id'] !== (int)$session['branchId']) {
                Database::rollBack();
                Response::error('Forbidden: cashiers can only pay receivers of their own branch.', 403);
                return;
            }
            if ($row['order_status'] === 'VOID' || $row['status'] === 'VOID') {
                Database::rollBack();
                Response::error('This Wadi-AL-Maidan Group order is void, so its receivers cannot be paid.', 409);
                return;
            }
            if ($row['status'] === 'PAID') {
                Database::rollBack();
                Response::error("{$row['receiver_name']} is already marked Paid. Refresh the list to see the latest status.", 409);
                return;
            }
            $paymentMethod = strtoupper((string)($row['order_payment_method'] ?? 'CASH'));
            if (!in_array($paymentMethod, ['CASH', 'BANK', 'JAZZCASH', 'EASYPAISA'], true)) {
                $paymentMethod = 'CASH';
            }
            $isCashPayout = $paymentMethod === 'CASH';
            // H-02: cashier pays only up to the client balance
            // (every method: the money leaves the shop either way).
            $blocker = self::cashierPayoutBlocker($pdo, $isAdmin, round((float)$row['amount'], 2));
            if ($blocker !== null) {
                Database::rollBack();
                Response::error($blocker, 403);
                return;
            }

            if (!self::cnicColumnExists($pdo)) {
                Database::rollBack();
                Response::error('Receiver CNIC proof is not set up on this server yet. Please run migration 029 first.', 409);
                return;
            }
            $rawCnic = $request->body('receiver_cnic', $request->body('cnic'));
            $cnicChanged = false;
            $storedCnicMasked = null;
            if ($rawCnic !== null && trim((string)$rawCnic) !== '') {
                $cnic = self::normalizeCnic($rawCnic);
                if ($cnic === null) {
                    Database::rollBack();
                    Response::error("Enter a valid 13-digit CNIC for {$row['receiver_name']}, e.g. 35202-1234567-1. The receiver stays Pending until the CNIC is recorded.", 422);
                    return;
                }
                // BIZ-21: a supplied CNIC must not silently replace a
                // different stored CNIC (format-only check before).
                // Compare against the stored value when it is readable;
                // a change needs explicit cnic_change_confirmed=true.
                // An unreadable stored CNIC keeps the existing rule:
                // explicitly entering it again records it fresh.
                try {
                    $storedPlain = CnicCrypto::decryptFromStorage($row['receiver_cnic'] ?? null);
                    $storedCnic = self::normalizeCnic($storedPlain);
                } catch (\RuntimeException $e) {
                    $storedCnic = null;
                }
                if ($storedCnic !== null && $storedCnic !== $cnic) {
                    $confirmRaw = $request->body('cnic_change_confirmed');
                    $confirmed = $confirmRaw === true || $confirmRaw === 1
                        || (is_string($confirmRaw) && in_array(strtolower(trim($confirmRaw)), ['1', 'true', 'yes'], true));
                    $storedCnicMasked = self::cnicForRole($storedCnic, false);
                    if (!$confirmed) {
                        Database::rollBack();
                        Response::error(
                            "The CNIC entered (" . self::cnicForRole($cnic, false) . ") is different from the CNIC already recorded for {$row['receiver_name']} ({$storedCnicMasked}). "
                            . 'Check the receiver identity. If the new CNIC is correct, confirm the CNIC change and pay again; the receiver stays Pending until then.',
                            422
                        );
                        return;
                    }
                    $cnicChanged = true;
                }
            } else {
                // Stored value may be legacy plaintext or SEC-03
                // ciphertext; decrypt before validating. An
                // unreadable encrypted CNIC (key missing/wrong) is
                // not silently replaced: the operator must fix the
                // key or explicitly enter the CNIC again above.
                try {
                    $storedPlain = CnicCrypto::decryptFromStorage($row['receiver_cnic'] ?? null);
                } catch (\RuntimeException $e) {
                    Database::rollBack();
                    Response::error("The stored CNIC for {$row['receiver_name']} is encrypted but cannot be read on this server (CNIC_ENCRYPTION_KEY missing or wrong). Fix the key in php-backend/.env, or enter the receiver CNIC again to record it fresh. The receiver stays Pending.", 409);
                    return;
                }
                $cnic = self::normalizeCnic($storedPlain);
                if ($cnic === null) {
                    Database::rollBack();
                    Response::error("Enter the receiver CNIC for {$row['receiver_name']} before paying, e.g. 35202-1234567-1. The CNIC is the proof this person received the money.", 422);
                    return;
                }
            }
            $blocker = self::cnicWriteBlocker(self::cnicHashColumnExists($pdo));
            if ($blocker !== null) {
                Database::rollBack();
                Response::error($blocker[0], $blocker[1]);
                return;
            }

            // R-01: only a CASH payout needs (and cuts) the open
            // drawer shift. Bank/JazzCash/Easypaisa money never
            // sits in the drawer, so requiring a shift blocked the
            // payout and keying it to a shift cut expected cash.
            $shiftId = null;
            if ($isCashPayout) {
                $shiftId = self::lockOpenShift($pdo, (int)$session['userId'], (int)$row['branch_id']);
                if ($shiftId === null) {
                    Database::rollBack();
                    Response::error('No open cash drawer shift found for your branch. Please open a shift before paying Wadi-AL-Maidan Group cash.', 409);
                    return;
                }
            }

            // Re-store on every pay: a legacy plaintext CNIC becomes
            // ciphertext here once a key is configured (SEC-03).
            $storedCnic = CnicCrypto::encryptForStorage($cnic);
            if (self::cnicHashColumnExists($pdo)) {
                $pdo->prepare(
                    "UPDATE hawala_order_receivers
                     SET status = 'PAID', receiver_cnic = ?, receiver_cnic_hash = ?,
                         shift_id = ?, paid_at = NOW(), paid_by = ?
                     WHERE id = ? AND status = 'PENDING'"
                )->execute([
                    $storedCnic, CnicCrypto::lookupHash($cnic),
                    $shiftId, (int)$session['userId'], $id,
                ]);
            } else {
                $pdo->prepare(
                    "UPDATE hawala_order_receivers
                     SET status = 'PAID', receiver_cnic = ?, shift_id = ?, paid_at = NOW(), paid_by = ?
                     WHERE id = ? AND status = 'PENDING'"
                )->execute([$storedCnic, $shiftId, (int)$session['userId'], $id]);
            }

            Auth::logAudit(
                (int)$session['userId'],
                'PAY_HAWALA_RECEIVER',
                'Wadi-AL-Maidan Group',
                $id,
                "Paid Wadi-AL-Maidan Group order receiver Rs. " . number_format((float)$row['amount'], 2)
                    . " to {$row['receiver_name']} ({$row['receiver_mobile']}, CNIC " . self::cnicForRole($cnic, false) . ($cnicChanged ? ", CNIC changed from {$storedCnicMasked} (confirmed)" : '') . "), sent by {$row['sender_name']}"
                    . ($isCashPayout ? ", drawer shift #{$shiftId}" : ", via {$paymentMethod} (no drawer cash)"),
                $request->getClientIp()
            );

            $resultPayload = ['id' => $id, 'status' => 'PAID', 'shift_id' => $shiftId,
             'payment_method' => $paymentMethod,
             'payment_account_number' => self::paymentAccountForRole(
                 $row['order_payment_account_number'] ?? null, $isAdmin),
             'receiver_cnic' => self::cnicForRole($cnic, $isAdmin),
             'cnic_changed' => $cnicChanged];
            Idempotency::complete($pdo, $idempotencyRecordId, 'hawala_order_receiver', $id, $resultPayload);
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            if (Idempotency::isUniqueViolation($e)) {
                $record = Idempotency::findRecord($pdo, 'hawala_receiver_pay', $idempotencyKey, $idempotencyHash);
                if ($record !== null) {
                    Idempotency::replayRecord($record, 'Receiver already marked Paid. Returning the original payment.');
                }
            }
            throw $e;
        }

        $resultPayload['idempotent_replay'] = false;
        Response::success(
            $resultPayload,
            ($resultPayload['payment_method'] ?? 'CASH') === 'CASH'
                ? 'Receiver marked Paid. The cash is out of your drawer and receivable from the client until settled.'
                : 'Receiver marked Paid via ' . $resultPayload['payment_method']
                    . '. No drawer cash moved; the amount is receivable from the client until settled.'
        );
    }

    /**
     * POST /api/hawala/receivers/{id}/unpay (ADMIN only) — untick.
     * Reverses to PENDING (CNIC kept as known identity). A CASH
     * payout is refused once its payout shift is closed; a
     * non-cash payout (shift_id NULL, R-01) has no drawer shift
     * to protect, so it can be unticked any time.
     */
    public function unpayReceiver(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);
        $pdo = Database::getConnection();

        if (!self::ordersTablesExist($pdo)) {
            Response::error('Wadi-AL-Maidan Group orders are not set up on this server yet. Please run migration 028 first.', 409);
            return;
        }

        Database::beginTransaction();
        try {
            $methodExpr = self::hawalaColumnExists($pdo, 'hawala_orders', 'payment_method')
                ? 'o.payment_method' : "'CASH'";
            $stmt = $pdo->prepare(
                "SELECT r.*, {$methodExpr} AS order_payment_method
                 FROM hawala_order_receivers r
                 INNER JOIN hawala_orders o ON o.id = r.order_id
                 WHERE r.id = ? FOR UPDATE"
            );
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                Database::rollBack();
                Response::error('Wadi-AL-Maidan Group receiver not found.', 404);
                return;
            }
            if ($row['status'] !== 'PAID') {
                Database::rollBack();
                Response::error('This receiver is not marked Paid, so there is nothing to untick.', 409);
                return;
            }
            // Only CASH protects a drawer shift. A legacy non-cash
            // payout forced onto a shift before R-01 never moved
            // drawer cash (DrawerCashHelper excludes it by method),
            // so its untick is not blocked by that shift closing.
            $isCashPayout = strtoupper((string)($row['order_payment_method'] ?? 'CASH')) === 'CASH';
            $paymentMethod = strtoupper((string)($row['order_payment_method'] ?? 'CASH'));
            // R-05/R-24: every untick writes a dated event
            // (migration 052) so the original period keeps the
            // payout and the untick period carries the reversal.
            // Cash unticked after the payout shift closed is a
            // correcting entry in the ADMIN's current OPEN shift;
            // the closed Z-report is never rewritten.
            $hasEvents = self::unpayEventsExist($pdo);
            if (!$hasEvents && !empty($row['paid_at'])
                && substr((string)$row['paid_at'], 0, 10) !== date('Y-m-d')) {
                // Pre-052 there is nowhere to record the reversal
                // leg, so a later-day untick would silently erase
                // the payout from its original day (R-05).
                Database::rollBack();
                Response::error('This receiver was paid on an earlier day. Run migration 052 first, then untick: the untick will be recorded as a dated reversal instead of erasing the original payout day. Nothing was changed.', 409);
                return;
            }
            $correctionShiftId = null;
            if ($isCashPayout && !empty($row['shift_id'])) {
                $shiftStmt = $pdo->prepare(
                    "SELECT status FROM cash_drawer_shifts WHERE id = ? FOR UPDATE"
                );
                $shiftStmt->execute([(int)$row['shift_id']]);
                if ($shiftStmt->fetchColumn() === 'OPEN') {
                    $correctionShiftId = (int)$row['shift_id'];
                } elseif (!$hasEvents) {
                    Database::rollBack();
                    Response::error('This receiver was paid from a closed drawer shift; its Z-report cannot be rewritten. Run migration 052, then untick again: the untick will record a correcting cash-in entry in your current open shift and a dated reversal, leaving the closed Z-report and the original payout date unchanged.', 409);
                    return;
                } else {
                    $correctionShiftId = self::lockOpenShift(
                        $pdo, (int)$session['userId'], (int)$row['branch_id']);
                    if ($correctionShiftId === null) {
                        Database::rollBack();
                        Response::error('This receiver was paid from a closed drawer shift. Open your drawer shift in that branch first: unticking will record the correcting cash-in entry there and leave the closed Z-report unchanged.', 409);
                        return;
                    }
                }
            }
            $reasonRaw = $request->body('reason');
            $reason = is_scalar($reasonRaw)
                ? (substr(trim((string)$reasonRaw), 0, 255) ?: null) : null;
            if ($hasEvents) {
                $pdo->prepare(
                    "INSERT INTO hawala_receiver_unpay_events
                        (receiver_id, order_id, branch_id, amount,
                         payment_method, original_paid_at,
                         original_shift_id, correction_shift_id,
                         unpaid_by, reason)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                )->execute([
                    $id, (int)$row['order_id'], (int)$row['branch_id'],
                    round((float)$row['amount'], 2), $paymentMethod,
                    $row['paid_at'] ?? null,
                    !empty($row['shift_id']) ? (int)$row['shift_id'] : null,
                    $correctionShiftId, (int)$session['userId'], $reason,
                ]);
            }

            $pdo->prepare(
                "UPDATE hawala_order_receivers
                 SET status = 'PENDING', shift_id = NULL, paid_at = NULL, paid_by = NULL
                 WHERE id = ?"
            )->execute([$id]);

            Auth::logAudit(
                (int)$session['userId'],
                'UNPAY_HAWALA_RECEIVER',
                'Wadi-AL-Maidan Group',
                $id,
                "Unticked Wadi-AL-Maidan Group order receiver #{$id} (Rs. " . number_format((float)$row['amount'], 2)
                    . " to {$row['receiver_name']}); back to Pending, "
                    . ($correctionShiftId !== null && !empty($row['shift_id'])
                        && $correctionShiftId !== (int)$row['shift_id']
                        ? "correcting cash-in in shift #{$correctionShiftId} (original shift #{$row['shift_id']} closed, Z unchanged)"
                        : ($isCashPayout && !empty($row['shift_id'])
                            ? 'drawer cash reversed in the open shift'
                            : 'client balance reversed (no drawer cash)'))
                    . ($reason !== null ? ": {$reason}" : ''),
                $request->getClientIp()
            );

            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        $isCorrection = ($correctionShiftId ?? null) !== null
            && !empty($row['shift_id'])
            && $correctionShiftId !== (int)$row['shift_id'];
        Response::success(
            ['id' => $id, 'status' => 'PENDING',
             'payment_method' => strtoupper((string)($row['order_payment_method'] ?? 'CASH')),
             'correction_shift_id' => $correctionShiftId ?? null,
             'correcting_entry' => $isCorrection,
             'unpay_event_recorded' => $hasEvents ?? false],
            'Receiver is Pending again. Client balance is reversed'
                . ($isCorrection
                    ? ' and the correcting cash-in entry is recorded in your open shift; the closed Z-report and original payout date are unchanged.'
                    : ((($row['order_payment_method'] ?? 'CASH') === 'CASH' && !empty($row['shift_id']))
                        ? ' and drawer cash is back in the open shift.'
                        : ' (no drawer cash was involved).'))
        );
    }

    /**
     * POST /api/hawala/orders/{id}/void (ADMIN only)
     * Only when no receiver has been paid yet; pending receivers
     * become VOID with the order.
     */
    public function voidOrder(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);
        $reason = trim((string)$request->body('reason', '')) ?: null;
        $pdo = Database::getConnection();

        if (!self::ordersTablesExist($pdo)) {
            Response::error('Wadi-AL-Maidan Group orders are not set up on this server yet. Please run migration 028 first.', 409);
            return;
        }

        Database::beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT * FROM hawala_orders WHERE id = ? FOR UPDATE");
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                Database::rollBack();
                Response::error('Wadi-AL-Maidan Group order not found.', 404);
                return;
            }
            if ($row['status'] === 'VOID') {
                Database::rollBack();
                Response::error('This Wadi-AL-Maidan Group order is already void.', 409);
                return;
            }

            $paidStmt = $pdo->prepare(
                "SELECT status FROM hawala_order_receivers
                 WHERE order_id = ? FOR UPDATE"
            );
            $paidStmt->execute([$id]);
            $paidCount = 0;
            foreach ($paidStmt->fetchAll(PDO::FETCH_COLUMN) as $recvStatus) {
                if ($recvStatus === 'PAID') {
                    $paidCount++;
                }
            }
            if ($paidCount > 0) {
                Database::rollBack();
                Response::error('This order already has paid receivers, so it cannot be voided. Untick the paid receivers first (while their shift is open), then void.', 409);
                return;
            }

            // Auto Riyal Received reversal (migration 045): if
            // this order came from an approved form request, its
            // auto RECEIVED row is voided with the order — unless
            // that Riyal has already been sold, in which case the
            // whole void is blocked with a clear message and
            // nothing changes. Same GET_LOCK as Riyal writes so a
            // concurrent sale cannot race the balance check.
            $autoRiyal = null;
            $riyalTable = false;
            try {
                $riyalTable = (bool)$pdo->query("SHOW TABLES LIKE 'riyal_transactions'")->fetchColumn();
            } catch (\Throwable $e) { $riyalTable = false; }
            if ($riyalTable) {
                $hasSourceCols = false;
                try {
                    $hasSourceCols = (bool)$pdo->query(
                        "SHOW COLUMNS FROM riyal_transactions LIKE 'source_order_id'"
                    )->fetchColumn();
                } catch (\Throwable $e) { $hasSourceCols = false; }
                if ($hasSourceCols) {
                    $autoStmt = $pdo->prepare(
                        "SELECT * FROM riyal_transactions
                         WHERE source_order_id = ? AND type = 'RECEIVED' AND status = 'ACTIVE'
                         FOR UPDATE"
                    );
                    $autoStmt->execute([$id]);
                } else {
                    // Pre-045: find via the approved request's
                    // deterministic idempotency key.
                    $autoStmt = $pdo->prepare(
                        "SELECT t.* FROM riyal_transactions t
                         JOIN hawala_requests r
                           ON t.idempotency_key = CONCAT('hawala-form-request-', r.id) COLLATE utf8mb4_unicode_ci
                         WHERE r.approved_order_id = ? AND t.type = 'RECEIVED' AND t.status = 'ACTIVE'
                         FOR UPDATE"
                    );
                    $autoStmt->execute([$id]);
                }
                $autoRiyal = $autoStmt->fetch(PDO::FETCH_ASSOC) ?: null;
                if ($autoRiyal) {
                    $lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 10)');
                    $lockStmt->execute(['riyal_transactions']);
                    if ((int)$lockStmt->fetchColumn() !== 1) {
                        throw new \RuntimeException('Riyal record is busy with another entry. Please retry.');
                    }
                    $balStmt = $pdo->prepare(
                        "SELECT COALESCE(SUM(CASE WHEN type = 'RECEIVED' THEN riyal_amount ELSE -riyal_amount END), 0)
                         FROM riyal_transactions WHERE branch_id = ? AND status = 'ACTIVE'"
                    );
                    $balStmt->execute([(int)$autoRiyal['branch_id']]);
                    $riyalBalance = (float)$balStmt->fetchColumn();
                    if ((float)$autoRiyal['riyal_amount'] > $riyalBalance + 0.004) {
                        Database::rollBack();
                        Response::error(
                            'Cannot void this order: its auto Riyal receipt of '
                            . number_format((float)$autoRiyal['riyal_amount'], 2)
                            . ' Riyal has already been sold (balance '
                            . number_format(max(0, $riyalBalance), 2)
                            . ' Riyal). Void the Riyal sale first, then void the order. Nothing was changed.',
                            409
                        );
                        return;
                    }
                }
            }

            $pdo->prepare(
                "UPDATE hawala_order_receivers SET status = 'VOID'
                 WHERE order_id = ? AND status = 'PENDING'"
            )->execute([$id]);
            $pdo->prepare(
                "UPDATE hawala_orders
                 SET status = 'VOID', void_reason = ?, voided_by = ?, voided_at = NOW()
                 WHERE id = ?"
            )->execute([$reason, (int)$session['userId'], $id]);

            if ($autoRiyal) {
                $pdo->prepare(
                    "UPDATE riyal_transactions
                     SET status = 'VOID', void_reason = ?, voided_by = ?, voided_at = NOW()
                     WHERE id = ? AND status = 'ACTIVE'"
                )->execute([
                    'Wadi-AL-Maidan Group order #' . $id . ' voided' . ($reason !== null ? ": {$reason}" : ''),
                    (int)$session['userId'],
                    (int)$autoRiyal['id'],
                ]);
                Auth::logAudit(
                    (int)$session['userId'],
                    'VOID_RIYAL_TRANSACTION',
                    'Wadi-AL-Maidan Group',
                    (int)$autoRiyal['id'],
                    'Auto Riyal receipt of ' . number_format((float)$autoRiyal['riyal_amount'], 2)
                        . ' Riyal voided with Wadi-AL-Maidan Group order #' . $id,
                    $request->getClientIp()
                );
            }

            Auth::logAudit(
                (int)$session['userId'],
                'VOID_HAWALA_ORDER',
                'Wadi-AL-Maidan Group',
                $id,
                "Voided Wadi-AL-Maidan Group order #{$id} (Rs. " . number_format((float)$row['total_amount'], 2)
                    . " from {$row['sender_name']})"
                    . ($reason !== null ? ": {$reason}" : ''),
                $request->getClientIp()
            );

            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        Response::success(['id' => $id, 'status' => 'VOID'], 'Wadi-AL-Maidan Group order voided. Its pending receivers are removed from the checklist totals.');
    }

    private static function ordersTablesExist(PDO $pdo): bool
    {
        static $exists = null;
        if ($exists === null) {
            try {
                $exists = (bool)$pdo->query(
                    "SHOW TABLES LIKE 'hawala_order_receivers'"
                )->fetchColumn();
            } catch (\Throwable $e) {
                $exists = false;
            }
        }
        return $exists;
    }

    private static function receiversForOrder(PDO $pdo, int $orderId, bool $isAdmin): array
    {
        $stmt = $pdo->prepare(
            "SELECT r.*, u.name AS paid_by_name
             FROM hawala_order_receivers r
             LEFT JOIN users u ON u.id = r.paid_by
             WHERE r.order_id = ?
             ORDER BY r.id ASC"
        );
        $stmt->execute([$orderId]);
        return array_map(
            static fn($r) => self::receiverPayload($r, $isAdmin),
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    private static function receiverPayload(array $row, bool $isAdmin): array
    {
        return [
            'id' => (int)$row['id'],
            'order_id' => (int)$row['order_id'],
            'branch_id' => (int)$row['branch_id'],
            'shift_id' => $row['shift_id'] !== null ? (int)$row['shift_id'] : null,
            'receiver_name' => $row['receiver_name'],
            'receiver_mobile' => $row['receiver_mobile'],
            'receiver_cnic' => self::cnicForRole($row['receiver_cnic'] ?? null, $isAdmin),
            'receiver_address' => $row['receiver_address'] ?? null,
            'amount' => (float)$row['amount'],
            'status' => $row['status'],
            'paid_at' => $row['paid_at'] ?? null,
            'paid_by' => $row['paid_by'] !== null ? (int)$row['paid_by'] : null,
            'paid_by_name' => $row['paid_by_name'] ?? null,
        ];
    }

    /** Payment account for the viewer's role (migration 046):
     *  ADMIN sees the full number to pay into; cashier sees only
     *  the last 4 digits. */
    private static function paymentAccountForRole($account, bool $isAdmin): ?string
    {
        if ($account === null || $account === '') return null;
        $account = (string)$account;
        if ($isAdmin) return $account;
        $compact = preg_replace('/\s+/', '', $account) ?? $account;
        return strlen($compact) <= 4 ? '****' : '****' . substr($compact, -4);
    }

    private static function orderPayload(array $row, array $receivers, bool $isAdmin = true): array
    {
        $paidCount = 0;
        $paidAmount = 0.0;
        $pendingCount = 0;
        $pendingAmount = 0.0;
        foreach ($receivers as $r) {
            if ($r['status'] === 'PAID') {
                $paidCount++;
                $paidAmount += (float)$r['amount'];
            } elseif ($r['status'] === 'PENDING') {
                $pendingCount++;
                $pendingAmount += (float)$r['amount'];
            }
        }
        return [
            'id' => (int)$row['id'],
            'branch_id' => (int)$row['branch_id'],
            'branch_name' => $row['branch_name'] ?? null,
            'sender_name' => $row['sender_name'],
            // M-16: approved assistant-form orders carry the sender
            // mobile (migration 037); surface it in payload/UI/receipt.
            // A phone number, shown like receiver/customer mobiles.
            'sender_mobile' => $row['sender_mobile'] ?? null,
            // Migration 046: request-level payment method copied
            // on approval; pre-046/manual orders default to Cash.
            'payment_method' => in_array(strtoupper((string)($row['payment_method'] ?? 'CASH')), ['CASH','BANK','JAZZCASH','EASYPAISA'], true)
                ? strtoupper((string)($row['payment_method'] ?? 'CASH')) : 'CASH',
            'payment_account_number' => self::paymentAccountForRole($row['payment_account_number'] ?? null, $isAdmin),
            // Migration 047: optional proof picture. ADMIN sees
            // that one is attached (viewed via the ADMIN-only
            // proof endpoint); cashiers are not even told.
            'has_proof' => $isAdmin && !empty($row['proof_filename']),
            'total_amount' => (float)$row['total_amount'],
            'order_date' => $row['order_date'],
            'note' => $row['note'] ?? null,
            'status' => $row['status'],
            'created_by_name' => $row['created_by_name'] ?? null,
            'receivers' => $receivers,
            'receivers_count' => count($receivers),
            'paid_count' => $paidCount,
            'paid_amount' => round($paidAmount, 2),
            'pending_count' => $pendingCount,
            'pending_amount' => round($pendingAmount, 2),
        ];
    }

    /**
     * POST /api/hawala/funds/{id}/reverse (ADMIN only, BIZ-16).
     * A wrong client advance/settlement used to be permanent. The
     * row flips to REVERSED with reason/audit and stops counting
     * in the client balance. Cash: receiving shift still OPEN ->
     * reversal_shift_id is that same shift, so DrawerCashHelper
     * nets the cash-in to zero there (R-02; leaving it NULL kept
     * counting the reversed cash-in). Closed -> cash handed back
     * from the ADMIN's current OPEN shift in the branch
     * (reversal_shift_id), closed Z-report untouched. Bank funds
     * never touched the drawer (reversal_shift_id NULL).
     */
    public function reverseFund(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);
        $reason = trim((string)$request->body('reason', ''));
        if ($reason === '') {
            Response::error('A reason is required to reverse a client fund entry.', 422);
            return;
        }
        $pdo = Database::getConnection();
        Database::beginTransaction();
        try {
            self::lockClientBalance($pdo);
            $stmt = $pdo->prepare(
                "SELECT * FROM hawala_client_funds WHERE id = ? FOR UPDATE"
            );
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                Database::rollBack();
                Response::error('Client fund entry not found.', 404);
                return;
            }
            if (($row['status'] ?? 'ACTIVE') === 'REVERSED') {
                Database::rollBack();
                Response::error('This client fund entry is already reversed.', 409);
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
            $pdo->prepare(
                "UPDATE hawala_client_funds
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
                'REVERSE_HAWALA_FUND',
                'Wadi-AL-Maidan Group',
                $id,
                "Reversed Wadi-AL-Maidan Group client {$row['type']} #{$id} (Rs. "
                    . number_format((float)$row['amount'], 2)
                    . " via {$row['method']}): {$reason}"
                    . ($reversalShiftId === null ? ''
                        : (!empty($row['shift_id']) && $reversalShiftId === (int)$row['shift_id']
                            ? ", drawer cash netted in original open shift #{$reversalShiftId}"
                            : ", cash out of drawer shift #{$reversalShiftId}")),
                $request->getClientIp()
            );
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }
        Response::success(
            ['id' => $id, 'status' => 'REVERSED'],
            'Client fund entry reversed. The global client balance is updated.'
        );
    }

    private static function findByIdempotencyKey(PDO $pdo, string $table, string $key): ?array
    {
        $stmt = $pdo->prepare("SELECT * FROM {$table} WHERE idempotency_key = ? COLLATE utf8mb4_unicode_ci LIMIT 1");
        $stmt->execute([$key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private static function paymentPayload(array $row, bool $replay, bool $isAdmin = true): array
    {
        return [
            'id' => (int)$row['id'],
            'branch_id' => (int)$row['branch_id'],
            'shift_id' => $row['shift_id'] !== null ? (int)$row['shift_id'] : null,
            'sender_name' => $row['sender_name'],
            'receiver_name' => $row['receiver_name'],
            'receiver_mobile' => $row['receiver_mobile'],
            'receiver_cnic' => self::cnicForRole($row['receiver_cnic'] ?? null, $isAdmin),
            'amount' => (float)$row['amount'],
            'payment_date' => $row['payment_date'],
            'status' => $row['status'],
            'idempotent_replay' => $replay,
        ];
    }

    private static function fundPayload(array $row, bool $replay): array
    {
        return [
            'id' => (int)$row['id'],
            'branch_id' => (int)$row['branch_id'],
            'shift_id' => $row['shift_id'] !== null ? (int)$row['shift_id'] : null,
            'type' => $row['type'],
            'amount' => (float)$row['amount'],
            'method' => $row['method'],
            'fund_date' => $row['fund_date'],
            'status' => $row['status'] ?? 'ACTIVE',
            'reversal_reason' => $row['reversal_reason'] ?? null,
            'reversed_at' => $row['reversed_at'] ?? null,
            'idempotent_replay' => $replay,
        ];
    }
}
