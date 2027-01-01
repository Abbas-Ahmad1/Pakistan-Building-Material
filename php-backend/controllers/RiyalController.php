<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Idempotency;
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
 * Profit method: weighted average cost of all ACTIVE received
 * Riyal (total received Rs. / total received Riyal). Each sale's
 * profit = sold Rs. - sold Riyal x average cost rate. Selling more
 * Riyal than the ACTIVE balance is blocked. ADMIN only on every
 * endpoint (profit position is the owner's, like General Udhaar).
 *
 * The cash drawer is deliberately NOT touched: how Riyal sale cash
 * enters the drawer is an owner decision not yet made.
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

    /** ACTIVE totals for a branch scope (null = all branches). */
    private static function totals(PDO $pdo, ?int $branchScope): array
    {
        $scopeSql = $branchScope !== null ? ' AND branch_id = ?' : '';
        $bindings = $branchScope !== null ? [$branchScope] : [];
        $stmt = $pdo->prepare(
            "SELECT type,
                    COALESCE(SUM(riyal_amount), 0) AS riyal_total,
                    COALESCE(SUM(rs_amount), 0) AS rs_total,
                    COUNT(*) AS cnt
             FROM riyal_transactions
             WHERE status = 'ACTIVE'" . $scopeSql . "
             GROUP BY type"
        );
        $stmt->execute($bindings);
        $out = [
            'received_riyal' => 0.0, 'received_rs' => 0.0, 'received_count' => 0,
            'sold_riyal' => 0.0, 'sold_rs' => 0.0, 'sold_count' => 0,
        ];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($row['type'] === 'RECEIVED') {
                $out['received_riyal'] = round((float)$row['riyal_total'], 2);
                $out['received_rs'] = round((float)$row['rs_total'], 2);
                $out['received_count'] = (int)$row['cnt'];
            } elseif ($row['type'] === 'SOLD') {
                $out['sold_riyal'] = round((float)$row['riyal_total'], 2);
                $out['sold_rs'] = round((float)$row['rs_total'], 2);
                $out['sold_count'] = (int)$row['cnt'];
            }
        }
        $out['balance_riyal'] = round($out['received_riyal'] - $out['sold_riyal'], 2);
        $out['avg_cost_rate'] = $out['received_riyal'] > 0
            ? round($out['received_rs'] / $out['received_riyal'], 4)
            : 0.0;
        $out['total_profit'] = round(
            $out['sold_rs'] - $out['sold_riyal'] * $out['avg_cost_rate'],
            2
        );
        return $out;
    }

    private static function payload(array $row, float $avgCostRate, bool $replay = false): array
    {
        $riyal = (float)$row['riyal_amount'];
        $rs = (float)$row['rs_amount'];
        return [
            'id' => (int)$row['id'],
            'branch_id' => (int)$row['branch_id'],
            'branch_name' => $row['branch_name'] ?? null,
            'type' => $row['type'],
            'riyal_amount' => $riyal,
            'rate' => (float)$row['rate'],
            'rs_amount' => $rs,
            // Per-sale profit at the current weighted average cost.
            'profit' => $row['type'] === 'SOLD' && $row['status'] === 'ACTIVE'
                ? round($rs - $riyal * $avgCostRate, 2)
                : null,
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

        $branchScope = null;
        if ($request->query('branch_id') !== null && $request->query('branch_id') !== ''
            && $request->query('branch_id') !== 'all') {
            $branchScope = (int)$request->query('branch_id');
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
        $summary = self::totals($pdo, $branchScope);
        $rows = array_map(
            static fn($r) => self::payload($r, $summary['avg_cost_rate']),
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
                $avg = self::totals($pdo, null)['avg_cost_rate'];
                Response::success(self::payload($existing, $avg, true), 'Riyal entry already recorded. Returning the original entry.', 200);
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
        $requestedBranch = $request->body('branch_id');
        if ($requestedBranch !== null && $requestedBranch !== '') {
            $branchId = (int)$requestedBranch;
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

            if ($type === 'SOLD') {
                $balance = self::totals($pdo, $branchId)['balance_riyal'];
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
            }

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
            $id = (int)$pdo->lastInsertId();

            Auth::logAudit(
                (int)$session['userId'],
                $type === 'RECEIVED' ? 'CREATE_RIYAL_RECEIVED' : 'CREATE_RIYAL_SOLD',
                'Wadi-AL-Maidan Group',
                $id,
                ($type === 'RECEIVED' ? 'Received ' : 'Sold ')
                . number_format($riyalAmount, 2) . ' Riyal at Rs. '
                . number_format($rate, 4) . ' per Riyal = Rs. '
                . number_format($rsAmount, 2),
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
                    $avg = self::totals($pdo, null)['avg_cost_rate'];
                    Response::success(self::payload($existing, $avg, true), 'Riyal entry already recorded. Returning the original entry.', 200);
                    return;
                }
            }
            throw $e;
        }

        $rowStmt = $pdo->prepare("SELECT * FROM riyal_transactions WHERE id = ?");
        $rowStmt->execute([$id]);
        $row = $rowStmt->fetch(PDO::FETCH_ASSOC);
        $avg = self::totals($pdo, $branchId)['avg_cost_rate'];
        Response::success(
            self::payload($row, $avg),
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
