<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\CustomerPaymentService;
use App\Core\Database;
use App\Core\Idempotency;
use App\Core\Request;
use App\Core\Response;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Stage 2B: customer opening receivables (pre-system khata debt).
 *
 * Rules implemented here:
 * - Create and void are ADMIN only. An ADMIN may act for any ACTIVE branch
 *   (multi-branch owner use case); the branch is explicit in the request and
 *   recorded in the audit log. Non-admin users may only list records for
 *   their session branch.
 * - Unknown original debt dates stay NULL. ordering_date is only the FIFO
 *   ordering/cutoff date: the real original_debt_date when the ADMIN
 *   supplies one, otherwise the entry date. It is exposed only as
 *   fifo_ordering_date and must never be shown as the original date.
 * - Creating a receivable increases customers.outstanding_balance in the
 *   same transaction. total_purchases is not changed, because the original
 *   sale happened before this system and must not be counted twice.
 * - Walk-in customers are rejected: opening debt must belong to a named
 *   customer, not the shared counter identity.
 * - Void requires a reason, is recorded in audit_logs inside the same
 *   transaction, and is only allowed before any settlement/allocation.
 */
class OpeningReceivablesController
{
    /**
     * POST /api/customers/{id}/opening-receivables (ADMIN only)
     */
    public function store(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        $customerId = self::positiveId($params['id'] ?? null);
        if ($customerId === null) {
            Response::error('Invalid customer ID.', 422);
            return;
        }

        $amountCents = self::parseAmountToCents($request->body('amount'));
        if ($amountCents === null || $amountCents <= 0) {
            Response::error('Amount must be greater than zero and have at most 2 decimal places.', 422);
            return;
        }

        $branchId = self::positiveId($request->body('branch_id'));
        if ($branchId === null) {
            Response::error('Branch ID is required and must be a positive integer.', 422);
            return;
        }

        $today = self::today();
        $originalDebtDate = self::optionalDate($request->body('original_debt_date'), $today);
        if ($originalDebtDate === false) {
            Response::error('Original debt date must be a valid date (YYYY-MM-DD) and must not be in the future.', 422);
            return;
        }
        // FIFO ordering only: real date when known, entry date when unknown.
        $orderingDate = $originalDebtDate ?? $today;

        $sourceReference = self::optionalText($request->body('source_reference'), 255);
        if ($sourceReference === false) {
            Response::error('Source reference must be text of at most 255 characters.', 422);
            return;
        }

        $notes = self::optionalText($request->body('notes'), 2000);
        if ($notes === false) {
            Response::error('Notes must be text of at most 2000 characters.', 422);
            return;
        }

        // F-19: a double-submit / retry must not double the opening
        // debt. Optional Idempotency-Key (generic idempotency_records,
        // same contract as branch transfers) replays the original
        // result; without a key, a repeated non-empty source_reference
        // for the same customer+branch is refused 409 below.
        $idempotencyKey = Idempotency::parseKey($request);
        $idempotencyHash = $idempotencyKey !== null
            ? Idempotency::requestHash(
                ['scope' => 'opening_receivable', 'user_id' => (int)$session['userId'], 'customer_id' => $customerId],
                $request->body()
            )
            : null;
        $pdo = Database::getConnection();
        if ($idempotencyKey !== null) {
            $record = Idempotency::findRecord($pdo, 'opening_receivable', $idempotencyKey, $idempotencyHash);
            if ($record !== null) {
                Idempotency::replayRecord($record, 'Opening debt already recorded. Returning the original entry.');
            }
        }
        Database::beginTransaction();

        try {
            $customerStmt = $pdo->prepare(
                'SELECT id, name, outstanding_balance, is_walk_in FROM customers WHERE id = ? FOR UPDATE'
            );
            $customerStmt->execute([$customerId]);
            $customer = $customerStmt->fetch(PDO::FETCH_ASSOC);

            if (!$customer) {
                self::fail(404, 'Customer not found.');
            }
            if ((int)$customer['is_walk_in'] === 1) {
                self::fail(422, 'Opening debt cannot be added to the walk-in customer. Select a named customer.');
            }

            $branchStmt = $pdo->prepare(
                'SELECT id, name, code, status FROM branches WHERE id = ? LOCK IN SHARE MODE'
            );
            $branchStmt->execute([$branchId]);
            $branch = $branchStmt->fetch(PDO::FETCH_ASSOC);

            if (!$branch) {
                self::fail(422, 'Selected branch does not exist.');
            }
            if (($branch['status'] ?? '') !== 'ACTIVE') {
                self::fail(422, 'Selected branch is not active.');
            }

            $idempotencyRecordId = $idempotencyKey !== null
                ? Idempotency::claim($pdo, 'opening_receivable', $idempotencyKey, $idempotencyHash, (int)$session['userId'])
                : null;

            if ($sourceReference !== null) {
                $dupStmt = $pdo->prepare(
                    'SELECT id FROM customer_opening_receivables
                     WHERE customer_id = ? AND branch_id = ?
                       AND source_reference = ? AND status <> \'VOID\'
                     LIMIT 1 FOR UPDATE'
                );
                $dupStmt->execute([$customerId, $branchId, $sourceReference]);
                if ($dupStmt->fetchColumn()) {
                    self::fail(409, 'An opening entry with this source reference already exists for this customer and branch. Void it first if it was entered by mistake.');
                }
            }

            $amount = self::centsToDecimal($amountCents);
            $insert = $pdo->prepare(
                'INSERT INTO customer_opening_receivables (
                    customer_id, branch_id, amount, settled_amount, status,
                    original_debt_date, ordering_date, source_reference, notes, created_by
                 ) VALUES (?, ?, ?, 0.00, \'OPEN\', ?, ?, ?, ?, ?)'
            );
            $insert->execute([
                $customerId,
                $branchId,
                $amount,
                $originalDebtDate,
                $orderingDate,
                $sourceReference,
                $notes,
                (int)$session['userId'],
            ]);
            $receivableId = (int)$pdo->lastInsertId();

            // Stage 2D: existing advance in this branch settles the new
            // opening debt immediately, oldest payment first. Only the
            // uncovered part increases the outstanding balance.
            $advance = CustomerPaymentService::consumeAdvance($pdo, $customerId, $branchId, [
                'type' => 'opening_receivable',
                'id' => $receivableId,
                'amount_cents' => $amountCents,
                'settled_cents' => 0,
                'remaining_cents' => $amountCents,
            ], (int)$session['userId']);
            $advanceAppliedCents = (int)round($advance['advance_applied'] * 100);

            $pdo->prepare(
                'UPDATE customers SET outstanding_balance = outstanding_balance + ? WHERE id = ?'
            )->execute([self::centsToDecimal($amountCents - $advanceAppliedCents), $customerId]);

            $newBalanceCents = self::decimalToCents((string)$customer['outstanding_balance'])
                + $amountCents - $advanceAppliedCents;

            self::insertAudit(
                $pdo,
                (int)$session['userId'],
                'CREATE_OPENING_RECEIVABLE',
                $receivableId,
                sprintf(
                    'Opening receivable #%d of Rs. %s for customer #%d (%s) at branch #%d (%s). Original debt date: %s.%s',
                    $receivableId,
                    number_format($amountCents / 100, 2),
                    $customerId,
                    (string)$customer['name'],
                    $branchId,
                    (string)$branch['name'],
                    $originalDebtDate ?? 'unknown',
                    ($sourceReference !== null ? ' Source reference: ' . $sourceReference . '.' : '')
                        . ($advanceAppliedCents > 0
                            ? sprintf(' Existing advance Rs. %s applied immediately.', number_format($advanceAppliedCents / 100, 2))
                            : '')
                ),
                $request->getClientIp()
            );

            $record = self::fetchRecord($pdo, $receivableId);
            $payload = [
                'opening_receivable' => $record,
                'customer_id' => $customerId,
                'new_balance' => $newBalanceCents / 100,
                'advance_applied' => $advance['advance_applied'],
                'advance_remaining' => $advance['advance_remaining'],
                'allocations' => $advance['allocations'],
            ];
            if ($idempotencyRecordId !== null) {
                Idempotency::complete($pdo, $idempotencyRecordId, 'opening_receivable', $receivableId, $payload);
            }
            Database::commit();

            Response::success($payload, 'Opening receivable created successfully.', 201);
        } catch (\Throwable $e) {
            Database::rollBack();
            if ($idempotencyKey !== null && Idempotency::isUniqueViolation($e)) {
                $record = Idempotency::findRecord($pdo, 'opening_receivable', $idempotencyKey, $idempotencyHash);
                if ($record !== null) {
                    Idempotency::replayRecord($record, 'Opening debt already recorded. Returning the original entry.');
                }
            }
            error_log('Failed to create opening receivable: ' . $e->getMessage());
            Response::error('Unable to create opening receivable. Please check details and try again.', 500);
        }
    }

