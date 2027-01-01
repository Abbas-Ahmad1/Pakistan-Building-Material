<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Idempotency;
use App\Core\InputValidation;
use App\Core\Request;
use App\Core\Response;
use App\Core\SupplierPaymentException;
use App\Core\SupplierPaymentService;
use App\Core\SearchHelper;
use PDO;

class SuppliersController
{
    // Stage 1 cashier branch security: suppliers are ADMIN-only in full
    // (list, detail and ledger included; create/update/delete/payments
    // already were). Decision after grepping src: the Suppliers,
    // Purchases and Business Reports views are ADMIN-gated, and the only
    // cashier-reachable caller of GET /api/suppliers is the Products
    // page metadata load, whose supplier dropdowns live in admin-gated
    // product modals. apiRequest() returns {success:false} on 403
    // instead of throwing, so the cashier Products page still loads
    // with an empty supplier list. No cashier flow needs supplier
    // names, payables or payment history, so nothing is shared.

    /**
     * GET /api/suppliers
     */
    public function index(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $search = trim((string)$request->query('search', ''));
        $status = $request->query('status');

        $pdo = Database::getConnection();

        // P-06: WHERE kept separate so the same filters drive both the
        // page query and the `total` count below.
        $where = " WHERE 1=1";
        $bindings = [];

        if ($search !== '') {
            $where .= ' AND (' . SearchHelper::clause('s.name', ':search_1') . ' OR ' . SearchHelper::clause('s.company', ':search_2') . ' OR ' . SearchHelper::clause('s.phone', ':search_3') . ' OR ' . SearchHelper::clause('s.email', ':search_4') . ')';
            $bindings[':search_1'] = SearchHelper::contains($search);
            $bindings[':search_2'] = SearchHelper::contains($search);
            $bindings[':search_3'] = SearchHelper::contains($search);
            $bindings[':search_4'] = SearchHelper::contains($search);
        }

        if (in_array((string)$request->query('has_payable', ''), ['true', '1'], true)) {
            $where .= " AND s.payable_balance > 0";
        }

        if ($status && $status !== 'all') {
            // L-04: unknown status is a clear 422, not an empty list.
            $canonical = self::canonicalStatus($status);
            if ($canonical === null) {
                self::invalidStatusError();
                return;
            }
            $where .= " AND s.status = :status";
            $bindings[':status'] = $canonical;
        }

        // P-06: optional paging, same contract as CustomersController:
        // no limit sent = full list as before; `total` always reports
        // the full filtered match count. LIMIT/OFFSET are clamped ints
        // interpolated directly (PDO cannot bind them portably with
        // emulated prepares off on MariaDB).
        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM suppliers s" . $where);
        $countStmt->execute($bindings);
        $total = (int)$countStmt->fetchColumn();

        $query = "
            SELECT
                s.*,
                (SELECT COUNT(*) FROM purchases WHERE supplier_id = s.id) as total_purchases_count,
                (SELECT COUNT(*) FROM products WHERE supplier_id = s.id) as products_supplied_count
            FROM suppliers s
        " . $where . " ORDER BY s.payable_balance DESC, s.company ASC";

        $rawLimit = $request->query('limit');
        if ($rawLimit !== null && $rawLimit !== '') {
            $limit = max(1, min(1000, (int)$rawLimit));
            $offset = max(0, (int)$request->query('offset', 0));
            $query .= " LIMIT {$limit} OFFSET {$offset}";
        }

        $stmt = $pdo->prepare($query);
        $stmt->execute($bindings);
        $suppliers = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($suppliers as &$s) {
            $s['id'] = (int)$s['id'];
            $s['total_purchases'] = (float)$s['total_purchases'];
            $s['paid_amount'] = (float)$s['paid_amount'];
            $s['payable_balance'] = (float)$s['payable_balance'];
            $s['total_purchases_count'] = (int)$s['total_purchases_count'];
            $s['products_supplied_count'] = (int)$s['products_supplied_count'];
        }

        // Summary aggregates
        $sumStmt = $pdo->query("
            SELECT 
                COUNT(*) as total_suppliers,
                COALESCE(SUM(payable_balance), 0) as total_payables,
                COALESCE(SUM(total_purchases), 0) as total_inward_purchases,
                COALESCE(SUM(paid_amount), 0) as total_disbursements
            FROM suppliers
        ");
        $summary = $sumStmt->fetch(PDO::FETCH_ASSOC);

        Response::success($suppliers, '', 200, ['summary' => $summary, 'total' => $total]);
    }

    /**
     * GET /api/suppliers/{id}
     */
    public function show(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("SELECT * FROM suppliers WHERE id = ?");
        $stmt->execute([$id]);
        $supplier = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$supplier) {
            Response::error('Supplier not found.', 404);
            return;
        }

        // Purchases history
        $pStmt = $pdo->prepare("
            SELECT id, purchase_number, purchase_date, grand_total, paid_amount, due_amount, payment_status
            FROM purchases
            WHERE supplier_id = ?
            ORDER BY purchase_date DESC, id DESC
            LIMIT 50
        ");
        $pStmt->execute([$id]);
        $supplier['purchases'] = $pStmt->fetchAll(PDO::FETCH_ASSOC);

        // Payments history
        $payStmt = $pdo->prepare("
            SELECT sp.*, u.name as paid_by_name
            FROM supplier_payments sp
            LEFT JOIN users u ON sp.paid_by = u.id
            WHERE sp.supplier_id = ?
            ORDER BY sp.payment_date DESC, sp.id DESC
            LIMIT 50
        ");
        $payStmt->execute([$id]);
        $supplier['payments'] = $payStmt->fetchAll(PDO::FETCH_ASSOC);

        Response::success($supplier);
    }

    /** L-04: the only supplier statuses (mirrors the edit-form select). */
    private const ALLOWED_STATUSES = ['ACTIVE', 'INACTIVE'];

    /** Canonical supplier status, or null when not whitelisted. */
    private static function canonicalStatus(mixed $raw): ?string
    {
        if (!is_scalar($raw)) {
            return null;
        }
        $status = strtoupper(trim((string)$raw));
        return in_array($status, self::ALLOWED_STATUSES, true) ? $status : null;
    }

    private static function invalidStatusError(): void
    {
        Response::error('Supplier status must be ACTIVE or INACTIVE.', 422);
    }

    /**
     * POST /api/suppliers
     */
    public function store(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);

        // L-04/B-10: Idempotency-Key is REQUIRED (same
        // generic-record pattern as product create; SuppliersView
        // now sends a payload-bound key), so a retry replays the
        // original supplier instead of duplicating it.
        $idempotencyKey = Idempotency::requireKey($request, 'create a supplier');
        $idempotencyHash = Idempotency::requestHash(
            ['scope' => 'supplier_create', 'user_id' => (int)$session['userId']],
            $request->body()
        );
        $record = Idempotency::findRecord(
            Database::getConnection(), 'supplier_create', $idempotencyKey, $idempotencyHash
        );
        if ($record !== null) {
            Idempotency::replayRecord($record, 'Supplier already created. Returning the original supplier.');
        }

        $name = trim((string)$request->body('name', ''));
        $company = trim((string)$request->body('company', ''));
        $phone = trim((string)$request->body('phone', ''));
        $email = trim((string)$request->body('email', '')) ?: null;
        $address = trim((string)$request->body('address', '')) ?: null;
        $openingBalance = (float)$request->body('opening_balance', 0);
        if ($openingBalance > 0) {
            Response::error('Opening payable cannot be added while creating a supplier. Create the supplier first, then ADMIN adds Opening Payable with branch selection.', 422);
            return;
        }
        // L-04: a supplied status must be whitelisted, never stored raw.
        $statusRaw = $request->body('status');
        $status = ($statusRaw === null || $statusRaw === '')
            ? 'ACTIVE'
            : self::canonicalStatus($statusRaw);
        if ($status === null) {
            self::invalidStatusError();
            return;
        }

        if ($name === '' && $company === '') {
            Response::error('Supplier contact person or company name is required.', 422);
            return;
        }

        $displayName = $name !== '' ? $name : $company;
        $companyName = $company !== '' ? $company : $displayName;

        $pdo = Database::getConnection();

        Database::beginTransaction();
        try {
            // Claim inside the create transaction: record, supplier
            // and audit commit or roll back together.
            $idempotencyRecordId = Idempotency::claim($pdo, 'supplier_create', $idempotencyKey, $idempotencyHash, (int)$session['userId']);
            $stmt = $pdo->prepare("
                INSERT INTO suppliers (name, company, phone, email, address, payable_balance, total_purchases, status)
                VALUES (?, ?, ?, ?, ?, 0, 0, ?)
            ");
            $stmt->execute([$displayName, $companyName, $phone, $email, $address, $status]);
            $id = (int)$pdo->lastInsertId();

            Auth::logAudit($session['userId'], 'CREATE_SUPPLIER', 'Suppliers', $id, "Added supplier: {$companyName}", $request->getClientIp());

            $resultPayload = ['id' => $id, 'name' => $displayName, 'company' => $companyName, 'status' => $status];
            Idempotency::complete($pdo, $idempotencyRecordId, 'supplier', $id, $resultPayload);
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            if (Idempotency::isUniqueViolation($e)) {
                $record = Idempotency::findRecord($pdo, 'supplier_create', $idempotencyKey, $idempotencyHash);
                if ($record !== null) {
                    Idempotency::replayRecord($record, 'Supplier already created. Returning the original supplier.');
                }
            }
            error_log('Failed to create supplier: ' . $e->getMessage());
            Response::error('Unable to create supplier. Please check details and try again.', 500);
            return;
        }

        $resultPayload['idempotent_replay'] = false;
        Response::success($resultPayload, 'Supplier created successfully', 201);
    }

    /**
     * PUT /api/suppliers/{id}
     */
    public function update(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);

        $pdo = Database::getConnection();
        $existing = $pdo->prepare("SELECT * FROM suppliers WHERE id = ?");
        $existing->execute([$id]);
        $sup = $existing->fetch(PDO::FETCH_ASSOC);

        if (!$sup) {
            Response::error('Supplier not found.', 404);
            return;
        }

        $name = trim((string)$request->body('name', $sup['name']));
        $company = trim((string)$request->body('company', $sup['company']));
        $phone = trim((string)$request->body('phone', $sup['phone']));
        $email = trim((string)$request->body('email', (string)$sup['email'])) ?: null;
        $address = trim((string)$request->body('address', (string)$sup['address'])) ?: null;
        // L-04: blank name AND company is rejected (same rule as
        // create); a single blank side is filled from the other, so
        // a blank name/company is never stored.
        if ($name === '' && $company === '') {
            Response::error('Supplier contact person or company name is required.', 422);
            return;
        }
        if ($name === '') {
            $name = $company;
        }
        if ($company === '') {
            $company = $name;
        }
        // L-04: status whitelist; absent keeps the stored status.
        $statusRaw = $request->body('status', $sup['status']);
        $status = self::canonicalStatus($statusRaw);
        if ($status === null) {
            self::invalidStatusError();
            return;
        }

        // B-11: update + audit in ONE transaction (create already
        // was); logAudit rethrows inside a transaction, so a
        // failed audit rolls the update back.
        $update = $pdo->prepare("
            UPDATE suppliers SET name = ?, company = ?, phone = ?, email = ?, address = ?, status = ?
            WHERE id = ?
        ");
        Database::beginTransaction();
        try {
            $update->execute([$name, $company, $phone, $email, $address, $status, $id]);
            Auth::logAudit($session['userId'], 'UPDATE_SUPPLIER', 'Suppliers', $id, "Updated supplier: {$company}", $request->getClientIp());
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        Response::success(null, 'Supplier updated successfully');
    }

    /**
     * DELETE /api/suppliers/{id} (ADMIN only)
     */
    public function destroy(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);

        $pdo = Database::getConnection();

        // L-04: counts and delete run in ONE transaction with the
        // supplier row locked FOR UPDATE, so a purchase/product
        // linked concurrently (its FK check takes a shared lock on
        // this row) cannot slip in between the count and the
        // delete. Linked products are counted too: deleting would
        // silently SET NULL their supplier.
        Database::beginTransaction();
        try {
            $exists = $pdo->prepare("SELECT id FROM suppliers WHERE id = ? FOR UPDATE");
            $exists->execute([$id]);
            if (!$exists->fetch(PDO::FETCH_ASSOC)) {
                Database::rollBack();
                Response::error('Supplier not found.', 404);
                return;
            }
            $counts = [];
            foreach ([
                'purchases' => 'purchases', 'payments' => 'supplier_payments',
                'opening_payables' => 'supplier_opening_payables',
                'allocations' => 'supplier_payment_allocations',
                'purchase_returns' => 'purchase_returns',
                'products' => 'products',
            ] as $label => $table) {
                $check = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE supplier_id = ?");
                $check->execute([$id]);
                $counts[$label] = (int)$check->fetchColumn();
            }
            if (array_sum($counts) > 0) {
                Database::rollBack();
                Response::error(
                    'Cannot delete supplier with linked records (' .
                    implode(', ', array_map(static fn ($k, $v) => "{$k}: {$v}", array_keys($counts), $counts)) .
                    '). You may mark them as INACTIVE.', 409
                );
                return;
            }
            $pdo->prepare("DELETE FROM suppliers WHERE id = ?")->execute([$id]);
            $pdo->prepare(
                'INSERT INTO audit_logs (user_id, action, module, record_id, details, ip_address)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([
                (int)$session['userId'], 'DELETE_SUPPLIER', 'Suppliers', $id,
                "Deleted supplier ID: {$id}", substr($request->getClientIp(), 0, 45),
            ]);
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollBack();
            error_log('Failed to delete supplier: ' . $e->getMessage());
            Response::error('Unable to delete supplier. Please try again.', 500);
            return;
        }

        Response::success(null, 'Supplier deleted successfully');
    }

    /**
     * POST /api/suppliers/{id}/payments (ADMIN only, Stage D allocation)
     */
    public function recordPayment(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) {
            Response::error('Invalid supplier ID.', 422);
            return;
        }
        // BE-14: required; the frontend sends a stable key and the
        // payment service replays a retry instead of duplicating it.
        $idempotencyKey = Idempotency::requireKey($request, 'record a supplier payment');
        try {
            $result = SupplierPaymentService::recordGeneralPayment($session, $id, [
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
            error_log('Failed to record supplier payment: ' . $e->getMessage());
            Response::error('Unable to record supplier payment. Please check details and try again.', 500);
            return;
        }
        Response::success($result,
            $result['idempotent_replay']
                ? 'Payment already recorded. Returning the original payment.'
                : 'Supplier payment recorded and allocated successfully!',
            $result['idempotent_replay'] ? 200 : 201);
    }

    /** POST /api/suppliers/{id}/payments/{paymentId}/reverse (ADMIN only) */
    public function reversePayment(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);
        $paymentId = (int)($params['paymentId'] ?? 0);
        if ($id <= 0 || $paymentId <= 0) {
            Response::error('Invalid supplier or payment ID.', 422);
            return;
        }
        try {
            $result = SupplierPaymentService::reversePayment(
                $session, $id, $paymentId, $request->body('reason'), $request->getClientIp()
            );
        } catch (SupplierPaymentException $e) {
            Response::error($e->getMessage(), $e->status());
            return;
        } catch (\Throwable $e) {
            error_log('Failed to reverse supplier payment: ' . $e->getMessage());
            Response::error('Unable to reverse supplier payment. Please check details and try again.', 500);
            return;
        }
        Response::success($result, 'Supplier payment reversed successfully. Payable has been reopened.');
    }

    /**
     * GET /api/suppliers/{id}/ledger
     * Credit = we owe more (opening payable, purchase bill).
     * Debit = we owe less (payment, purchase return).
     * Running balance is payable-positive. Allocations are nested detail.
     * ADMIN only (Stage 1); the branch-scope code below now serves the
     * admin's optional ?branch_id= filter.
     */
    public function ledger(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) {
            Response::error('Invalid supplier ID.', 422);
            return;
        }
        $isAdmin = (($session['role'] ?? '') === 'ADMIN');
        [$branchOk, $branchScope] = InputValidation::branchId($request->query('branch_id'));
        if (!$branchOk) {
            Response::error('Branch ID must be a positive integer.', 422);
            return;
        }
        if (!$isAdmin) {
            $sessionBranchId = (int)($session['branchId'] ?? 0);
            if ($branchScope !== null && $branchScope !== $sessionBranchId) {
                Response::error('Forbidden: You can only view the ledger for your branch.', 403);
                return;
            }
            $branchScope = $sessionBranchId;
        }

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            'SELECT id, name, company, total_purchases, paid_amount, payable_balance FROM suppliers WHERE id = ?'
        );
        $stmt->execute([$id]);
        $supplier = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$supplier) {
            Response::error('Supplier not found.', 404);
            return;
        }

        $entries = [];
        $scopePayableCents = 0;
        // S-20: legacy NULL-branch purchases/payments/allocations
        // used to vanish from a branch-scoped ledger, so its
        // running balance and reconciliation silently omitted
        // real money. They are now included, flagged
        // legacy_unassigned_branch, and totalled separately in
        // the summary so the branch figure can be read both ways.
        $unassignedPayableCents = 0;
        $unassignedAdvanceSourceCents = 0;

        // Opening payables (credit).
        $sql = 'SELECT r.id, r.branch_id, b.name AS branch_name, r.amount, r.remaining_amount,
                       r.status, r.original_debt_date, r.ordering_date, r.source_reference, r.notes
                FROM supplier_opening_payables r
                INNER JOIN branches b ON b.id = r.branch_id
                WHERE r.supplier_id = ?';
        $bindings = [$id];
        if ($branchScope !== null) {
            $sql .= ' AND r.branch_id = ?';
            $bindings[] = $branchScope;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($bindings);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $isVoid = ($row['status'] ?? '') === 'VOID';
            if (!$isVoid) {
                $scopePayableCents += SupplierPaymentService::decimalToCents((string)$row['remaining_amount']);
            }
            $unknownDate = $row['original_debt_date'] === null;
            $entries[] = [
                'id' => (int)$row['id'],
                'reference' => 'Opening Payable #' . (int)$row['id']
                    . ($row['source_reference'] ? ' (' . $row['source_reference'] . ')' : ''),
                'date' => $unknownDate ? (string)$row['ordering_date'] : (string)$row['original_debt_date'],
                'original_date_unknown' => $unknownDate,
                'debit_cents' => 0,
                'credit_cents' => $isVoid ? 0 : SupplierPaymentService::decimalToCents((string)$row['amount']),
                'due_amount' => SupplierPaymentService::decimalToCents((string)$row['remaining_amount']) / 100,
                'payment_status' => (string)$row['status'],
                'payment_method' => null,
                'notes' => trim(($unknownDate ? 'Original date unknown. ' : '')
                    . ($isVoid ? 'Voided. ' : '') . (string)($row['notes'] ?? '')),
                'type' => 'OPENING_PAYABLE',
                'branch_id' => (int)$row['branch_id'],
                'branch_name' => $row['branch_name'],
                'allocations' => [],
                'type_order' => 0,
            ];
        }

        // Purchase bills (credit).
        $sql = 'SELECT p.id, p.purchase_number, p.purchase_date, p.grand_total, p.paid_amount,
                       p.due_amount, p.returned_amount, p.payment_status, p.branch_id, b.name AS branch_name
                FROM purchases p
                LEFT JOIN branches b ON b.id = p.branch_id
                WHERE p.supplier_id = ?';
        $bindings = [$id];
        if ($branchScope !== null) {
            $sql .= ' AND (p.branch_id = ? OR p.branch_id IS NULL)';
            $bindings[] = $branchScope;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($bindings);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $scopePayableCents += SupplierPaymentService::decimalToCents((string)$row['due_amount']);
            if ($row['branch_id'] === null) {
                $unassignedPayableCents += SupplierPaymentService::decimalToCents((string)$row['due_amount']);
            }
            $entries[] = [
                'id' => (int)$row['id'],
                'reference' => (string)$row['purchase_number'],
                'date' => substr((string)$row['purchase_date'], 0, 10),
                'original_date_unknown' => false,
                'debit_cents' => 0,
                'credit_cents' => SupplierPaymentService::decimalToCents((string)$row['grand_total']),
                'due_amount' => SupplierPaymentService::decimalToCents((string)$row['due_amount']) / 100,
                'payment_status' => (string)$row['payment_status'],
                'payment_method' => null,
                'notes' => $row['branch_id'] === null ? 'Legacy purchase: branch not recorded.' : null,
                'type' => 'PURCHASE',
                'branch_id' => $row['branch_id'] !== null ? (int)$row['branch_id'] : null,
                'branch_name' => $row['branch_name'],
                'legacy_unassigned_branch' => $row['branch_id'] === null,
                'allocations' => [],
                'type_order' => 1,
            ];
        }

        // Allocations nested under payment/return entries (detail only).
        $sql = 'SELECT a.id, a.payment_id, a.purchase_return_id, a.purchase_id, a.opening_payable_id,
                       a.entry_type, a.amount, p.purchase_number
                FROM supplier_payment_allocations a
                LEFT JOIN purchases p ON p.id = a.purchase_id
                WHERE a.supplier_id = ?';
        $bindings = [$id];
        if ($branchScope !== null) {
            // NULL-branch allocation counts here only when its
            // target is in scope (this branch / unassigned /
            // opening), never another branch's purchase.
            $sql .= ' AND (a.branch_id = ? OR (a.branch_id IS NULL AND (
                        a.purchase_id IS NULL OR p.branch_id = ? OR p.branch_id IS NULL)))';
            $bindings[] = $branchScope;
            $bindings[] = $branchScope;
        }
        $sql .= ' ORDER BY a.id ASC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($bindings);
        $allocationsByPayment = [];
        $allocationsByReturn = [];
        $netAllocatedCents = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cents = SupplierPaymentService::decimalToCents((string)$row['amount']);
            $netAllocatedCents += ($row['entry_type'] ?? '') === 'REVERSAL' ? -$cents : $cents;
            $detail = [
                'allocation_id' => (int)$row['id'],
                'target_type' => $row['purchase_id'] !== null ? 'purchase' : 'opening_payable',
                'purchase_id' => $row['purchase_id'] !== null ? (int)$row['purchase_id'] : null,
                'purchase_number' => $row['purchase_number'],
                'opening_payable_id' => $row['opening_payable_id'] !== null ? (int)$row['opening_payable_id'] : null,
                'entry_type' => (string)$row['entry_type'],
                'amount' => $cents / 100,
            ];
            if ($row['payment_id'] !== null) {
                $allocationsByPayment[(int)$row['payment_id']][] = $detail;
            }
            if ($row['purchase_return_id'] !== null) {
                $allocationsByReturn[(int)$row['purchase_return_id']][] = $detail;
            }
        }

        // Payments (debit).
        $sql = 'SELECT sp.id, sp.purchase_id, sp.branch_id, b.name AS branch_name, sp.amount,
                       sp.payment_method, sp.payment_date, sp.reference_no, sp.notes, sp.status,
                       sp.reversed_at, sp.reversal_reason
                FROM supplier_payments sp
                LEFT JOIN branches b ON b.id = sp.branch_id
                WHERE sp.supplier_id = ?';
        $bindings = [$id];
        if ($branchScope !== null) {
            // S-20: NULL-branch payments are shown (flagged) when
            // they are general legacy payments or paid a purchase
            // of this branch / an unassigned purchase; a general
            // legacy payment previously disappeared entirely. A
            // checkout payment of ANOTHER branch's purchase stays
            // in that branch's ledger.
            $sql .= ' AND (sp.branch_id = ? OR (sp.branch_id IS NULL AND (
                        sp.purchase_id IS NULL OR sp.purchase_id IN
                        (SELECT id FROM purchases WHERE supplier_id = ?
                          AND (branch_id = ? OR branch_id IS NULL)))))';
            $bindings[] = $branchScope;
            $bindings[] = $id;
            $bindings[] = $branchScope;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($bindings);
        $branchAdvanceSourceCents = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $isReversed = ($row['status'] ?? 'COMPLETED') === 'REVERSED';
            $amountCents = SupplierPaymentService::decimalToCents((string)$row['amount']);
            // Advance source: branch settlement payments, plus
            // legacy NULL-branch GENERAL payments (no purchase).
            // A NULL-branch checkout payment paid its own bill and
            // is never advance.
            if (!$isReversed
                && ($row['branch_id'] !== null || $row['purchase_id'] === null)) {
                $branchAdvanceSourceCents += $amountCents;
                if ($row['branch_id'] === null) {
                    $unassignedAdvanceSourceCents += $amountCents;
                }
            }
            $entries[] = [
                'id' => (int)$row['id'],
                'reference' => $row['reference_no'] !== null && $row['reference_no'] !== ''
                    ? (string)$row['reference_no'] : 'Payment #' . (int)$row['id'],
                'date' => substr((string)$row['payment_date'], 0, 10),
                'original_date_unknown' => false,
                'debit_cents' => $isReversed ? 0 : $amountCents,
                'credit_cents' => 0,
                'due_amount' => null,
                'payment_status' => (string)($row['status'] ?? 'COMPLETED'),
                'payment_method' => (string)$row['payment_method'],
                'notes' => trim(($isReversed
                        ? 'Reversed payment' . ($row['reversal_reason'] ? ': ' . $row['reversal_reason'] : '') . '. '
                        : '') . (string)($row['notes'] ?? '')),
                'type' => 'PAYMENT',
                'payment_id' => (int)$row['id'],
                'reversal_reason' => $row['reversal_reason'] ?? null,
                'reversed_at' => $row['reversed_at'] ?? null,
                'can_reverse' => !$isReversed && $row['branch_id'] !== null,
                'branch_id' => $row['branch_id'] !== null ? (int)$row['branch_id'] : null,
                'branch_name' => $row['branch_name'],
                'legacy_unassigned_branch' => $row['branch_id'] === null,
                'allocations' => $allocationsByPayment[(int)$row['id']] ?? [],
                'type_order' => 2,
            ];
        }

        // Purchase returns (debit).
        $sql = 'SELECT pr.id, pr.return_number, pr.purchase_id, pr.branch_id, b.name AS branch_name,
                       pr.total_amount, pr.reason, pr.status, pr.created_at, p.purchase_number
                FROM purchase_returns pr
                INNER JOIN branches b ON b.id = pr.branch_id
                LEFT JOIN purchases p ON p.id = pr.purchase_id
                WHERE pr.supplier_id = ?';
        $bindings = [$id];
        if ($branchScope !== null) {
            $sql .= ' AND pr.branch_id = ?';
            $bindings[] = $branchScope;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($bindings);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $amountCents = SupplierPaymentService::decimalToCents((string)$row['total_amount']);
            $branchAdvanceSourceCents += $amountCents;
            $entries[] = [
                'id' => (int)$row['id'],
                'reference' => (string)$row['return_number']
                    . ($row['purchase_number'] ? ' (' . $row['purchase_number'] . ')' : ''),
                'date' => substr((string)$row['created_at'], 0, 10),
                'original_date_unknown' => false,
                'debit_cents' => $amountCents,
                'credit_cents' => 0,
                'due_amount' => null,
                'payment_status' => (string)$row['status'],
                'payment_method' => null,
                'notes' => (string)$row['reason'],
                'type' => 'PURCHASE_RETURN',
                'branch_id' => (int)$row['branch_id'],
                'branch_name' => $row['branch_name'],
                'allocations' => $allocationsByReturn[(int)$row['id']] ?? [],
                'type_order' => 3,
            ];
        }

        usort($entries, static fn (array $a, array $b): int =>
            [$a['date'], $a['type_order'], $a['id']] <=> [$b['date'], $b['type_order'], $b['id']]);

        $runningCents = 0;
        $totalDebitCents = 0;
        $totalCreditCents = 0;
        $ledger = [];
        foreach ($entries as $entry) {
            $runningCents += $entry['credit_cents'] - $entry['debit_cents'];
            $totalDebitCents += $entry['debit_cents'];
            $totalCreditCents += $entry['credit_cents'];
            $ledger[] = [
                'id' => $entry['id'],
                'reference' => $entry['reference'],
                'date' => $entry['date'],
                'original_date_unknown' => $entry['original_date_unknown'],
                'debit' => $entry['debit_cents'] / 100,
                'credit' => $entry['credit_cents'] / 100,
                'due_amount' => $entry['due_amount'],
                'running_balance' => $runningCents / 100,
                'payment_status' => $entry['payment_status'],
                'payment_method' => $entry['payment_method'],
                'notes' => $entry['notes'] !== '' && $entry['notes'] !== null ? $entry['notes'] : null,
                'type' => $entry['type'],
                'branch_id' => $entry['branch_id'],
                'branch_name' => $entry['branch_name'],
                'legacy_unassigned_branch' => $entry['legacy_unassigned_branch'] ?? false,
                'allocations' => $entry['allocations'],
                'payment_id' => $entry['payment_id'] ?? null,
                'reversal_reason' => $entry['reversal_reason'] ?? null,
                'reversed_at' => $entry['reversed_at'] ?? null,
                'can_reverse' => $entry['can_reverse'] ?? false,
            ];
        }

        // S-17: no zero floor; a negative advance means allocations
        // exceed advance sources and must surface in reconciliation
        // instead of being erased.
        $advanceCents = $branchAdvanceSourceCents - $netAllocatedCents;
        $storedBalanceCents = SupplierPaymentService::decimalToCents((string)$supplier['payable_balance']);
        if ($branchScope === null) {
            $scopePayableCents = $storedBalanceCents;
        }
        $ledgerNetCents = $totalCreditCents - $totalDebitCents;

        Response::success([
            'supplier' => [
                'id' => (int)$supplier['id'],
                'name' => (string)$supplier['name'],
                'company' => (string)$supplier['company'],
                'total_purchases' => SupplierPaymentService::decimalToCents((string)$supplier['total_purchases']) / 100,
                'paid_amount' => SupplierPaymentService::decimalToCents((string)$supplier['paid_amount']) / 100,
                'payable_balance' => $storedBalanceCents / 100,
            ],
            'ledger' => $ledger,
            'summary' => [
                'branch_id' => $branchScope,
                'branch_scope' => $branchScope === null ? 'ALL_BRANCHES' : 'BRANCH',
                'payable_balance' => $scopePayableCents / 100,
                'stored_payable_balance' => $storedBalanceCents / 100,
                'advance_amount' => $advanceCents / 100,
                'advance_inconsistent' => $advanceCents < 0,
                'unassigned_payable_amount' => $unassignedPayableCents / 100,
                'unassigned_advance_source_amount' => $unassignedAdvanceSourceCents / 100,
                'total_credit' => $totalCreditCents / 100,
                'total_debit' => $totalDebitCents / 100,
                'ledger_net' => $ledgerNetCents / 100,
                'reconciliation_difference' =>
                    ($ledgerNetCents - ($scopePayableCents - $advanceCents)) / 100,
            ],
        ]);
    }
}
