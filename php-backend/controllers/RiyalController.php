<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Idempotency;
use App\Core\InputValidation;
use App\Core\Request;
use App\Core\Response;
use PDO;

/**
 * Riyal received / sold + profit (migration 043, Abbas 2026-12-31).
 *
 * The assistant collects Saudi Riyal; the shop later sells it here.
 * Taken at Rs. 73 and sold at Rs. 74, the difference is profit that
 * was recorded nowhere before.
 *
 * Profit method (R-03, migration 049): moving-average cost pool
 * per branch. Receipts add Riyal + Rs. to the pool, sales remove
 * Riyal at the pool average just before the sale, so the average
 * only moves on a receipt. Each SOLD row stores that average, its
 * cost and its profit as a snapshot at sale time; totals, cards
 * and the list read the snapshot, so a later receipt can never
 * restate a past sale's profit (receive 100 @ 73, sell 100 @ 74
 * = +Rs. 100 forever, even after receiving 100 @ 80). Legacy
 * sales without a snapshot are backfilled by migration 049 with
 * the same replay; until then the replay below derives their
 * profit from the pool as it stood at their turn, never from
 * later receipts. Selling more Riyal than the ACTIVE balance is
 * blocked. ADMIN only on every endpoint (profit position is the
 * owner's, like General Udhaar).
 *
 * The cash drawer is deliberately NOT touched: how Riyal sale cash
 * enters the drawer is an owner decision not yet made. Reporting
 * inclusion (R-04) does not wait for that decision: locked sale
 * profit counts in Profit & Loss net profit, appears as memo legs
 * on the dashboard/daily report, and Riyal held counts in Zakat
 * at pool cost — none of which moves drawer cash.
 */
