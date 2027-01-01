<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\CustomerPaymentException;
use App\Core\CustomerPaymentService;
use App\Core\Database;
use App\Core\Idempotency;
use App\Core\InputValidation;
use App\Core\PhoneNumber;
use App\Core\Request;
use App\Core\Response;
use App\Core\SearchHelper;
use PDO;

class CustomersController
{
    // Stage 1 cashier branch security. The customer directory name +
    // phone stays shared so POS can find any customer for khata, but
    // email/address are ADMIN-only (minor re-audit group B): a cashier
    // receives them as null in list/detail/invoices, cannot search by
    // them, and cannot change them on update (preserved server-side,
    // so resubmitting the masked null never wipes them),
    // but money is branch-scoped for a non-admin: outstanding_balance,
    // total_purchases and total_paid are derived from the session
    // branch only (branch invoice dues + branch opening-receivable
    // remainders; branch sales; checkout paid + branch khata payments
    // net of sale allocations), and the summary aggregates match that
    // scope. Global stored balances are never sent to a cashier.
    // credit_limit stays READABLE by cashiers because POS displays it
    // and warns before a credit sale, but only an ADMIN may set or
    // change it (create with a non-zero limit, or an update that
    // changes the value, is 403 for a cashier; resubmitting the same
    // value is allowed). A mismatched client branch_id is 403 on reads
    // and 422 on writes. ADMIN defaults to the global view and may pass
    // ?branch_id= for one branch's figures. The mobile number is the
    // khata identity: a cashier may create a customer with one but may
    // not change an existing customer's mobile (ADMIN only, item 23),
    // and migration 017 adds a DB unique index on its canonical form.

    private static function isAdmin(array $session): bool
    {
        return (($session['role'] ?? '') === 'ADMIN');
    }