    /**
     * GET /api/customers/{id}/opening-receivables
     *
     * ADMIN sees all branches (optional ?branch_id= filter). Non-admin
     * users only see their session branch.
     */
    public function index(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);

        $customerId = self::positiveId($params['id'] ?? null);
        if ($customerId === null) {
            Response::error('Invalid customer ID.', 422);
            return;
        }

        $isAdmin = (($session['role'] ?? '') === 'ADMIN');
        $requestedBranch = $request->query('branch_id');
        $branchFilter = null;

        if ($requestedBranch !== null && $requestedBranch !== '') {
            $branchFilter = self::positiveId($requestedBranch);
            if ($branchFilter === null) {
                Response::error('Branch ID must be a positive integer.', 422);
                return;
            }
        }

        if (!$isAdmin) {
            $sessionBranchId = (int)($session['branchId'] ?? 0);
            if ($branchFilter !== null && $branchFilter !== $sessionBranchId) {
                Response::error('Forbidden: You can only view opening receivables for your branch.', 403);
                return;
            }
            $branchFilter = $sessionBranchId;
        }

        $pdo = Database::getConnection();

        $customerStmt = $pdo->prepare('SELECT id FROM customers WHERE id = ?');
        $customerStmt->execute([$customerId]);
        if (!$customerStmt->fetch(PDO::FETCH_ASSOC)) {
            Response::error('Customer not found.', 404);
            return;
        }

