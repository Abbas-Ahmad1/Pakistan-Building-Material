<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\SupplierPaymentService;
use App\Core\Database;
use App\Core\Idempotency;
use App\Core\Request;
use App\Core\Response;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Stage 2B: supplier opening payables (pre-system vendor debt).
 *
 * Rules implemented here:
 * - Create, list and void are ADMIN only (Batch 2 audit item 25: supplier
 *   opening payables are owner-level debt figures a cashier must not see,
 *   not even for the session branch). An ADMIN may act for any ACTIVE
 *   branch (multi-branch owner use case); the branch is explicit in the
 *   request and recorded in the audit log.
 * - Unknown original debt dates stay NULL. ordering_date is only the FIFO
 *   ordering/cutoff date: the real original_debt_date when the ADMIN
 *   supplies one, otherwise the entry date. It is exposed only as
 *   fifo_ordering_date and must never be shown as the original date.
 * - Creating a payable increases suppliers.payable_balance in the
 *   same transaction. total_purchases is not changed, because the original
 *   purchase happened before this system and must not be counted twice.
 * - 
 * - Void requires a reason, is recorded in audit_logs inside the same
 *   transaction, and is only allowed before any settlement/allocation.
 */
class OpeningPayablesController
{
    /**
     * POST /api/suppliers/{id}/opening-payables (ADMIN only)
     */
    public function store(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        $supplierId = self::positiveId($params['id'] ?? null);
        if ($supplierId === null) {
            Response::error('Invalid supplier ID.', 422);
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
        // for the same supplier+branch is refused 409 below.
        $idempotencyKey = Idempotency::parseKey($request);
        $idempotencyHash = $idempotencyKey !== null
            ? Idempotency::requestHash(
                ['scope' => 'opening_payable', 'user_id' => (int)$session['userId'], 'supplier_id' => $supplierId],
                $request->body()
            )
            : null;
        $pdo = Database::getConnection();
        if ($idempotencyKey !== null) {
            $record = Idempotency::findRecord($pdo, 'opening_payable', $idempotencyKey, $idempotencyHash);
            if ($record !== null) {
                Idempotency::replayRecord($record, 'Opening debt already recorded. Returning the original entry.');
            }
        }
        Database::beginTransaction();

        try {
            $supplierStmt = $pdo->prepare(
                'SELECT id, name, company, payable_balance FROM suppliers WHERE id = ? FOR UPDATE'
            );
            $supplierStmt->execute([$supplierId]);
            $supplier = $supplierStmt->fetch(PDO::FETCH_ASSOC);

            if (!$supplier) {
                self::fail(404, 'Supplier not found.');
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
                ? Idempotency::claim($pdo, 'opening_payable', $idempotencyKey, $idempotencyHash, (int)$session['userId'])
                : null;

            if ($sourceReference !== null) {
                $dupStmt = $pdo->prepare(
                    'SELECT id FROM supplier_opening_payables
                     WHERE supplier_id = ? AND branch_id = ?
                       AND source_reference = ? AND status <> \'VOID\'
                     LIMIT 1 FOR UPDATE'
                );
                $dupStmt->execute([$supplierId, $branchId, $sourceReference]);
                if ($dupStmt->fetchColumn()) {
                    self::fail(409, 'An opening entry with this source reference already exists for this supplier and branch. Void it first if it was entered by mistake.');
                }
            }

            $amount = self::centsToDecimal($amountCents);
            $insert = $pdo->prepare(
                'INSERT INTO supplier_opening_payables (
                    supplier_id, branch_id, amount, settled_amount, status,
                    original_debt_date, ordering_date, source_reference, notes, created_by
                 ) VALUES (?, ?, ?, 0.00, \'OPEN\', ?, ?, ?, ?, ?)'
            );
            $insert->execute([
                $supplierId,
                $branchId,
                $amount,
                $originalDebtDate,
                $orderingDate,
                $sourceReference,
                $notes,
                (int)$session['userId'],
            ]);
            $payableId = (int)$pdo->lastInsertId();

            // Stage 2D: existing advance in this branch settles the new
            // opening debt immediately, oldest payment first. Only the
            // uncovered part increases the outstanding balance.
            $advance = SupplierPaymentService::consumeAdvance($pdo, $supplierId, $branchId, [
                'type' => 'opening_payable',
                'id' => $payableId,
                'amount_cents' => $amountCents,
                'settled_cents' => 0,
                'remaining_cents' => $amountCents,
            ], (int)$session['userId']);
            $advanceAppliedCents = (int)round($advance['advance_applied'] * 100);

            $pdo->prepare(
                'UPDATE suppliers SET payable_balance = payable_balance + ? WHERE id = ?'
            )->execute([self::centsToDecimal($amountCents - $advanceAppliedCents), $supplierId]);

            $newBalanceCents = self::decimalToCents((string)$supplier['payable_balance'])
                + $amountCents - $advanceAppliedCents;

            self::insertAudit(
                $pdo,
                (int)$session['userId'],
                'CREATE_OPENING_PAYABLE',
                $payableId,
                sprintf(
                    'Opening payable #%d of Rs. %s for supplier #%d (%s) at branch #%d (%s). Original debt date: %s.%s',
                    $payableId,
                    number_format($amountCents / 100, 2),
                    $supplierId,
                    (string)$supplier['company'],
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

            $record = self::fetchRecord($pdo, $payableId);
            $payload = [
                'opening_payable' => $record,
                'supplier_id' => $supplierId,
                'new_balance' => $newBalanceCents / 100,
                'advance_applied' => $advance['advance_applied'],
                'advance_remaining' => $advance['advance_remaining'],
                'allocations' => $advance['allocations'],
            ];
            if ($idempotencyRecordId !== null) {
                Idempotency::complete($pdo, $idempotencyRecordId, 'opening_payable', $payableId, $payload);
            }
            Database::commit();

            Response::success($payload, 'Opening payable created successfully.', 201);
        } catch (\Throwable $e) {
            Database::rollBack();
            if ($idempotencyKey !== null && Idempotency::isUniqueViolation($e)) {
                $record = Idempotency::findRecord($pdo, 'opening_payable', $idempotencyKey, $idempotencyHash);
                if ($record !== null) {
                    Idempotency::replayRecord($record, 'Opening debt already recorded. Returning the original entry.');
                }
            }
            error_log('Failed to create opening payable: ' . $e->getMessage());
            Response::error('Unable to create opening payable. Please check details and try again.', 500);
        }
    }

    /**
     * GET /api/suppliers/{id}/opening-payables (ADMIN only)
     *
     * ADMIN sees all branches (optional ?branch_id= filter). Cashiers get
     * 403: supplier opening payables are not cashier-visible (item 25).
     */
    public function index(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        $supplierId = self::positiveId($params['id'] ?? null);
        if ($supplierId === null) {
            Response::error('Invalid supplier ID.', 422);
            return;
        }

        $requestedBranch = $request->query('branch_id');
        $branchFilter = null;

        if ($requestedBranch !== null && $requestedBranch !== '') {
            $branchFilter = self::positiveId($requestedBranch);
            if ($branchFilter === null) {
                Response::error('Branch ID must be a positive integer.', 422);
                return;
            }
        }

        $pdo = Database::getConnection();

        $supplierStmt = $pdo->prepare('SELECT id FROM suppliers WHERE id = ?');
        $supplierStmt->execute([$supplierId]);
        if (!$supplierStmt->fetch(PDO::FETCH_ASSOC)) {
            Response::error('Supplier not found.', 404);
            return;
        }

        $sql = self::recordSelectSql() . ' WHERE r.supplier_id = ?';
        $bindings = [$supplierId];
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
     * POST /api/suppliers/{id}/opening-payables/{payableId}/void (ADMIN only)
     */
    public function void(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        $supplierId = self::positiveId($params['id'] ?? null);
        $payableId = self::positiveId($params['payableId'] ?? null);
        if ($supplierId === null || $payableId === null) {
            Response::error('Invalid supplier or opening payable ID.', 422);
            return;
        }

        $reason = self::optionalText($request->body('reason'), 1000);
        if ($reason === false || $reason === null) {
            Response::error('A reason is required to void an opening payable.', 422);
            return;
        }

        $pdo = Database::getConnection();
        Database::beginTransaction();

        try {
            // Lock supplier first, then payable, matching the lock order
            // payment allocation will use, to reduce deadlock risk.
            $supplierStmt = $pdo->prepare(
                'SELECT id, name, company, payable_balance FROM suppliers WHERE id = ? FOR UPDATE'
            );
            $supplierStmt->execute([$supplierId]);
            $supplier = $supplierStmt->fetch(PDO::FETCH_ASSOC);
            if (!$supplier) {
                self::fail(404, 'Supplier not found.');
            }

            $payableStmt = $pdo->prepare(
                'SELECT id, supplier_id, branch_id, amount, settled_amount, status
                 FROM supplier_opening_payables
                 WHERE id = ? AND supplier_id = ? FOR UPDATE'
            );
            $payableStmt->execute([$payableId, $supplierId]);
            $payable = $payableStmt->fetch(PDO::FETCH_ASSOC);
            if (!$payable) {
                self::fail(404, 'Opening payable not found for this supplier.');
            }

            if ($payable['status'] === 'VOID') {
                self::fail(409, 'This opening payable has already been voided.');
            }
            if ($payable['status'] !== 'OPEN' || self::decimalToCents((string)$payable['settled_amount']) !== 0) {
                self::fail(409, 'Only an unsettled opening payable can be voided.');
            }

            $allocationStmt = $pdo->prepare(
                'SELECT COUNT(*) FROM supplier_payment_allocations WHERE opening_payable_id = ?'
            );
            $allocationStmt->execute([$payableId]);
            if ((int)$allocationStmt->fetchColumn() > 0) {
                self::fail(409, 'This opening payable already has payment allocations and cannot be voided.');
            }

            $amountCents = self::decimalToCents((string)$payable['amount']);
            $balanceCents = self::decimalToCents((string)$supplier['payable_balance']);
            $newBalanceCents = $balanceCents - $amountCents;
            if ($newBalanceCents < 0) {
                // Never silently clamp: a negative result means the stored
                // balance does not include this payable (or an advance /
                // earlier correction is involved) and needs manual review.
                self::fail(422, 'Voiding this payable would make the supplier balance negative. Please review the supplier ledger first.');
            }

            $pdo->prepare(
                "UPDATE supplier_opening_payables SET status = 'VOID' WHERE id = ?"
            )->execute([$payableId]);

            $pdo->prepare(
                'UPDATE suppliers SET payable_balance = payable_balance - ? WHERE id = ?'
            )->execute([self::centsToDecimal($amountCents), $supplierId]);

            self::insertAudit(
                $pdo,
                (int)$session['userId'],
                'VOID_OPENING_PAYABLE',
                $payableId,
                sprintf(
                    'Voided opening payable #%d of Rs. %s for supplier #%d (%s) at branch #%d. Reason: %s',
                    $payableId,
                    number_format($amountCents / 100, 2),
                    $supplierId,
                    (string)$supplier['company'],
                    (int)$payable['branch_id'],
                    $reason
                ),
                $request->getClientIp()
            );

            $record = self::fetchRecord($pdo, $payableId);
            Database::commit();

            Response::success([
                'opening_payable' => $record,
                'supplier_id' => $supplierId,
                'new_balance' => $newBalanceCents / 100,
            ], 'Opening payable voided successfully.');
        } catch (\Throwable $e) {
            Database::rollBack();
            error_log('Failed to void opening payable: ' . $e->getMessage());
            Response::error('Unable to void opening payable. Please check details and try again.', 500);
        }
    }

    private static function recordSelectSql(): string
    {
        return 'SELECT r.id, r.supplier_id, r.branch_id, b.name AS branch_name, b.code AS branch_code,
                       r.amount, r.settled_amount, r.remaining_amount, r.status,
                       r.original_debt_date, r.ordering_date, r.source_reference, r.notes,
                       r.created_by, r.created_at, r.updated_at
                FROM supplier_opening_payables r
                INNER JOIN branches b ON b.id = r.branch_id';
    }

    private static function fetchRecord(PDO $pdo, int $payableId): array
    {
        $stmt = $pdo->prepare(self::recordSelectSql() . ' WHERE r.id = ?');
        $stmt->execute([$payableId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return self::formatRecord($row ?: []);
    }

    private static function formatRecord(array $row): array
    {
        return [
            'id' => (int)($row['id'] ?? 0),
            'supplier_id' => (int)($row['supplier_id'] ?? 0),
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
        $stmt->execute([$userId, $action, 'Suppliers', $recordId, $details, substr($ip, 0, 45)]);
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