    /** Null email/address for a non-admin (name + phone stay for khata). */
    private static function maskContact(array $customer, array $session): array
    {
        if (!self::isAdmin($session)) {
            $customer['email'] = null;
            $customer['address'] = null;
        }
        return $customer;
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

    /** Read guard: effective money scope (null = global, ADMIN only). */
    private static function readBranchScope(array $session, mixed $requested): ?int
    {
        $branchId = self::requestedBranchId($requested, true);
        if (!self::isAdmin($session)) {
            // 'all' is an ADMIN scope; a cashier naming it is a
            // mismatch (403), not a silent own-branch read.
            if ((is_string($requested) && strtolower(trim($requested)) === 'all')
                || ($branchId !== null && $branchId !== (int)$session['branchId'])) {
                Response::error('Forbidden: You can only view customer balances for your branch.', 403);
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

    /**
     * Branch-derived money per customer, keyed by customer id.
     * outstanding = branch invoice dues + branch opening-receivable
     * remainders (VOID remainders are generated as 0), matching the
     * ledger's branch outstanding. total_purchases is NET of sales
     * returns (net_total, F-11) like the global stored figure, not
     * gross grand_total. total_paid = branch sales
     * paid_amount (checkout + settlement growth) minus net allocations
     * to branch sales (that growth) plus completed branch khata
     * payments, so a settlement counts once and advance counts when
     * received. advance = branch payments minus all net branch
     * allocations, floored at zero (same rule as the ledger).
     * VOID sales (migration 014) are excluded from every figure here,
     * invoice count and last-purchase date included: a voided invoice
     * is not a purchase, so counts stay consistent with the money.
     * Allocations to a VOID sale are likewise ignored (original and
     * any REVERSAL row alike), so khata money settled against a sale
     * that is later voided surfaces as advance whether or not the
     * void endpoint also writes allocation reversals.
     */
    private static function branchMoney(PDO $pdo, int $branchId, ?int $customerId = null): array
    {
        $sql = "SELECT c.id,
                (SELECT COALESCE(SUM(s.due_amount), 0) FROM sales s
                  WHERE s.customer_id = c.id AND s.branch_id = ? AND s.status = 'COMPLETED') AS due_sales,
                (SELECT COALESCE(SUM(r.remaining_amount), 0) FROM customer_opening_receivables r
                  WHERE r.customer_id = c.id AND r.branch_id = ?) AS due_opening,
                (SELECT COALESCE(SUM(COALESCE(s.net_total, s.grand_total)), 0) FROM sales s
                  WHERE s.customer_id = c.id AND s.branch_id = ? AND s.status = 'COMPLETED') AS purchases,
                (SELECT COALESCE(SUM(s.paid_amount), 0) FROM sales s
                  WHERE s.customer_id = c.id AND s.branch_id = ? AND s.status = 'COMPLETED') AS paid_sales,
                (SELECT COALESCE(SUM(CASE WHEN a.entry_type = 'REVERSAL' THEN -a.amount ELSE a.amount END), 0)
                   FROM customer_payment_allocations a
                  WHERE a.customer_id = c.id AND a.branch_id = ? AND a.sale_id IS NOT NULL
                    AND NOT EXISTS (SELECT 1 FROM sales vs WHERE vs.id = a.sale_id AND vs.status = 'VOID')) AS net_sale_alloc,
                (SELECT COALESCE(SUM(CASE WHEN a.entry_type = 'REVERSAL' THEN -a.amount ELSE a.amount END), 0)
                   FROM customer_payment_allocations a
                  WHERE a.customer_id = c.id AND a.branch_id = ?
                    AND NOT EXISTS (SELECT 1 FROM sales vs WHERE vs.id = a.sale_id AND vs.status = 'VOID')) AS net_alloc,
                (SELECT COALESCE(SUM(cp.amount), 0) FROM customer_payments cp
                  WHERE cp.customer_id = c.id AND cp.branch_id = ? AND cp.status = 'COMPLETED') AS branch_payments,
                (SELECT COUNT(*) FROM sales s
                  WHERE s.customer_id = c.id AND s.branch_id = ? AND s.status = 'COMPLETED') AS invoices_count,
                (SELECT MAX(s.sale_date) FROM sales s
                  WHERE s.customer_id = c.id AND s.branch_id = ? AND s.status = 'COMPLETED') AS last_purchase_date
                FROM customers c";
        $bindings = array_fill(0, 9, $branchId);
        if ($customerId !== null) {
            $sql .= ' WHERE c.id = ?';
            $bindings[] = $customerId;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($bindings);
        $money = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $branchPaymentsCents = self::decimalToCents((string)$row['branch_payments']);
            $money[(int)$row['id']] = [
                'outstanding_balance' => (self::decimalToCents((string)$row['due_sales'])
                    + self::decimalToCents((string)$row['due_opening'])) / 100,
                'total_purchases' => self::decimalToCents((string)$row['purchases']) / 100,
                'total_paid' => (self::decimalToCents((string)$row['paid_sales'])
                    - self::decimalToCents((string)$row['net_sale_alloc'])
                    + $branchPaymentsCents) / 100,
                // S-17: raw advance, no zero floor (negative =
                // allocations exceed payments, an inconsistency
                // that must surface, not be erased).
                'advance_amount' => ($branchPaymentsCents
                    - self::decimalToCents((string)$row['net_alloc'])) / 100,
                'total_invoices_count' => (int)$row['invoices_count'],
                'last_purchase_date' => $row['last_purchase_date'],
            ];
        }
        return $money;
    }

    /** Overwrite a customer row's money fields with branch figures. */
    private static function applyBranchMoney(array $customer, array $money, int $branchId): array
    {
        $customer['outstanding_balance'] = $money['outstanding_balance'];
        $customer['total_purchases'] = $money['total_purchases'];
        $customer['total_paid'] = $money['total_paid'];
        $customer['advance_amount'] = $money['advance_amount'];
        $customer['branch_id'] = $branchId;
        $customer['balance_scope'] = 'BRANCH';
        return $customer;
    }

    /**
     * GET /api/customers
     */
    public function index(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $branchScope = self::readBranchScope($session, $request->query('branch_id'));
        $search = trim((string)$request->query('search', ''));
        $balanceFilter = $request->query('balance_filter'); // 'due', 'clear', 'all'

        $pdo = Database::getConnection();

        $query = "
            SELECT
                c.*,
                (SELECT COUNT(*) FROM sales WHERE customer_id = c.id AND status = 'COMPLETED') as total_invoices_count,
                (SELECT MAX(sale_date) FROM sales WHERE customer_id = c.id AND status = 'COMPLETED') as last_purchase_date
            FROM customers c
            WHERE 1=1
        ";

        $bindings = [];

        if ($search !== '') {
            // Cashiers search name/phone only: matching on masked
            // email/address would leak them through the match itself.
            $query .= ' AND (' . SearchHelper::clause('c.name', ':search_1')
                . ' OR ' . SearchHelper::clause('c.phone', ':search_2');
            $bindings[':search_1'] = SearchHelper::contains($search);
            $bindings[':search_2'] = SearchHelper::contains($search);
            if (self::isAdmin($session)) {
                $query .= ' OR ' . SearchHelper::clause('c.email', ':search_3')
                    . ' OR ' . SearchHelper::clause('c.address', ':search_4');
                $bindings[':search_3'] = SearchHelper::contains($search);
                $bindings[':search_4'] = SearchHelper::contains($search);
            }
            $query .= ')';
        }

        if ($branchScope === null) {
            if ($balanceFilter === 'due') {
                $query .= " AND c.outstanding_balance > 0";
            } elseif ($balanceFilter === 'clear') {
                $query .= " AND c.outstanding_balance <= 0";
            }
            $query .= " ORDER BY c.outstanding_balance DESC, c.name ASC";
        } else {
            // Scoped ordering/filtering happens on branch figures below.
            $query .= " ORDER BY c.name ASC";
        }

        $stmt = $pdo->prepare($query);
        $stmt->execute($bindings);
        $customers = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $allMoney = null;
        if ($branchScope !== null) {
            $allMoney = self::branchMoney($pdo, $branchScope);
            $money = $allMoney;
            foreach ($customers as &$c) {
                $m = $money[(int)$c['id']] ?? [
                    'outstanding_balance' => 0.0, 'total_purchases' => 0.0,
                    'total_paid' => 0.0, 'advance_amount' => 0.0,
                    'total_invoices_count' => 0, 'last_purchase_date' => null,
                ];
                $c = self::applyBranchMoney($c, $m, $branchScope);
                $c['total_invoices_count'] = $m['total_invoices_count'];
                $c['last_purchase_date'] = $m['last_purchase_date'];
            }
            unset($c);
            if ($balanceFilter === 'due') {
                $customers = array_values(array_filter(
                    $customers,
                    static fn (array $c): bool => $c['outstanding_balance'] > 0
                ));
            } elseif ($balanceFilter === 'clear') {
                $customers = array_values(array_filter(
                    $customers,
                    static fn (array $c): bool => $c['outstanding_balance'] <= 0
                ));
            }
            usort($customers, static fn (array $a, array $b): int =>
                [$b['outstanding_balance'], $a['name']] <=> [$a['outstanding_balance'], $b['name']]);
        }

        foreach ($customers as &$c) {
            $c = self::maskContact($c, $session);
            unset($c['phone_canonical']); // migration 017 internal column
            $c['id'] = (int)$c['id'];
            $c['credit_limit'] = (float)$c['credit_limit'];
            $c['total_purchases'] = (float)$c['total_purchases'];
            $c['total_paid'] = (float)$c['total_paid'];
            $c['outstanding_balance'] = (float)$c['outstanding_balance'];
            $c['is_walk_in'] = (int)$c['is_walk_in'];
            $c['total_invoices_count'] = (int)$c['total_invoices_count'];
            if ($branchScope === null) {
                $c['branch_id'] = null;
                $c['balance_scope'] = 'ALL_BRANCHES';
            }
        }
        unset($c);

        if ($branchScope !== null) {
            // Summary money covers the whole directory in this branch,
            // never global stored balances.
            $summary = [
                'total_customers' => count($allMoney),
                'total_receivables' => round(array_sum(array_column($allMoney, 'outstanding_balance')), 2),
                'total_all_purchases' => round(array_sum(array_column($allMoney, 'total_purchases')), 2),
                'total_all_paid' => round(array_sum(array_column($allMoney, 'total_paid')), 2),
                'branch_id' => $branchScope,
                'balance_scope' => 'BRANCH',
            ];
        } else {
            $sumStmt = $pdo->query("
                SELECT
                    COUNT(*) as total_customers,
                    COALESCE(SUM(outstanding_balance), 0) as total_receivables,
                    COALESCE(SUM(total_purchases), 0) as total_all_purchases,
                    COALESCE(SUM(total_paid), 0) as total_all_paid
                FROM customers
            ");
            $summary = $sumStmt->fetch(PDO::FETCH_ASSOC);
            $summary['branch_id'] = null;
            $summary['balance_scope'] = 'ALL_BRANCHES';
        }

        // OPS-02: optional paging for POS (which used to download the
        // whole directory). No limit sent = full list, as before;
        // `total` always reports the full match count. Slicing happens
        // after branch money/sort/filter above, so page order and
        // balances are identical to the unpaged list.
        $total = count($customers);
        $rawLimit = $request->query('limit');
        if ($rawLimit !== null && $rawLimit !== '') {
            $limit = max(1, min(1000, (int)$rawLimit));
            $offset = max(0, (int)$request->query('offset', 0));
            $customers = array_slice($customers, $offset, $limit);
        }

        Response::success(array_values($customers), '', 200, [
            'summary' => $summary,
            'total' => $total,
        ]);
    }

    /**
     * GET /api/customers/{id}
     */
    public function show(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $branchScope = self::readBranchScope($session, $request->query('branch_id'));
        $id = (int)($params['id'] ?? 0);

        $pdo = Database::getConnection();
        $stmt = $pdo->prepare("SELECT * FROM customers WHERE id = ?");
        $stmt->execute([$id]);
        $customer = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$customer) {
            Response::error('Customer not found.', 404);
            return;
        }

        $customer = self::maskContact($customer, $session);
        unset($customer['phone_canonical']); // migration 017 internal column
        $customer['id'] = (int)$customer['id'];
        $customer['credit_limit'] = (float)$customer['credit_limit'];
        $customer['total_purchases'] = (float)$customer['total_purchases'];
        $customer['total_paid'] = (float)$customer['total_paid'];
        $customer['outstanding_balance'] = (float)$customer['outstanding_balance'];
        $customer['is_walk_in'] = (int)$customer['is_walk_in'];

        if ($branchScope !== null) {
            $money = self::branchMoney($pdo, $branchScope, $id);
            $customer = self::applyBranchMoney(
                $customer,
                $money[$id] ?? [
                    'outstanding_balance' => 0.0, 'total_purchases' => 0.0,
                    'total_paid' => 0.0, 'advance_amount' => 0.0,
                    'total_invoices_count' => 0, 'last_purchase_date' => null,
                ],
                $branchScope
            );
        } else {
            $customer['branch_id'] = null;
            $customer['balance_scope'] = 'ALL_BRANCHES';
        }

        // Invoices history (branch-scoped for a cashier)
        $salesSql = "
            SELECT id, invoice_number, sale_date, grand_total, paid_amount, due_amount, payment_status, payment_method, branch_id, status
            FROM sales
            WHERE customer_id = ?
        ";
        $salesBindings = [$id];
        if ($branchScope !== null) {
            $salesSql .= " AND branch_id = ?";
            $salesBindings[] = $branchScope;
        }
        $salesSql .= " ORDER BY sale_date DESC, id DESC LIMIT 50";
        $salesStmt = $pdo->prepare($salesSql);
        $salesStmt->execute($salesBindings);
        $customer['invoices'] = $salesStmt->fetchAll(PDO::FETCH_ASSOC);

        // Payments history (branch payments, plus NULL-branch checkout
        // payments that paid an invoice of this branch, as in the ledger)
        $paySql = "
            SELECT cp.*, u.name as received_by_name
            FROM customer_payments cp
            LEFT JOIN users u ON cp.received_by = u.id
            WHERE cp.customer_id = ?
        ";
        $payBindings = [$id];
        if ($branchScope !== null) {
            $paySql .= " AND (cp.branch_id = ? OR (cp.branch_id IS NULL AND cp.sale_id IN
                            (SELECT id FROM sales WHERE customer_id = ? AND branch_id = ?)))";
            $payBindings[] = $branchScope;
            $payBindings[] = $id;
            $payBindings[] = $branchScope;
        }
        $paySql .= " ORDER BY cp.payment_date DESC, cp.id DESC LIMIT 50";
        $payStmt = $pdo->prepare($paySql);
        $payStmt->execute($payBindings);
        $customer['payments'] = $payStmt->fetchAll(PDO::FETCH_ASSOC);

        Response::success($customer);
    }

    /**
     * POST /api/customers
     */
    public function store(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        self::assertWriteBranch($session, $request->body('branch_id'));

        $name = trim((string)$request->body('name', ''));
        $phone = trim((string)$request->body('phone', '')) ?: null;
        $email = trim((string)$request->body('email', '')) ?: null;
        $address = trim((string)$request->body('address', '')) ?: null;
        $creditLimit = (float)$request->body('credit_limit', 0);
        if ($creditLimit < 0) {
            Response::error('Credit limit cannot be negative.', 422);
            return;
        }
        if (!self::isAdmin($session) && $creditLimit != 0.0) {
            Response::error('Forbidden: Only an ADMIN can set a customer credit limit.', 403);
            return;
        }

        // Stage 2C: opening debt must be a branch-tracked opening
        // receivable created by an ADMIN after the customer exists. The
        // old direct opening_balance path wrote outstanding_balance and
        // total_purchases with no receivable, branch or audit record.
        // The existing frontend always sends this field (0 when blank),
        // so zero/absent stays valid and only a real amount is rejected.
        $openingBalance = $request->body('opening_balance', 0);
        if ($openingBalance !== null && $openingBalance !== ''
            && (!is_numeric($openingBalance) || (float)$openingBalance != 0.0)) {
            Response::error(
                'Opening balance cannot be set while creating a customer. Create the customer first, then an ADMIN can add the opening receivable with its branch.',
                422
            );
            return;
        }

        if ($name === '') {
            Response::error('Customer name is required.', 422);
            return;
        }

        $pdo = Database::getConnection();

        // BIZ-12: mobile is the customer's unique khata identity, so
        // a master (non-walk-in) customer must have a canonical PK
        // mobile at creation — blank/invalid numbers used to be
        // accepted here and then failed POS khata identity later.
        // (The shared walk-in row is seeded, never created here.)
        $canonicalPhone = $phone ? PhoneNumber::normalizePkMobile($phone) : null;
        if ($canonicalPhone === null) {
            Response::error('A valid mobile number is required for a customer (e.g. 03001234567). It is the khata identity.', 422);
            return;
        }
        $phone = $canonicalPhone;
        if (PhoneNumber::findCustomerIdByMobile($pdo, $canonicalPhone) !== null) {
            Response::error('A customer with this phone number already exists.', 409);
            return;
        }

        // B-11: insert + audit in ONE transaction — logAudit
        // rethrows inside a transaction, so a failed audit rolls
        // the customer back instead of leaving an unaudited row.
        $stmt = $pdo->prepare("
            INSERT INTO customers (name, phone, email, address, credit_limit, outstanding_balance, total_purchases)
            VALUES (?, ?, ?, ?, ?, 0, 0)
        ");
        Database::beginTransaction();
        try {
            $stmt->execute([$name, $phone, $email, $address, $creditLimit]);
            $id = (int)$pdo->lastInsertId();
            Auth::logAudit($session['userId'], 'CREATE_CUSTOMER', 'Customers', $id, "Created customer: {$name}", $request->getClientIp());
            Database::commit();
        } catch (\PDOException $e) {
            Database::rollBack();
            // Migration 017 canonical-mobile unique index (race-safe
            // backstop for the duplicate pre-check above).
            if ((string)$e->getCode() === '23000') {
                Response::error('A customer with this phone number already exists.', 409);
                return;
            }
            throw $e;
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        Response::success(['id' => $id, 'name' => $name], 'Customer created successfully', 201);
    }

    /**
     * PUT /api/customers/{id}
     */
    public function update(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        self::assertWriteBranch($session, $request->body('branch_id'));
        $id = (int)($params['id'] ?? 0);

        $pdo = Database::getConnection();
        $existing = $pdo->prepare("SELECT * FROM customers WHERE id = ?");
        $existing->execute([$id]);
        $cust = $existing->fetch(PDO::FETCH_ASSOC);

        if (!$cust) {
            Response::error('Customer not found.', 404);
            return;
        }

        // S-19: the shared walk-in row is system-owned (the UI
        // already hides its edit button); editing its name/phone/
        // credit limit would corrupt every walk-in bill's identity.
        if ((int)($cust['is_walk_in'] ?? 0) === 1) {
            Response::error('The walk-in customer cannot be edited.', 409);
            return;
        }

        // S-19: stringBody() returns null for a present non-scalar
        // (array/object/bool/INF) instead of casting it to "Array";
        // absent/null fields keep the stored value.
        $nameRaw = $request->stringBody('name', (string)$cust['name']);
        $phoneRaw = $request->stringBody('phone', (string)($cust['phone'] ?? ''));
        if ($nameRaw === null || $phoneRaw === null) {
            Response::error('Customer name and phone must be plain text.', 422);
            return;
        }
        $name = trim($nameRaw);
        if ($name === '' || mb_strlen($name) > 150) {
            Response::error('Customer name is required and must be 150 characters or less.', 422);
            return;
        }
        $phone = trim($phoneRaw) ?: null;
        // Email/address are ADMIN-only fields: a cashier's masked
        // (null) resubmit must preserve, never wipe or change them.
        if (self::isAdmin($session)) {
            $emailRaw = $request->stringBody('email', (string)($cust['email'] ?? ''));
            $addressRaw = $request->stringBody('address', (string)($cust['address'] ?? ''));
            if ($emailRaw === null || $addressRaw === null) {
                Response::error('Customer email and address must be plain text.', 422);
                return;
            }
            $email = trim($emailRaw) ?: null;
            $address = trim($addressRaw) ?: null;
            if ($email !== null
                && (mb_strlen($email) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
                Response::error('Customer email must be a valid email address of 100 characters or less.', 422);
                return;
            }
            if ($address !== null && mb_strlen($address) > 2000) {
                Response::error('Customer address must be 2000 characters or less.', 422);
                return;
            }
        } else {
            $email = $cust['email'];
            $address = $cust['address'];
        }
        $creditLimitRaw = $request->body('credit_limit', $cust['credit_limit']);
        if (!is_numeric($creditLimitRaw) || !is_finite((float)$creditLimitRaw)) {
            Response::error('Credit limit must be a number.', 422);
            return;
        }
        $creditLimit = (float)$creditLimitRaw;
        if ($creditLimit < 0) {
            Response::error('Credit limit cannot be negative.', 422);
            return;
        }
        if ($creditLimit > 999999999999.99
            || abs($creditLimit - round($creditLimit, 2)) > 0.0000001) {
            Response::error('Credit limit must have at most 2 decimal places.', 422);
            return;
        }
        // Cashiers may edit directory fields and may resubmit the
        // existing limit unchanged, but changing it is ADMIN-only.
        if (!self::isAdmin($session)
            && self::decimalToCents(number_format($creditLimit, 2, '.', ''))
                !== self::decimalToCents((string)$cust['credit_limit'])) {
            Response::error('Forbidden: Only an ADMIN can change a customer credit limit.', 403);
            return;
        }

        // Batch 2 audit item 23: the mobile number IS the khata identity,
        // so a cashier must not change it (add, replace or clear it);
        // only an ADMIN may. Resubmitting the same number in another
        // format (+92... vs 03...) is not a change: identities are
        // compared in canonical form when either side is a PK mobile,
        // otherwise by the raw value.
        $existingPhone = trim((string)($cust['phone'] ?? '')) ?: null;
        $existingCanonical = $existingPhone ? PhoneNumber::normalizePkMobile($existingPhone) : null;
        $canonicalPhone = $phone ? PhoneNumber::normalizePkMobile($phone) : null;
        $phoneChanged = ($existingCanonical !== null || $canonicalPhone !== null)
            ? $existingCanonical !== $canonicalPhone
            : $existingPhone !== $phone;
        if (!self::isAdmin($session) && $phoneChanged) {
            Response::error('Forbidden: Only an ADMIN can change a customer mobile number.', 403);
            return;
        }
        // BIZ-12: a non-walk-in customer's mobile may not be cleared
        // or set to a non-canonical number. A legacy blank/invalid
        // number resubmitted unchanged by a cashier (who cannot
        // change it anyway) does not block unrelated edits; an
        // ADMIN edit must fix it to a canonical mobile.
        $isWalkIn = (int)($cust['is_walk_in'] ?? 0) === 1;
        if (!$isWalkIn && $canonicalPhone === null
            && ($phoneChanged || self::isAdmin($session))) {
            Response::error('A valid mobile number is required for a customer (e.g. 03001234567). It is the khata identity and cannot be cleared.', 422);
            return;
        }
        if ($canonicalPhone !== null) {
            $phone = $canonicalPhone;
            if (PhoneNumber::findCustomerIdByMobile($pdo, $canonicalPhone, $id) !== null) {
                Response::error('Another customer with this phone number already exists.', 409);
                return;
            }
        } elseif ($phone && !$phoneChanged) {
            // Legacy non-canonical number kept as-is (see above).
            $phone = $existingPhone;
        }

        // B-11: update + audit in ONE transaction (see store()).
        $update = $pdo->prepare("
            UPDATE customers SET name = ?, phone = ?, email = ?, address = ?, credit_limit = ?
            WHERE id = ?
        ");
        Database::beginTransaction();
        try {
            $update->execute([$name, $phone, $email, $address, $creditLimit, $id]);
            Auth::logAudit($session['userId'], 'UPDATE_CUSTOMER', 'Customers', $id, "Updated customer details: {$name}", $request->getClientIp());
            Database::commit();
        } catch (\PDOException $e) {
            Database::rollBack();
            // Migration 017 unique index on the canonical mobile: the
            // pre-check above can race a concurrent create/update, so a
            // duplicate must surface as a clean 409, never a 500.
            if ((string)$e->getCode() === '23000') {
                Response::error('Another customer with this phone number already exists.', 409);
                return;
            }
            throw $e;
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }

        Response::success(null, 'Customer updated successfully');
    }

    /**
     * DELETE /api/customers/{id} (ADMIN only)
     */
    public function destroy(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);

        $pdo = Database::getConnection();
        Database::beginTransaction();

        try {
            // Stage 2D: lock first, then refuse deletion when any financial
            // history exists. Payments are never deleted to make a customer
            // deletable, and no raw FK error reaches the user.
            $customerStmt = $pdo->prepare(
                'SELECT id, name, is_walk_in, outstanding_balance,
                        total_purchases, total_paid
                 FROM customers WHERE id = ? FOR UPDATE'
            );
            $customerStmt->execute([$id]);
            $customer = $customerStmt->fetch(PDO::FETCH_ASSOC);
            if (!$customer) {
                Database::rollBack();
                Response::error('Customer not found.', 404);
                return;
            }
            if ((int)$customer['is_walk_in'] === 1) {
                Database::rollBack();
                Response::error('The walk-in customer cannot be deleted.', 409);
                return;
            }

            $historyCounts = [];
            // S-19: a legacy folded balance can exist with no
            // history rows at all; deleting would silently erase
            // money owed (or advance held) from the khata.
            foreach ([
                'outstanding_balance' => 'outstanding balance',
                'total_purchases' => 'total purchases',
                'total_paid' => 'total paid',
            ] as $column => $label) {
                if (self::decimalToCents((string)($customer[$column] ?? '0')) !== 0) {
                    $historyCounts[] = "non-zero {$label} (Rs. "
                        . number_format((float)$customer[$column], 2) . ')';
                }
            }
            foreach ([
                'sales' => 'sales invoices',
                'sales_returns' => 'sales returns',
                // Quotations FK is ON DELETE SET NULL: without this
                // guard deletion silently orphaned them (S-19).
                'quotations' => 'quotations',
                'customer_payments' => 'payments',
                'customer_opening_receivables' => 'opening receivables',
                'customer_payment_allocations' => 'payment allocations',
            ] as $table => $label) {
                $check = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE customer_id = ?");
                $check->execute([$id]);
                $count = (int)$check->fetchColumn();
                if ($count > 0) {
                    $historyCounts[] = "{$count} {$label}";
                }
            }
            if ($historyCounts !== []) {
                Database::rollBack();
                Response::error(
                    'Cannot delete this customer because financial history exists ('
                        . implode(', ', $historyCounts)
                        . '). You can update their profile instead.',
                    409
                );
                return;
            }

            $pdo->prepare('DELETE FROM customers WHERE id = ?')->execute([$id]);
            $pdo->prepare(
                'INSERT INTO audit_logs (user_id, action, module, record_id, details, ip_address)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([
                (int)$session['userId'],
                'DELETE_CUSTOMER',
                'Customers',
                $id,
                "Deleted empty customer ID: {$id} ({$customer['name']})",
                substr($request->getClientIp(), 0, 45),
            ]);

            Database::commit();
            Response::success(null, 'Customer deleted successfully');
        } catch (\Throwable $e) {
            Database::rollBack();
            error_log('Failed to delete customer: ' . $e->getMessage());
            Response::error('Unable to delete customer. Please check details and try again.', 500);
        }
    }

    /**
     * GET /api/customers/{id}/ledger (Stage 2D)
     *
     * Unified khata statement: opening receivables (debit), invoices
     * (debit grand_total) and payments (credit) in date order, with
     * allocation detail nested under each payment so allocations never
     * double-count the running balance. Cashier sees only the session
     * branch; ADMIN sees all branches or one ?branch_id= filter. Legacy
     * NULL-branch invoices/payments are visible to ADMIN in the all-branch
     * view (money is never hidden from the owner) but not to a cashier.
     * A NULL-branch checkout payment linked to a branch invoice is shown
     * in that branch, because it paid that invoice. VOID opening
     * receivables and REVERSED payments are shown with zero effect.
     *
     * Reconciliation: total_debit - total_credit (ledger_net) should equal
     * outstanding_balance - advance_amount. Any difference (legacy folded
     * balances, returns/refunds recorded outside this ledger) is reported
     * as reconciliation_difference instead of being hidden.
     */
    public function ledger(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) {
            Response::error('Invalid customer ID.', 422);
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
        $customerStmt = $pdo->prepare(
            'SELECT id, name, phone, total_purchases, total_paid, outstanding_balance, is_walk_in
             FROM customers WHERE id = ?'
        );
        $customerStmt->execute([$id]);
        $customer = $customerStmt->fetch(PDO::FETCH_ASSOC);
        if (!$customer) {
            Response::error('Customer not found.', 404);
            return;
        }

        $entries = [];

        // Opening receivables.
        $openingSql = 'SELECT r.id, r.branch_id, b.name AS branch_name, r.amount, r.settled_amount,
                              r.remaining_amount, r.status, r.original_debt_date, r.ordering_date,
                              r.source_reference, r.notes, r.created_at
                       FROM customer_opening_receivables r
                       INNER JOIN branches b ON b.id = r.branch_id
                       WHERE r.customer_id = ?';
        $openingBindings = [$id];
        if ($branchScope !== null) {
            $openingSql .= ' AND r.branch_id = ?';
            $openingBindings[] = $branchScope;
        }
        $openingStmt = $pdo->prepare($openingSql);
        $openingStmt->execute($openingBindings);
        $branchOpeningRemainingCents = 0;
        foreach ($openingStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $isVoid = ($row['status'] ?? '') === 'VOID';
            if (!$isVoid) {
                $branchOpeningRemainingCents += self::decimalToCents((string)$row['remaining_amount']);
            }
            $unknownDate = $row['original_debt_date'] === null;
            $entries[] = [
                'id' => (int)$row['id'],
                'reference' => 'Opening Udhaar #' . (int)$row['id']
                    . ($row['source_reference'] ? ' (' . $row['source_reference'] . ')' : ''),
                // Ordering date is only the entry/FIFO date when the real
                // date is unknown; the flag stops it being shown as original.
                'date' => $unknownDate ? (string)$row['ordering_date'] : (string)$row['original_debt_date'],
                'original_date_unknown' => $unknownDate,
                'debit_cents' => $isVoid ? 0 : self::decimalToCents((string)$row['amount']),
                'credit_cents' => 0,
                'due_amount' => self::decimalToCents((string)$row['remaining_amount']) / 100,
                'payment_status' => (string)$row['status'],
                'payment_method' => null,
                'notes' => trim(($unknownDate ? 'Original date unknown. ' : '')
                    . ($isVoid ? 'Voided. ' : '') . (string)($row['notes'] ?? '')),
                'type' => 'OPENING_RECEIVABLE',
                'branch_id' => (int)$row['branch_id'],
                'branch_name' => $row['branch_name'],
                'allocations' => [],
                'type_order' => 0,
            ];
        }

        // Invoices.
        $saleSql = 'SELECT s.id, s.invoice_number, s.sale_date, s.grand_total, s.paid_amount,
                           s.due_amount, s.payment_status, s.payment_method, s.branch_id, s.status,
                           b.name AS branch_name
                    FROM sales s
                    LEFT JOIN branches b ON b.id = s.branch_id
                    WHERE s.customer_id = ?';
        $saleBindings = [$id];
        if ($branchScope !== null) {
            $saleSql .= ' AND s.branch_id = ?';
            $saleBindings[] = $branchScope;
        }
        $saleStmt = $pdo->prepare($saleSql);
        $saleStmt->execute($saleBindings);
        $branchInvoiceDueCents = 0;
        foreach ($saleStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            // VOID invoice stays visible for audit (like a VOID opening
            // receivable) but carries no debit and no due: the sale
            // never happened, and any khata money settled against it
            // remains a payment credit that surfaces as advance.
            $isVoidSale = ($row['status'] ?? '') === 'VOID';
            if (!$isVoidSale) {
                $branchInvoiceDueCents += self::decimalToCents((string)$row['due_amount']);
            }
            $entries[] = [
                'id' => (int)$row['id'],
                'reference' => (string)$row['invoice_number'],
                'date' => substr((string)$row['sale_date'], 0, 10),
                'original_date_unknown' => false,
                'debit_cents' => $isVoidSale ? 0 : self::decimalToCents((string)$row['grand_total']),
                'credit_cents' => 0,
                'due_amount' => $isVoidSale ? 0.0 : self::decimalToCents((string)$row['due_amount']) / 100,
                'payment_status' => (string)$row['payment_status'],
                'status' => (string)($row['status'] ?? 'COMPLETED'),
                'payment_method' => (string)$row['payment_method'],
                'notes' => trim(($isVoidSale ? 'Voided. ' : '')
                    . ($row['branch_id'] === null ? 'Legacy invoice: branch not recorded.' : '')),
                'type' => 'INVOICE',
                'branch_id' => $row['branch_id'] !== null ? (int)$row['branch_id'] : null,
                'branch_name' => $row['branch_name'],
                'allocations' => [],
                'type_order' => 1,
            ];
        }

        // Sales returns (F-11). The invoice debit above stays gross,
        // checkout/khata payments stay as credits, and a store-credit
        // excess already appears as its own payment credit — so the
        // only part of a return not yet in the ledger is the portion
        // that cancelled the bill's due (due offset). Crediting
        // exactly that makes debit - credit reconcile to
        // outstanding - advance after returns; cash/external refunds
        // are shown in the note with zero ledger credit (the money
        // left, it was never khata). due offset is derived from the
        // stored split: ledger_credit - (excess - cash - external).
        $returnSql = 'SELECT sr.id, sr.return_number, sr.total_refund_amount,
                             sr.cash_refund_amount, sr.external_refund_amount,
                             sr.ledger_credit_amount, sr.excess_amount,
                             sr.created_at, s.invoice_number,
                             COALESCE(sr.branch_id, s.branch_id) AS branch_id,
                             b.name AS branch_name
                      FROM sales_returns sr
                      INNER JOIN sales s ON s.id = sr.sale_id
                      LEFT JOIN branches b ON b.id = COALESCE(sr.branch_id, s.branch_id)
                      WHERE sr.customer_id = ?';
        $returnBindings = [$id];
        if ($branchScope !== null) {
            $returnSql .= ' AND COALESCE(sr.branch_id, s.branch_id) = ?';
            $returnBindings[] = $branchScope;
        }
        // BIZ-08: the khata-credit excess of a return reaches the
        // customer two ways — a Store Credit payment row (already a
        // ledger credit below) or REVERSAL allocations that restore
        // advance (no payment row; the original payment credit is
        // already counted, so without a matching return credit the
        // ledger net was higher than outstanding - advance by
        // exactly the restored amount). Map each return number to
        // its reversal allocations (branch + amount + sale branch)
        // so the return entry can credit the restored part in the
        // allocation's branch scope.
        $reversalByReturn = [];
        $revStmt = $pdo->prepare(
            "SELECT a.branch_id, a.amount, a.reversal_reason, a.created_at, s.branch_id AS sale_branch_id
             FROM customer_payment_allocations a
             LEFT JOIN sales s ON s.id = a.sale_id
             WHERE a.customer_id = ? AND a.entry_type = 'REVERSAL'
               AND a.reversal_reason LIKE 'SALES_RETURN:%'"
        );
        $revStmt->execute([$id]);
        foreach ($revStmt->fetchAll(PDO::FETCH_ASSOC) as $rev) {
            if (preg_match('/^SALES_RETURN:\s*(\S+)/', (string)$rev['reversal_reason'], $m) !== 1) {
                continue;
            }
            $reversalByReturn[$m[1]][] = [
                'branch_id' => $rev['branch_id'] !== null ? (int)$rev['branch_id'] : null,
                'sale_branch_id' => $rev['sale_branch_id'] !== null ? (int)$rev['sale_branch_id'] : null,
                'cents' => self::decimalToCents((string)$rev['amount']),
                'date' => substr((string)($rev['created_at'] ?? ''), 0, 10),
            ];
        }

        $returnStmt = $pdo->prepare($returnSql);
        $returnStmt->execute($returnBindings);
        foreach ($returnStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $totalCents = self::decimalToCents((string)$row['total_refund_amount']);
            $cashCents = self::decimalToCents((string)$row['cash_refund_amount']);
            $externalCents = self::decimalToCents((string)$row['external_refund_amount']);
            $ledgerExcessCents = self::decimalToCents((string)$row['excess_amount'])
                - $cashCents - $externalCents;
            $dueOffsetCents = max(0, min($totalCents,
                self::decimalToCents((string)$row['ledger_credit_amount'])
                - $ledgerExcessCents));
            // BIZ-08: advance restored by reversing allocations is a
            // ledger credit on this return entry (the Store Credit
            // payment part, if any, already credits separately).
            // In a branch scope only reversals of that branch count
            // here; cross-branch reversals get their own entry below.
            $restoredCents = 0;
            foreach ($reversalByReturn[(string)$row['return_number']] ?? [] as $rev) {
                if ($branchScope === null || $rev['branch_id'] === $branchScope) {
                    $restoredCents += $rev['cents'];
                }
            }
            $restoredCents = max(0, min($ledgerExcessCents, $restoredCents));
            $storeCreditCents = max(0, $ledgerExcessCents - $restoredCents);
            $noteParts = ['Return against invoice ' . (string)$row['invoice_number']
                . ': total Rs. ' . number_format($totalCents / 100, 2)];
            if ($dueOffsetCents > 0) {
                $noteParts[] = 'due cancelled Rs. ' . number_format($dueOffsetCents / 100, 2);
            }
            if ($restoredCents > 0) {
                $noteParts[] = 'advance restored Rs. ' . number_format($restoredCents / 100, 2);
            }
            if ($storeCreditCents > 0) {
                $noteParts[] = 'khata credit Rs. ' . number_format($storeCreditCents / 100, 2)
                    . ' (separate payment entry)';
            }
            if ($cashCents > 0) {
                $noteParts[] = 'cash refunded Rs. ' . number_format($cashCents / 100, 2);
            }
            if ($externalCents > 0) {
                $noteParts[] = 'external refund Rs. ' . number_format($externalCents / 100, 2);
            }
            $entries[] = [
                'id' => (int)$row['id'],
                'reference' => (string)$row['return_number'],
                'date' => substr((string)$row['created_at'], 0, 10),
                'original_date_unknown' => false,
                'debit_cents' => 0,
                'credit_cents' => $dueOffsetCents + $restoredCents,
                'due_amount' => null,
                'payment_status' => 'COMPLETED',
                'status' => 'COMPLETED',
                'payment_method' => null,
                'notes' => implode('; ', $noteParts) . '.',
                'type' => 'SALES_RETURN',
                'branch_id' => $row['branch_id'] !== null ? (int)$row['branch_id'] : null,
                'branch_name' => $row['branch_name'],
                'allocations' => [],
                'type_order' => 2,
            ];
        }

        // BIZ-08 branch scope: a reversal allocation in this branch
        // whose sale (and return entry) belongs to another branch
        // still restored advance here, so it needs its own credit
        // entry in this scope or the branch ledger cannot reconcile.
        if ($branchScope !== null) {
            foreach ($reversalByReturn as $returnNumber => $reversals) {
                foreach ($reversals as $rev) {
                    if ($rev['branch_id'] !== $branchScope
                        || $rev['sale_branch_id'] === $branchScope) {
                        continue;
                    }
                    $entries[] = [
                        'id' => 0,
                        'reference' => $returnNumber,
                        'date' => $rev['date'] !== '' ? $rev['date'] : date('Y-m-d'),
                        'original_date_unknown' => false,
                        'debit_cents' => 0,
                        'credit_cents' => $rev['cents'],
                        'due_amount' => null,
                        'payment_status' => 'COMPLETED',
                        'status' => 'COMPLETED',
                        'payment_method' => null,
                        'notes' => 'Advance restored by sales return ' . $returnNumber
                            . ' (sale in another branch).',
                        'type' => 'SALES_RETURN',
                        'branch_id' => $branchScope,
                        'branch_name' => null,
                        'allocations' => [],
                        'type_order' => 2,
                    ];
                }
            }
        }

        // Allocations, nested under payments (detail only, no running effect).
        $allocSql = 'SELECT a.id, a.payment_id, a.sale_id, a.opening_receivable_id,
                            a.entry_type, a.amount, a.branch_id, s.invoice_number, s.status AS sale_status
                     FROM customer_payment_allocations a
                     LEFT JOIN sales s ON s.id = a.sale_id
                     WHERE a.customer_id = ?';
        $allocBindings = [$id];
        if ($branchScope !== null) {
            $allocSql .= ' AND a.branch_id = ?';
            $allocBindings[] = $branchScope;
        }
        $allocSql .= ' ORDER BY a.id ASC';
        $allocStmt = $pdo->prepare($allocSql);
        $allocStmt->execute($allocBindings);
        $allocationsByPayment = [];
        $netAllocatedCents = 0;
        foreach ($allocStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cents = self::decimalToCents((string)$row['amount']);
            // Allocations to a VOID sale do not consume advance (same
            // rule as branchMoney); the detail row still shows nested.
            if (($row['sale_status'] ?? '') !== 'VOID') {
                $netAllocatedCents += ($row['entry_type'] ?? '') === 'REVERSAL' ? -$cents : $cents;
            }
            $allocationsByPayment[(int)$row['payment_id']][] = [
                'allocation_id' => (int)$row['id'],
                'target_type' => $row['sale_id'] !== null ? 'sale' : 'opening_receivable',
                'sale_id' => $row['sale_id'] !== null ? (int)$row['sale_id'] : null,
                'invoice_number' => $row['invoice_number'],
                'opening_receivable_id' => $row['opening_receivable_id'] !== null
                    ? (int)$row['opening_receivable_id'] : null,
                'entry_type' => (string)$row['entry_type'],
                'amount' => $cents / 100,
            ];
        }

        // Payments.
        $paymentSql = 'SELECT cp.id, cp.sale_id, cp.branch_id, b.name AS branch_name, cp.amount,
                              cp.payment_method, cp.payment_date, cp.reference_no, cp.notes, cp.status,
                              cp.reversed_at, cp.reversal_reason, vs.status AS sale_status
                       FROM customer_payments cp
                       LEFT JOIN branches b ON b.id = cp.branch_id
                       LEFT JOIN sales vs ON vs.id = cp.sale_id
                       WHERE cp.customer_id = ?';
        $paymentBindings = [$id];
        if ($branchScope !== null) {
            // Branch payments, plus NULL-branch checkout payments that paid
            // an invoice of this branch.
            $paymentSql .= ' AND (cp.branch_id = ? OR (cp.branch_id IS NULL AND cp.sale_id IN
                                (SELECT id FROM sales WHERE customer_id = ? AND branch_id = ?)))';
            $paymentBindings[] = $branchScope;
            $paymentBindings[] = $id;
            $paymentBindings[] = $branchScope;
        }
        $paymentStmt = $pdo->prepare($paymentSql);
        $paymentStmt->execute($paymentBindings);
        $branchPaymentCents = 0;
        foreach ($paymentStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $isReversed = ($row['status'] ?? 'COMPLETED') === 'REVERSED';
            // Checkout money of a VOID sale was refunded at void time:
            // the payment row stays COMPLETED as history but carries no
            // ledger credit (the invoice debit is also zero), so the
            // ledger still reconciles to outstanding - advance. Khata
            // payments allocated to the void sale keep their credit and
            // surface as advance.
            $isVoidCheckout = $row['branch_id'] === null
                && ($row['sale_status'] ?? '') === 'VOID';
            $amountCents = self::decimalToCents((string)$row['amount']);
            // M-01: a loading-fee-reduction Store Credit is advance
            // money, but the invoice debit above already uses the
            // REDUCED grand_total and the original checkout payment
            // still credits in full — crediting this row too would
            // count the reduction twice and break reconciliation by
            // exactly the credit. It still counts as branch advance
            // below; only the ledger credit is zero. (Sales-return
            // Store Credit keeps its credit: that invoice debit
            // stays gross.)
            $isLoadingFeeStoreCredit =
                strcasecmp(trim((string)$row['payment_method']), 'Store Credit') === 0
                && str_starts_with((string)($row['notes'] ?? ''),
                    'Khata credit from loading fee reduction on invoice #');
            // Advance is branch settlement money only: NULL-branch checkout
            // payments paid their own invoice and are never advance.
            if (!$isReversed && $row['branch_id'] !== null) {
                $branchPaymentCents += $amountCents;
            }
            $entries[] = [
                'id' => (int)$row['id'],
                'reference' => $row['reference_no'] !== null && $row['reference_no'] !== ''
                    ? (string)$row['reference_no'] : 'Payment #' . (int)$row['id'],
                'date' => substr((string)$row['payment_date'], 0, 10),
                'original_date_unknown' => false,
                'debit_cents' => 0,
                'credit_cents' => ($isReversed || $isVoidCheckout || $isLoadingFeeStoreCredit)
                    ? 0 : $amountCents,
                'due_amount' => null,
                'payment_status' => (string)($row['status'] ?? 'COMPLETED'),
                'status' => $isVoidCheckout ? 'VOID' : (string)($row['status'] ?? 'COMPLETED'),
                'payment_method' => (string)$row['payment_method'],
                'notes' => trim(($isReversed
                        ? 'Reversed payment' . ($row['reversal_reason'] ? ': ' . $row['reversal_reason'] : '') . '. '
                        : ($isVoidCheckout ? 'Refunded: sale voided. ' : ''))
                    . (string)($row['notes'] ?? '')
                    . ($isLoadingFeeStoreCredit
                        ? ' Advance from the fee reduction; the reduced invoice total already reflects it, so no separate ledger credit.'
                        : '')),
                'type' => 'PAYMENT',
                'payment_id' => (int)$row['id'],
                'reversal_reason' => $row['reversal_reason'] ?? null,
                'reversed_at' => $row['reversed_at'] ?? null,
                // Checkout/legacy payments (branch NULL) are not reversible
                // through the khata reversal endpoint; the UI hides the
                // Reverse button for them and the service rejects them.
                // BIZ-02: Store Credit (return / loading-fee khata credit)
                // is not new money received, so it is never reversible as
                // a payment either — reversing it would drop total_paid
                // though no money was returned.
                'can_reverse' => !$isReversed && $row['branch_id'] !== null
                    && strcasecmp(trim((string)$row['payment_method']), 'Store Credit') !== 0,
                'branch_id' => $row['branch_id'] !== null ? (int)$row['branch_id'] : null,
                'branch_name' => $row['branch_name'],
                'allocations' => $allocationsByPayment[(int)$row['id']] ?? [],
                'type_order' => 3,
            ];
        }

        usort($entries, static function (array $a, array $b): int {
            return [$a['date'], $a['type_order'], $a['id']]
                <=> [$b['date'], $b['type_order'], $b['id']];
        });

        $runningCents = 0;
        $totalDebitCents = 0;
        $totalCreditCents = 0;
        $ledger = [];
        foreach ($entries as $entry) {
            $runningCents += $entry['debit_cents'] - $entry['credit_cents'];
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
                'notes' => $entry['notes'] !== '' ? $entry['notes'] : null,
                'type' => $entry['type'],
                'branch_id' => $entry['branch_id'],
                'branch_name' => $entry['branch_name'],
                'allocations' => $entry['allocations'],
                'status' => $entry['status'] ?? null,
                'payment_id' => $entry['payment_id'] ?? null,
                'reversal_reason' => $entry['reversal_reason'] ?? null,
                'reversed_at' => $entry['reversed_at'] ?? null,
                'can_reverse' => $entry['can_reverse'] ?? false,
            ];
        }

        $advanceCents = $branchPaymentCents - $netAllocatedCents; // S-17 raw, see branchMoney
        $storedBalanceCents = self::decimalToCents((string)$customer['outstanding_balance']);
        $scopeOutstandingCents = $branchScope === null
            ? $storedBalanceCents
            : $branchOpeningRemainingCents + $branchInvoiceDueCents;
        $ledgerNetCents = $totalDebitCents - $totalCreditCents;

        // Scoped view: customer totals are the branch figures, and a
        // cashier never receives the global stored balance (the stored
        // figure is reported as the branch outstanding instead). ADMIN
        // all-branch view keeps the global stored totals.
        $customerTotals = [
            'total_purchases' => self::decimalToCents((string)$customer['total_purchases']) / 100,
            'total_paid' => self::decimalToCents((string)$customer['total_paid']) / 100,
            'outstanding_balance' => $storedBalanceCents / 100,
        ];
        $reportedStoredCents = $storedBalanceCents;
        if ($branchScope !== null) {
            $money = self::branchMoney($pdo, $branchScope, $id);
            $m = $money[$id] ?? null;
            if ($m !== null) {
                $customerTotals = [
                    'total_purchases' => $m['total_purchases'],
                    'total_paid' => $m['total_paid'],
                    'outstanding_balance' => $scopeOutstandingCents / 100,
                ];
            }
            if (!$isAdmin) {
                $reportedStoredCents = $scopeOutstandingCents;
            }
        }

        Response::success([
            'customer' => [
                'id' => (int)$customer['id'],
                'name' => (string)$customer['name'],
                'total_purchases' => $customerTotals['total_purchases'],
                'total_paid' => $customerTotals['total_paid'],
                'outstanding_balance' => $customerTotals['outstanding_balance'],
            ],
            'ledger' => $ledger,
            'summary' => [
                'branch_id' => $branchScope,
                'branch_scope' => $branchScope === null ? 'ALL_BRANCHES' : 'BRANCH',
                'outstanding_balance' => $scopeOutstandingCents / 100,
                'stored_outstanding_balance' => $reportedStoredCents / 100,
                'advance_amount' => $advanceCents / 100,
                'advance_inconsistent' => $advanceCents < 0,
                'total_debit' => $totalDebitCents / 100,
                'total_credit' => $totalCreditCents / 100,
                'ledger_net' => $ledgerNetCents / 100,
                'reconciliation_difference' =>
                    ($ledgerNetCents - ($scopeOutstandingCents - $advanceCents)) / 100,
            ],
        ]);
    }


    /**
     * GET /api/customers/{id}/invoices
     *
     * All invoices of one customer in one place (customer found by
     * unique mobile number), newest first. Branch security matches the
     * ledger: a cashier only ever sees own-branch invoices and branch
     * money figures; ADMIN sees all branches (or ?branch_id= for one).
     * Summary totals exclude VOID invoices (voided count reported
     * separately). Supports ?search= (invoice number), ?status=
     * (COMPLETED|VOID), ?payment_status= (PAID|PARTIAL|DUE),
     * ?limit= (default 50, max 200) and ?offset= for 50+ bill
     * customers; summary always covers the full scoped history,
     * not just the returned page or the active filter.
     */
    public function invoices(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        $branchScope = self::readBranchScope($session, $request->query('branch_id'));
        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) {
            Response::error('Invalid customer ID.', 422);
            return;
        }

        $limit = (int)($request->query('limit', 50));
        $limit = max(1, min(200, $limit));
        $offset = max(0, (int)($request->query('offset', 0)));
        $search = trim((string)($request->query('search', '') ?? ''));
        $status = strtoupper(trim((string)($request->query('status', '') ?? '')));
        $paymentStatus = strtoupper(trim((string)($request->query('payment_status', '') ?? '')));
        if ($status !== '' && $status !== 'ALL' && !in_array($status, ['COMPLETED', 'VOID'], true)) {
            Response::error('Status must be COMPLETED or VOID.', 422);
            return;
        }
        if ($paymentStatus !== '' && $paymentStatus !== 'ALL'
            && !in_array($paymentStatus, ['PAID', 'PARTIAL', 'DUE'], true)) {
            Response::error('Payment status must be PAID, PARTIAL or DUE.', 422);
            return;
        }

        $pdo = Database::getConnection();
        $customerStmt = $pdo->prepare(
            'SELECT id, name, phone, email, address, credit_limit,
                    total_purchases, total_paid, outstanding_balance, is_walk_in
             FROM customers WHERE id = ?'
        );
        $customerStmt->execute([$id]);
        $customer = $customerStmt->fetch(PDO::FETCH_ASSOC);
        if (!$customer) {
            Response::error('Customer not found.', 404);
            return;
        }

        $scopeSql = ' FROM sales s WHERE s.customer_id = ?';
        $scopeBindings = [$id];
        if ($branchScope !== null) {
            $scopeSql .= ' AND s.branch_id = ?';
            $scopeBindings[] = $branchScope;
        }

        // Full-history summary for the scope (VOID excluded from money).
        $summaryStmt = $pdo->prepare(
            "SELECT
                SUM(CASE WHEN s.status = 'COMPLETED' THEN 1 ELSE 0 END) AS bills_count,
                SUM(CASE WHEN s.status = 'VOID' THEN 1 ELSE 0 END) AS void_count,
                COALESCE(SUM(CASE WHEN s.status = 'COMPLETED' THEN COALESCE(s.net_total, s.grand_total) ELSE 0 END), 0) AS total_amount,
                COALESCE(SUM(CASE WHEN s.status = 'COMPLETED' THEN s.paid_amount ELSE 0 END), 0) AS total_paid_invoices,
                COALESCE(SUM(CASE WHEN s.status = 'COMPLETED' THEN s.due_amount ELSE 0 END), 0) AS total_due,
                MAX(CASE WHEN s.status = 'COMPLETED' THEN s.sale_date END) AS last_purchase_date"
            . $scopeSql
        );
        $summaryStmt->execute($scopeBindings);
        $agg = $summaryStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        // Customer money totals: branch figures for a scoped view,
        // global stored totals only for ADMIN all-branch view.
        $totalPurchases = self::decimalToCents((string)$customer['total_purchases']) / 100;
        $totalPaid = self::decimalToCents((string)$customer['total_paid']) / 100;
        $outstanding = self::decimalToCents((string)$customer['outstanding_balance']) / 100;
        $advance = 0.0;
        if ($branchScope !== null) {
            $money = self::branchMoney($pdo, $branchScope, $id);
            $m = $money[$id] ?? null;
            if ($m !== null) {
                $totalPurchases = $m['total_purchases'];
                $totalPaid = $m['total_paid'];
                $outstanding = $m['outstanding_balance'];
                $advance = $m['advance_amount'];
            }
        } else {
            // Global advance: completed khata payments minus net
            // allocations (allocations to VOID sales excluded, same
            // rule as the ledger). S-17: raw, no zero floor.
            $advanceStmt = $pdo->prepare(
                "SELECT
                    (SELECT COALESCE(SUM(cp.amount), 0) FROM customer_payments cp
                      WHERE cp.customer_id = ? AND cp.branch_id IS NOT NULL
                        AND cp.status = 'COMPLETED') AS payments,
                    (SELECT COALESCE(SUM(CASE WHEN a.entry_type = 'REVERSAL' THEN -a.amount ELSE a.amount END), 0)
                       FROM customer_payment_allocations a
                      WHERE a.customer_id = ?
                        AND NOT EXISTS (SELECT 1 FROM sales vs
                                         WHERE vs.id = a.sale_id AND vs.status = 'VOID')) AS net_alloc"
            );
            $advanceStmt->execute([$id, $id]);
            $adv = $advanceStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $advance = (self::decimalToCents((string)($adv['payments'] ?? '0'))
                - self::decimalToCents((string)($adv['net_alloc'] ?? '0'))) / 100;
        }

        // Filtered page.
        $filterSql = $scopeSql;
        $filterBindings = $scopeBindings;
        if ($search !== '') {
            $filterSql .= ' AND ' . SearchHelper::clause('s.invoice_number', '?');
            $filterBindings[] = SearchHelper::contains($search);
        }
        if ($status !== '' && $status !== 'ALL') {
            $filterSql .= ' AND s.status = ?';
            $filterBindings[] = $status;
        }
        if ($paymentStatus !== '' && $paymentStatus !== 'ALL') {
            $filterSql .= ' AND s.payment_status = ?';
            $filterBindings[] = $paymentStatus;
        }

        $countStmt = $pdo->prepare('SELECT COUNT(*)' . $filterSql);
        $countStmt->execute($filterBindings);
        $filteredCount = (int)$countStmt->fetchColumn();

        $listStmt = $pdo->prepare(
            'SELECT s.id, s.invoice_number, s.sale_date, s.grand_total,
                    s.paid_amount, s.due_amount, s.payment_status,
                    s.payment_method, s.delivery_status, s.status,
                    s.branch_id, b.name AS branch_name,
                    u.name AS cashier_name,
                    (SELECT COUNT(*) FROM sale_items si WHERE si.sale_id = s.id) AS items_count'
            . str_replace('FROM sales s', 'FROM sales s
                    LEFT JOIN branches b ON b.id = s.branch_id
                    LEFT JOIN users u ON u.id = s.cashier_id', $filterSql)
            . ' ORDER BY s.sale_date DESC, s.id DESC LIMIT ? OFFSET ?'
        );
        $pos = 1;
        foreach ($filterBindings as $binding) {
            $listStmt->bindValue($pos++, $binding);
        }
        $listStmt->bindValue($pos++, $limit, PDO::PARAM_INT);
        $listStmt->bindValue($pos, $offset, PDO::PARAM_INT);
        $listStmt->execute();

        $invoices = [];
        foreach ($listStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $invoices[] = [
                'id' => (int)$row['id'],
                'invoice_number' => (string)$row['invoice_number'],
                'sale_date' => (string)$row['sale_date'],
                'grand_total' => self::decimalToCents((string)$row['grand_total']) / 100,
                'paid_amount' => self::decimalToCents((string)$row['paid_amount']) / 100,
                'due_amount' => self::decimalToCents((string)$row['due_amount']) / 100,
                'payment_status' => (string)$row['payment_status'],
                'payment_method' => (string)$row['payment_method'],
                'delivery_status' => $row['delivery_status'],
                'status' => (string)($row['status'] ?? 'COMPLETED'),
                'branch_id' => $row['branch_id'] !== null ? (int)$row['branch_id'] : null,
                'branch_name' => $row['branch_name'],
                'cashier_name' => $row['cashier_name'],
                'items_count' => (int)$row['items_count'],
            ];
        }

        Response::success([
            'customer' => [
                'id' => (int)$customer['id'],
                'name' => (string)$customer['name'],
                'phone' => $customer['phone'],
                'email' => self::isAdmin($session) ? $customer['email'] : null,
                'address' => self::isAdmin($session) ? $customer['address'] : null,
                'is_walk_in' => (int)$customer['is_walk_in'],
                'total_purchases' => $totalPurchases,
                'total_paid' => $totalPaid,
                'outstanding_balance' => $outstanding,
                'advance_amount' => $advance,
            ],
            'summary' => [
                'branch_id' => $branchScope,
                'branch_scope' => $branchScope === null ? 'ALL_BRANCHES' : 'BRANCH',
                'total_bills' => (int)($agg['bills_count'] ?? 0),
                'void_bills' => (int)($agg['void_count'] ?? 0),
                'total_amount' => self::decimalToCents((string)($agg['total_amount'] ?? '0')) / 100,
                'total_paid_invoices' => self::decimalToCents((string)($agg['total_paid_invoices'] ?? '0')) / 100,
                'total_due' => self::decimalToCents((string)($agg['total_due'] ?? '0')) / 100,
                'outstanding_balance' => $outstanding,
                'advance_amount' => $advance,
                'last_purchase_date' => $agg['last_purchase_date'] ?? null,
            ],
            'invoices' => $invoices,
            'pagination' => [
                'limit' => $limit,
                'offset' => $offset,
                'filtered_count' => $filteredCount,
                'has_more' => ($offset + count($invoices)) < $filteredCount,
            ],
        ]);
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

    /**
     * POST /api/customers/{id}/payments (Khata Ledger Settlement)
     *
     * Stage 2C: allocation, branch isolation, cash-shift, advance and
     * idempotency rules live in CustomerPaymentService, shared with the
     * invoice-specific payment endpoint.
     */
    public function recordPayment(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        self::assertWriteBranch($session, $request->body('branch_id'));
        $id = (int)($params['id'] ?? 0);
        if ($id <= 0) {
            Response::error('Invalid customer ID.', 422);
            return;
        }

        // BE-14: required; the frontend sends a stable key and the
        // payment service replays a retry instead of duplicating it.
        $idempotencyKey = Idempotency::requireKey($request, 'record a customer payment');

        try {
            $result = CustomerPaymentService::recordGeneralPayment($session, $id, [
                'amount' => $request->body('amount'),
                'payment_method' => $request->body('payment_method', 'Cash'),
                'reference_no' => $request->body('reference_no'),
                'notes' => $request->body('notes'),
                'idempotency_key' => $idempotencyKey,
            ], $request->getClientIp());
        } catch (CustomerPaymentException $e) {
            Response::error($e->getMessage(), $e->status());
            return;
        } catch (\Throwable $e) {
            error_log('Failed to record customer payment: ' . $e->getMessage());
            Response::error('Unable to record customer payment. Please check details and try again.', 500);
            return;
        }

        if (!self::isAdmin($session)) {
            // The service reports global new_balance/total_paid; a cashier
            // gets the session-branch figures instead.
            $money = self::branchMoney(
                Database::getConnection(),
                (int)$session['branchId'],
                $id
            );
            if (isset($money[$id])) {
                $result['new_balance'] = $money[$id]['outstanding_balance'];
                $result['total_paid'] = $money[$id]['total_paid'];
                $result['advance_amount'] = $money[$id]['advance_amount'];
            }
        }

        Response::success(
            $result,
            $result['idempotent_replay']
                ? 'Payment already recorded. Returning the original payment.'
                : 'Khata payment recorded and allocated successfully!',
            $result['idempotent_replay'] ? 200 : 201
        );
    }

    /**
     * POST /api/customers/{id}/payments/{paymentId}/reverse (Stage 2E)
     *
     * ADMIN only, mandatory reason, full reversal only. Allocation,
     * drawer, branch and money rules live in CustomerPaymentService,
     * shared with the payment recording endpoints.
     */
    public function reversePayment(Request $request, array $params = []): void
    {
        $session = Auth::requireAuth($request);
        Auth::requireAdmin($session);
        $id = (int)($params['id'] ?? 0);
        $paymentId = (int)($params['paymentId'] ?? 0);
        if ($id <= 0 || $paymentId <= 0) {
            Response::error('Invalid customer or payment ID.', 422);
            return;
        }

        try {
            $result = CustomerPaymentService::reversePayment(
                $session,
                $id,
                $paymentId,
                $request->body('reason'),
                $request->getClientIp()
            );
        } catch (CustomerPaymentException $e) {
            Response::error($e->getMessage(), $e->status());
            return;
        } catch (\Throwable $e) {
            error_log('Failed to reverse customer payment: ' . $e->getMessage());
            Response::error('Unable to reverse customer payment. Please check details and try again.', 500);
            return;
        }

        Response::success($result, 'Payment reversed successfully. Udhaar has been reopened.');
    }
}