        $sql = self::recordSelectSql() . ' WHERE r.customer_id = ?';
        $bindings = [$customerId];
        if ($branchFilter !== null) {
            $sql .= ' AND r.branch_id = ?';
            $bindings[] = $branchFilter;
        }
        $sql .= ' ORDER BY r.ordering_date ASC, r.id ASC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($bindings);
        $records = array_map(
            static fn(array $row): array => self::formatRecord($row),
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );

        $totalRemainingCents = 0;
        foreach ($records as $record) {
            $totalRemainingCents += (int)round($record['remaining_amount'] * 100);
        }

        Response::success($records, '', 200, [
            'summary' => [
                'count' => count($records),
                'total_remaining' => $totalRemainingCents / 100,
            ],
        ]);
    }

    /**
     * POST /api/customers/{id}/opening-receivables/{receivableId}/void (ADMIN only)
     */
    public function void(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        $customerId = self::positiveId($params['id'] ?? null);
        $receivableId = self::positiveId($params['receivableId'] ?? null);
        if ($customerId === null || $receivableId === null) {
            Response::error('Invalid customer or opening receivable ID.', 422);
            return;
        }

        $reason = self::optionalText($request->body('reason'), 1000);
        if ($reason === false || $reason === null) {
            Response::error('A reason is required to void an opening receivable.', 422);
            return;
        }

        $pdo = Database::getConnection();
        Database::beginTransaction();

        try {
            // Lock customer first, then receivable, matching the lock order
            // payment allocation will use, to reduce deadlock risk.
            $customerStmt = $pdo->prepare(
                'SELECT id, name, outstanding_balance FROM customers WHERE id = ? FOR UPDATE'
            );
            $customerStmt->execute([$customerId]);
            $customer = $customerStmt->fetch(PDO::FETCH_ASSOC);
            if (!$customer) {
                self::fail(404, 'Customer not found.');
            }

            $receivableStmt = $pdo->prepare(
                'SELECT id, customer_id, branch_id, amount, settled_amount, status
                 FROM customer_opening_receivables
                 WHERE id = ? AND customer_id = ? FOR UPDATE'
            );
            $receivableStmt->execute([$receivableId, $customerId]);
            $receivable = $receivableStmt->fetch(PDO::FETCH_ASSOC);
            if (!$receivable) {
                self::fail(404, 'Opening receivable not found for this customer.');
            }

            if ($receivable['status'] === 'VOID') {
                self::fail(409, 'This opening receivable has already been voided.');
            }
            if ($receivable['status'] !== 'OPEN' || self::decimalToCents((string)$receivable['settled_amount']) !== 0) {
                self::fail(409, 'Only an unsettled opening receivable can be voided.');
            }

            $allocationStmt = $pdo->prepare(
                'SELECT COUNT(*) FROM customer_payment_allocations WHERE opening_receivable_id = ?'
            );
            $allocationStmt->execute([$receivableId]);
            if ((int)$allocationStmt->fetchColumn() > 0) {
                self::fail(409, 'This opening receivable already has payment allocations and cannot be voided.');
            }

            $amountCents = self::decimalToCents((string)$receivable['amount']);
            $balanceCents = self::decimalToCents((string)$customer['outstanding_balance']);
            $newBalanceCents = $balanceCents - $amountCents;
            if ($newBalanceCents < 0) {
                // Never silently clamp: a negative result means the stored
                // balance does not include this receivable (or an advance /
                // earlier correction is involved) and needs manual review.
                self::fail(422, 'Voiding this receivable would make the customer balance negative. Please review the customer ledger first.');
            }

            $pdo->prepare(
                "UPDATE customer_opening_receivables SET status = 'VOID' WHERE id = ?"
            )->execute([$receivableId]);

            $pdo->prepare(
                'UPDATE customers SET outstanding_balance = outstanding_balance - ? WHERE id = ?'
            )->execute([self::centsToDecimal($amountCents), $customerId]);

            self::insertAudit(
                $pdo,
                (int)$session['userId'],
                'VOID_OPENING_RECEIVABLE',
                $receivableId,
                sprintf(
                    'Voided opening receivable #%d of Rs. %s for customer #%d (%s) at branch #%d. Reason: %s',
                    $receivableId,
                    number_format($amountCents / 100, 2),
                    $customerId,
                    (string)$customer['name'],
                    (int)$receivable['branch_id'],
                    $reason
                ),
                $request->getClientIp()
            );

            $record = self::fetchRecord($pdo, $receivableId);
            Database::commit();

            Response::success([
                'opening_receivable' => $record,
                'customer_id' => $customerId,
                'new_balance' => $newBalanceCents / 100,
            ], 'Opening receivable voided successfully.');
        } catch (\Throwable $e) {
            Database::rollBack();
            error_log('Failed to void opening receivable: ' . $e->getMessage());
            Response::error('Unable to void opening receivable. Please check details and try again.', 500);
        }
    }

    private static function recordSelectSql(): string
    {
        return 'SELECT r.id, r.customer_id, r.branch_id, b.name AS branch_name, b.code AS branch_code,
                       r.amount, r.settled_amount, r.remaining_amount, r.status,
                       r.original_debt_date, r.ordering_date, r.source_reference, r.notes,
                       r.created_by, r.created_at, r.updated_at
                FROM customer_opening_receivables r
                INNER JOIN branches b ON b.id = r.branch_id';
    }

    private static function fetchRecord(PDO $pdo, int $receivableId): array
    {
        $stmt = $pdo->prepare(self::recordSelectSql() . ' WHERE r.id = ?');
        $stmt->execute([$receivableId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return self::formatRecord($row ?: []);
    }

    private static function formatRecord(array $row): array
    {
        return [
            'id' => (int)($row['id'] ?? 0),
            'customer_id' => (int)($row['customer_id'] ?? 0),
            'branch_id' => (int)($row['branch_id'] ?? 0),
            'branch_name' => $row['branch_name'] ?? null,
            'branch_code' => $row['branch_code'] ?? null,
            'amount' => self::decimalToCents((string)($row['amount'] ?? '0')) / 100,
            'settled_amount' => self::decimalToCents((string)($row['settled_amount'] ?? '0')) / 100,
            'remaining_amount' => self::decimalToCents((string)($row['remaining_amount'] ?? '0')) / 100,
            'status' => $row['status'] ?? null,
            // NULL when the real date is unknown; never substitute ordering date.
            'original_debt_date' => $row['original_debt_date'] ?? null,
            // FIFO ordering/cutoff only. This is not the original debt date.
            'fifo_ordering_date' => $row['ordering_date'] ?? null,
            'source_reference' => $row['source_reference'] ?? null,
            'notes' => $row['notes'] ?? null,
            'created_by' => isset($row['created_by']) && $row['created_by'] !== null ? (int)$row['created_by'] : null,
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }

    private static function insertAudit(
        PDO $pdo,
        int $userId,
        string $action,
        int $recordId,
        string $details,
        string $ip
    ): void {
        // Direct insert (not Auth::logAudit) so an audit failure rolls back
        // the financial change instead of being silently swallowed.
        $stmt = $pdo->prepare(
            'INSERT INTO audit_logs (user_id, action, module, record_id, details, ip_address)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$userId, $action, 'Customers', $recordId, $details, substr($ip, 0, 45)]);
    }

    private static function fail(int $status, string $message): void
    {
        Database::rollBack();
        Response::error($message, $status);
    }

    private static function positiveId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && preg_match('/^[1-9][0-9]*$/', trim($value)) === 1) {
            return (int)trim($value);
        }
        return null;
    }

    /**
     * Parse a money amount into integer cents without float arithmetic.
     * Accepts int, float with at most 2 decimal places, or a decimal string.
     * Returns null for anything else or beyond DECIMAL(14,2).
     */
    private static function parseAmountToCents(mixed $value): ?int
    {
        if (is_int($value)) {
            if ($value > 999999999999) {
                return null;
            }
            return $value * 100;
        }

        if (is_float($value)) {
            if (!is_finite($value)) {
                return null;
            }
            $cents = (int)round($value * 100);
            if (abs($value * 100 - $cents) > 0.000001) {
                return null;
            }
            return abs($cents) <= 99999999999999 ? $cents : null;
        }

        if (is_string($value)) {
            $value = trim($value);
            if (preg_match('/^([0-9]{1,12})(?:\.([0-9]{1,2}))?$/', $value, $m) !== 1) {
                return null;
            }
            $cents = ((int)$m[1]) * 100;
            if (isset($m[2]) && $m[2] !== '') {
                $cents += (int)str_pad($m[2], 2, '0');
            }
            return $cents;
        }

        return null;
    }

    /** Parse a signed DECIMAL string from MySQL into integer cents. */
    private static function decimalToCents(string $value): int
    {
        $value = trim($value);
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

    private static function centsToDecimal(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $abs = abs($cents);
        return sprintf('%s%d.%02d', $sign, intdiv($abs, 100), $abs % 100);
    }

    /**
     * @return string|null|false Valid Y-m-d date, null when omitted/empty,
     *                           false when invalid or in the future.
     */
    private static function optionalDate(mixed $value, string $today): string|null|false
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            return false;
        }
        $value = trim($value);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            return false;
        }
        if ($value > $today) {
            return false;
        }
        return $value;
    }

    /**
     * @return string|null|false Trimmed text, null when omitted/empty,
     *                           false when not text or too long.
     */
    private static function optionalText(mixed $value, int $maxLength): string|null|false
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return false;
        }
        $text = trim((string)$value);
        if ($text === '') {
            return null;
        }
        $length = function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);
        return $length <= $maxLength ? $text : false;
    }

    private static function today(): string
    {
        $config = require __DIR__ . '/../config/config.php';
        $timezone = is_array($config) && !empty($config['timezone'])
            ? (string)$config['timezone']
            : 'Asia/Karachi';
        try {
            $zone = new DateTimeZone($timezone);
        } catch (\Throwable $e) {
            $zone = new DateTimeZone('Asia/Karachi');
        }
        return (new DateTimeImmutable('now', $zone))->format('Y-m-d');
    }
}