class RiyalController
{
    private static function tablesExist(PDO $pdo): bool
    {
        return (bool)$pdo->query("SHOW TABLES LIKE 'riyal_transactions'")->fetchColumn();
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

    private static function findByKey(PDO $pdo, string $key): ?array
    {
        $stmt = $pdo->prepare(
            "SELECT * FROM riyal_transactions
             WHERE idempotency_key = ? COLLATE utf8mb4_unicode_ci LIMIT 1"
        );
        $stmt->execute([$key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Whether migration 049 has run (sale snapshot columns). */
    private static function snapshotColumnsExist(PDO $pdo): bool
    {
        try {
            return (bool)$pdo->query(
                "SHOW COLUMNS FROM riyal_transactions LIKE 'profit_rs_snapshot'"
            )->fetchColumn();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * ACTIVE position for a branch scope (null = all branches),
     * replayed per branch in id (recording) order through the
     * moving-average cost pool (R-03):
     *
     *  - RECEIVED adds Riyal + Rs. to the pool. A receipt first
     *    covers a negative-pool deficit (only possible when a
     *    covering receipt was voided after a sale); the covered
     *    part creates no cost, only the surplus carries this
     *    receipt's rate.
     *  - SOLD removes Riyal at the pool average just before it.
     *    Its profit is the stored snapshot when present; a legacy
     *    sale without one derives cost/profit from the pool at
     *    its own turn in the replay (migration 049 backfills the
     *    same figures), so later receipts never restate it. A
     *    sale whose pool is empty/negative at its turn (covering
     *    receipt voided later) falls back to the branch's
     *    all-time ACTIVE received average, then to its own rate.
     *  - A pool landing on exactly zero Riyal carries zero cost,
     *    so rounding or void residue cannot distort the next
     *    receipt's average.
     *
     * Returns the summary plus internal '_pools' (per-branch pool
     * balance/cost, for pricing a new sale) and '_snapshot_by_id'
     * (derived snapshot per ACTIVE sale, for legacy rows).
     */
    private static function poolState(PDO $pdo, ?int $branchScope): array
    {
        $hasSnapshot = self::snapshotColumnsExist($pdo);
        $snapshotSql = $hasSnapshot
            ? 'avg_cost_rate_snapshot, cost_rs_snapshot, profit_rs_snapshot'
            : 'NULL AS avg_cost_rate_snapshot, NULL AS cost_rs_snapshot,'
              . ' NULL AS profit_rs_snapshot';
        $scopeSql = $branchScope !== null ? ' AND branch_id = ?' : '';
        $bindings = $branchScope !== null ? [$branchScope] : [];
        $stmt = $pdo->prepare(
            "SELECT id, branch_id, type, riyal_amount, rate, rs_amount, "
            . $snapshotSql
            . " FROM riyal_transactions
                WHERE status = 'ACTIVE'" . $scopeSql . "
                ORDER BY branch_id ASC, id ASC"
        );
        $stmt->execute($bindings);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Fallback average per branch (all-time ACTIVE received),
        // needed before the replay for sales whose pool is empty
        // at their turn.
        $fallbackAvg = [];
        $receivedByBranch = [];
        foreach ($rows as $row) {
            if ($row['type'] === 'RECEIVED') {
                $b = (int)$row['branch_id'];
                $receivedByBranch[$b]['riyal'] = ($receivedByBranch[$b]['riyal'] ?? 0.0)
                    + (float)$row['riyal_amount'];
                $receivedByBranch[$b]['rs'] = ($receivedByBranch[$b]['rs'] ?? 0.0)
                    + (float)$row['rs_amount'];
            }
        }
        foreach ($receivedByBranch as $b => $totals) {
            $fallbackAvg[$b] = $totals['riyal'] > 0
                ? round($totals['rs'] / $totals['riyal'], 4)
                : 0.0;
        }

        $out = [
            'received_riyal' => 0.0, 'received_rs' => 0.0, 'received_count' => 0,
            'sold_riyal' => 0.0, 'sold_rs' => 0.0, 'sold_count' => 0,
            'sold_cost_rs' => 0.0, 'total_profit' => 0.0,
        ];
        $pools = [];
        $snapshotById = [];
        foreach ($rows as $row) {
            $branchId = (int)$row['branch_id'];
            $pools[$branchId] ??= ['balance_riyal' => 0.0, 'pool_cost_rs' => 0.0];
            $riyal = round((float)$row['riyal_amount'], 2);
            $rs = round((float)$row['rs_amount'], 2);
            if ($row['type'] === 'RECEIVED') {
                $out['received_riyal'] = round($out['received_riyal'] + $riyal, 2);
                $out['received_rs'] = round($out['received_rs'] + $rs, 2);
                $out['received_count']++;
                if ($pools[$branchId]['balance_riyal'] < 0) {
                    $pools[$branchId]['balance_riyal'] = round(
                        $pools[$branchId]['balance_riyal'] + $riyal, 2
                    );
                    $pools[$branchId]['pool_cost_rs'] =
                        $pools[$branchId]['balance_riyal'] == 0.0
                            ? 0.0
                            : round($pools[$branchId]['balance_riyal']
                                * (float)$row['rate'], 2);
                } else {
                    $pools[$branchId]['balance_riyal'] = round(
                        $pools[$branchId]['balance_riyal'] + $riyal, 2
                    );
                    $pools[$branchId]['pool_cost_rs'] = round(
                        $pools[$branchId]['pool_cost_rs'] + $rs, 2
                    );
                }
                continue;
            }
            // SOLD: snapshot wins; legacy rows derive from the pool
            // as it stands at this sale's turn.
            $out['sold_riyal'] = round($out['sold_riyal'] + $riyal, 2);
            $out['sold_rs'] = round($out['sold_rs'] + $rs, 2);
            $out['sold_count']++;
            if (($row['profit_rs_snapshot'] ?? null) !== null) {
                $rateSnapshot = round((float)$row['avg_cost_rate_snapshot'], 4);
                $costSnapshot = round((float)$row['cost_rs_snapshot'], 2);
                $profitSnapshot = round((float)$row['profit_rs_snapshot'], 2);
            } else {
                $poolBalance = $pools[$branchId]['balance_riyal'];
                $poolCost = $pools[$branchId]['pool_cost_rs'];
                $rateSnapshot = ($poolBalance > 0 && $poolCost > 0)
                    ? round($poolCost / $poolBalance, 4)
                    : (($fallbackAvg[$branchId] ?? 0.0) > 0
                        ? $fallbackAvg[$branchId]
                        : round((float)$row['rate'], 4));
                $costSnapshot = round($riyal * $rateSnapshot, 2);
                $profitSnapshot = round($rs - $costSnapshot, 2);
            }
            $snapshotById[(int)$row['id']] = [
                'avg_cost_rate_snapshot' => $rateSnapshot,
                'cost_rs_snapshot' => $costSnapshot,
                'profit_rs_snapshot' => $profitSnapshot,
            ];
            $out['sold_cost_rs'] = round($out['sold_cost_rs'] + $costSnapshot, 2);
            $out['total_profit'] = round($out['total_profit'] + $profitSnapshot, 2);
            $pools[$branchId]['balance_riyal'] = round(
                $pools[$branchId]['balance_riyal'] - $riyal, 2
            );
            $pools[$branchId]['pool_cost_rs'] =
                $pools[$branchId]['balance_riyal'] == 0.0
                    ? 0.0
                    : round($pools[$branchId]['pool_cost_rs'] - $costSnapshot, 2);
        }

        $out['balance_riyal'] = round($out['received_riyal'] - $out['sold_riyal'], 2);
        $out['balance_cost_rs'] = 0.0;
        foreach ($pools as $pool) {
            $out['balance_cost_rs'] = round(
                $out['balance_cost_rs'] + $pool['pool_cost_rs'], 2
            );
        }
        // Current pool average cost (what the next sale will be
        // costed at), not the all-time received average.
        $out['avg_cost_rate'] = ($out['balance_riyal'] > 0 && $out['balance_cost_rs'] > 0)
            ? round($out['balance_cost_rs'] / $out['balance_riyal'], 4)
            : 0.0;
        $out['received_avg_rate'] = $out['received_riyal'] > 0
            ? round($out['received_rs'] / $out['received_riyal'], 4)
            : 0.0;
        $out['_pools'] = $pools;
        $out['_snapshot_by_id'] = $snapshotById;
        return $out;
    }

    /** Summary only (poolState without its internal replay maps). */
    private static function totals(PDO $pdo, ?int $branchScope): array
    {
        $state = self::poolState($pdo, $branchScope);
        unset($state['_pools'], $state['_snapshot_by_id']);
        return $state;
    }

    private static function payload(array $row, ?array $snapshot = null, bool $replay = false): array
    {
        $riyal = (float)$row['riyal_amount'];
        $rs = (float)$row['rs_amount'];
        // Stored snapshot first; $snapshot is the replay-derived
        // figure for a legacy sale migration 049 has not filled.
        $rateSnapshot = ($row['avg_cost_rate_snapshot'] ?? null) !== null
            ? round((float)$row['avg_cost_rate_snapshot'], 4)
            : ($snapshot['avg_cost_rate_snapshot'] ?? null);
        $costSnapshot = ($row['cost_rs_snapshot'] ?? null) !== null
            ? round((float)$row['cost_rs_snapshot'], 2)
            : ($snapshot['cost_rs_snapshot'] ?? null);
        $profitSnapshot = ($row['profit_rs_snapshot'] ?? null) !== null
            ? round((float)$row['profit_rs_snapshot'], 2)
            : ($snapshot['profit_rs_snapshot'] ?? null);
        return [
            'id' => (int)$row['id'],
            'branch_id' => (int)$row['branch_id'],
            'branch_name' => $row['branch_name'] ?? null,
            'type' => $row['type'],
            'riyal_amount' => $riyal,
            'rate' => (float)$row['rate'],
            'rs_amount' => $rs,
            // Per-sale profit locked at sale time (R-03); a VOID
            // sale keeps its snapshot fields but shows no profit.
            'profit' => $row['type'] === 'SOLD' && $row['status'] === 'ACTIVE'
                ? $profitSnapshot
                : null,
            'avg_cost_rate_snapshot' => $row['type'] === 'SOLD' ? $rateSnapshot : null,
            'cost_rs_snapshot' => $row['type'] === 'SOLD' ? $costSnapshot : null,
            'profit_rs_snapshot' => $row['type'] === 'SOLD' ? $profitSnapshot : null,
            'txn_date' => $row['txn_date'],
            'note' => $row['note'],
            // Auto rows (migration 045) link back to the approved
            // form request/order; pre-045 auto rows are recognised
            // by their deterministic idempotency key prefix.
            'source_request_id' => isset($row['source_request_id']) && $row['source_request_id'] !== null
                ? (int)$row['source_request_id'] : null,
            'source_order_id' => isset($row['source_order_id']) && $row['source_order_id'] !== null
                ? (int)$row['source_order_id'] : null,
            'is_auto' => (isset($row['source_request_id']) && $row['source_request_id'] !== null)
                || str_starts_with((string)($row['idempotency_key'] ?? ''), 'hawala-form-request-'),
            'status' => $row['status'],
            'created_by_name' => $row['created_by_name'] ?? null,
            'idempotent_replay' => $replay,
        ];
    }

    /** GET /api/hawala/riyal (ADMIN only) */
    public function index(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $pdo = Database::getConnection();

        if (!self::tablesExist($pdo)) {
            Response::error('Riyal section is not set up on this server yet. Please run migration 043 first.', 409);
            return;
        }

        // B-07: strict branch_id ('1abc' used to filter branch 1,
        // 'abc' branch 0); 'all' keeps the unfiltered list.
        [$branchOk, $branchScope] = InputValidation::branchId($request->query('branch_id'), true);
        if (!$branchOk) {
            Response::error('branch_id must be a valid branch number or all.', 422);
            return;
        }
        $limit = max(1, min(500, (int)$request->query('limit', 100)));
        $offset = max(0, (int)$request->query('offset', 0));

        $where = ' WHERE 1=1';
        $bindings = [];
        if ($branchScope !== null) {
            $where .= ' AND t.branch_id = :branch_scope';
            $bindings[':branch_scope'] = $branchScope;
        }
        // Same date filter as the Hawala page, when given.
        $dateFromRaw = trim((string)$request->query('date_from', ''));
        $dateToRaw = trim((string)$request->query('date_to', ''));
        $dateFrom = $dateFromRaw === '' ? null : self::parseDate($dateFromRaw);
        $dateTo = $dateToRaw === '' ? null : self::parseDate($dateToRaw);
        if (($dateFromRaw !== '' && $dateFrom === null)
            || ($dateToRaw !== '' && $dateTo === null)
            || ($dateFrom !== null && $dateTo !== null && $dateFrom > $dateTo)) {
            Response::error('Date filter must use valid dates (YYYY-MM-DD), start on or before end.', 422);
            return;
        }
        if ($dateFrom !== null) {
            $where .= ' AND t.txn_date >= :date_from';
            $bindings[':date_from'] = $dateFrom;
        }
        if ($dateTo !== null) {
            $where .= ' AND t.txn_date <= :date_to';
            $bindings[':date_to'] = $dateTo;
        }

        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM riyal_transactions t" . $where);
        $countStmt->execute($bindings);
        $total = (int)$countStmt->fetchColumn();

        $stmt = $pdo->prepare(
            "SELECT t.*, b.name AS branch_name, u.name AS created_by_name
             FROM riyal_transactions t
             LEFT JOIN branches b ON b.id = t.branch_id
             LEFT JOIN users u ON u.id = t.created_by"
            . $where .
            " ORDER BY t.txn_date DESC, t.id DESC LIMIT :limit OFFSET :offset"
        );
        foreach ($bindings as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        // Summary is all-time for the branch scope (balance/profit
        // are positions, not range activity); the list above is
        // date-filtered when the page filter is set.
        $state = self::poolState($pdo, $branchScope);
        $snapshotById = $state['_snapshot_by_id'];
        unset($state['_pools'], $state['_snapshot_by_id']);
        $summary = $state;
        $rows = array_map(
            static fn($r) => self::payload($r, $snapshotById[(int)$r['id']] ?? null),
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );

        Response::success($rows, '', 200, [
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'summary' => $summary,
        ]);
    }

    /** POST /api/hawala/riyal (ADMIN only) */
    public function store(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $idempotencyKey = Idempotency::requireKey($request, 'record a Riyal entry');
        $idempotencyHash = Idempotency::requestHash(
            ['scope' => 'riyal_transaction', 'user_id' => (int)$session['userId']],
            $request->body()
        );
        $pdo = Database::getConnection();

        if (!self::tablesExist($pdo)) {
            Response::error('Riyal section is not set up on this server yet. Please run migration 043 first.', 409);
            return;
        }
        if ($idempotencyKey !== null) {
            $existing = self::findByKey($pdo, $idempotencyKey);
            if ($existing) {
                Idempotency::assertHashMatches($existing['idempotency_request_hash'] ?? null, $idempotencyHash);
                $snapshot = self::poolState($pdo, null)['_snapshot_by_id'][(int)$existing['id']] ?? null;
                Response::success(self::payload($existing, $snapshot, true), 'Riyal entry already recorded. Returning the original entry.', 200);
                return;
            }
        }

        $type = strtoupper(trim((string)$request->body('type', '')));
        $riyalAmount = round((float)$request->body('riyal_amount', 0), 2);
        $rate = round((float)$request->body('rate', 0), 4);
        $today = date('Y-m-d');
        $txnDate = self::parseDate($request->body('txn_date', $today));
        $note = trim((string)$request->body('note', '')) ?: null;
        $branchId = (int)$session['branchId'];
        // B-07: strict branch_id ('1abc'/array used to cast to 1).
        [$branchOk, $requestedBranch] = InputValidation::branchId($request->body('branch_id'));
        if (!$branchOk) {
            Response::error('branch_id must be a valid branch number.', 422);
            return;
        }
        if ($requestedBranch !== null) {
            $branchId = $requestedBranch;
        }

        if (!in_array($type, ['RECEIVED', 'SOLD'], true)) {
            Response::error('Choose whether Riyal was received or sold.', 422);
            return;
        }
        if ($riyalAmount <= 0) {
            Response::error('Enter the Riyal amount.', 422);
            return;
        }
        if ($rate <= 0 || $rate > 1000) {
            Response::error('Enter the rate in Rs. per Riyal, e.g. 74.50.', 422);
            return;
        }
        if ($txnDate === null || $txnDate > $today) {
            Response::error('Enter a valid date, today or earlier.', 422);
            return;
        }
        $rsAmount = round($riyalAmount * $rate, 2);

        Database::beginTransaction();
        try {
            // Serialize Riyal writes so the balance check for a
            // sale can never race another sale/receipt/void.
            $lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 10)');
            $lockStmt->execute(['riyal_transactions']);
            if ((int)$lockStmt->fetchColumn() !== 1) {
                throw new \RuntimeException('Riyal record is busy with another entry. Please retry.');
            }

            $rateSnapshot = null;
            $costSnapshot = null;
            $profitSnapshot = null;
            if ($type === 'SOLD') {
                $state = self::poolState($pdo, $branchId);
                $balance = $state['balance_riyal'];
                if ($riyalAmount > $balance + 0.004) {
                    Database::rollBack();
                    Response::error(
                        'Cannot sell ' . number_format($riyalAmount, 2)
                        . ' Riyal: only ' . number_format(max(0, $balance), 2)
                        . ' Riyal is in balance. Record the Riyal received first. Nothing was recorded.',
                        422
                    );
                    return;
                }
                // R-03: lock this sale's cost/profit at the pool
                // moving average as it stands now, under the same
                // lock as the balance check. Later receipts move
                // the pool for future sales only.
                $pool = $state['_pools'][$branchId]
                    ?? ['balance_riyal' => 0.0, 'pool_cost_rs' => 0.0];
                $rateSnapshot = ($pool['balance_riyal'] > 0 && $pool['pool_cost_rs'] > 0)
                    ? round($pool['pool_cost_rs'] / $pool['balance_riyal'], 4)
                    : ($state['received_avg_rate'] > 0
                        ? $state['received_avg_rate']
                        : $rate);
                $costSnapshot = round($riyalAmount * $rateSnapshot, 2);
                $profitSnapshot = round($rsAmount - $costSnapshot, 2);
            }

            if (self::snapshotColumnsExist($pdo)) {
                $stmt = $pdo->prepare(
                    "INSERT INTO riyal_transactions
                        (branch_id, type, riyal_amount, rate, rs_amount,
                         avg_cost_rate_snapshot, cost_rs_snapshot, profit_rs_snapshot,
                         txn_date, note, created_by, idempotency_key,
                         idempotency_request_hash)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt->execute([
                    $branchId, $type, $riyalAmount, $rate, $rsAmount,
                    $rateSnapshot, $costSnapshot, $profitSnapshot,
                    $txnDate, $note, (int)$session['userId'],
                    $idempotencyKey, $idempotencyKey !== null ? $idempotencyHash : null,
                ]);
            } else {
                // Code deployed before migration 049: record as
                // before; the migration backfill locks the profit.
                $stmt = $pdo->prepare(
                    "INSERT INTO riyal_transactions
                        (branch_id, type, riyal_amount, rate, rs_amount, txn_date, note,
                         created_by, idempotency_key, idempotency_request_hash)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt->execute([
                    $branchId, $type, $riyalAmount, $rate, $rsAmount, $txnDate, $note,
                    (int)$session['userId'],
                    $idempotencyKey, $idempotencyKey !== null ? $idempotencyHash : null,
                ]);
            }
            $id = (int)$pdo->lastInsertId();

            Auth::logAudit(
                (int)$session['userId'],
                $type === 'RECEIVED' ? 'CREATE_RIYAL_RECEIVED' : 'CREATE_RIYAL_SOLD',
                'Wadi-AL-Maidan Group',
                $id,
                ($type === 'RECEIVED' ? 'Received ' : 'Sold ')
                . number_format($riyalAmount, 2) . ' Riyal at Rs. '
                . number_format($rate, 4) . ' per Riyal = Rs. '
                . number_format($rsAmount, 2)
                . ($type === 'SOLD'
                    ? ' (cost Rs. ' . number_format((float)$costSnapshot, 2)
                      . ' at pool average Rs. ' . number_format((float)$rateSnapshot, 4)
                      . ', locked profit Rs. ' . number_format((float)$profitSnapshot, 2) . ')'
                    : ''),
                $request->getClientIp()
            );
            Database::commit();
        } catch (\PDOException $e) {
            Database::rollBack();
            if ($idempotencyKey !== null
                && ((string)$e->getCode() === '23000' || str_contains($e->getMessage(), '1062'))) {
                $existing = self::findByKey($pdo, $idempotencyKey);
                if ($existing) {
                    Idempotency::assertHashMatches($existing['idempotency_request_hash'] ?? null, $idempotencyHash);
                    $snapshot = self::poolState($pdo, null)['_snapshot_by_id'][(int)$existing['id']] ?? null;
                    Response::success(self::payload($existing, $snapshot, true), 'Riyal entry already recorded. Returning the original entry.', 200);
                    return;
                }
            }
            throw $e;
        }

        $rowStmt = $pdo->prepare("SELECT * FROM riyal_transactions WHERE id = ?");
        $rowStmt->execute([$id]);
        $row = $rowStmt->fetch(PDO::FETCH_ASSOC);
        $snapshot = ($type === 'SOLD' && ($row['profit_rs_snapshot'] ?? null) === null)
            ? (self::poolState($pdo, $branchId)['_snapshot_by_id'][(int)$row['id']] ?? null)
            : null;
        Response::success(
            self::payload($row, $snapshot),
            $type === 'RECEIVED' ? 'Riyal received recorded.' : 'Riyal sale recorded.',
            201
        );
    }

    /** POST /api/hawala/riyal/{id}/void (ADMIN only) */
    public function void(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $pdo = Database::getConnection();
        $id = (int)($params['id'] ?? 0);
        $reason = trim((string)$request->body('reason', '')) ?: null;

        if (!self::tablesExist($pdo)) {
            Response::error('Riyal section is not set up on this server yet. Please run migration 043 first.', 409);
            return;
        }

        Database::beginTransaction();
        try {
            $lockStmt = $pdo->prepare('SELECT GET_LOCK(?, 10)');
            $lockStmt->execute(['riyal_transactions']);
            if ((int)$lockStmt->fetchColumn() !== 1) {
                throw new \RuntimeException('Riyal record is busy with another entry. Please retry.');
            }
            $stmt = $pdo->prepare("SELECT * FROM riyal_transactions WHERE id = ? FOR UPDATE");
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                Database::rollBack();
                Response::error('Riyal entry not found.', 404);
                return;
            }
            if ($row['status'] === 'VOID') {
                Database::rollBack();
                Response::error('This Riyal entry is already void.', 409);
                return;
            }
            // Voiding a receipt must not push the balance negative
            // (Riyal already sold against it).
            if ($row['type'] === 'RECEIVED') {
                $balance = self::totals($pdo, (int)$row['branch_id'])['balance_riyal'];
                if ((float)$row['riyal_amount'] > $balance + 0.004) {
                    Database::rollBack();
                    Response::error(
                        'Cannot void this receipt: Riyal from it has already been sold. '
                        . 'Void the sale first. Nothing was changed.',
                        409
                    );
                    return;
                }
            }
            $upd = $pdo->prepare(
                "UPDATE riyal_transactions
                 SET status = 'VOID', void_reason = ?, voided_by = ?, voided_at = NOW()
                 WHERE id = ?"
            );
            $upd->execute([$reason, (int)$session['userId'], $id]);
            Auth::logAudit(
                (int)$session['userId'],
                'VOID_RIYAL_TRANSACTION',
                'Wadi-AL-Maidan Group',
                $id,
                'Voided Riyal ' . $row['type'] . ' entry of '
                . number_format((float)$row['riyal_amount'], 2) . ' Riyal'
                . ($reason ? ": {$reason}" : ''),
                $request->getClientIp()
            );
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        Response::success(['id' => $id, 'status' => 'VOID'], 'Riyal entry voided.');
    }
}
