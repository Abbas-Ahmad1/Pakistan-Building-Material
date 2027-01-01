<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;

/**
 * Stage 2C: customer payment allocation.
 *
 * One service backs both the general khata payment endpoint and the
 * invoice-specific payment endpoint so allocation, branch, drawer,
 * idempotency, audit and money rules cannot drift apart.
 *
 * Rules:
 * - Money is handled in integer cents. No float arithmetic is used for
 *   payment, allocation, balance or advance calculations.
 * - Payment branch is always the session branch. A general payment only
 *   settles opening receivables and invoices from that branch. Legacy
 *   invoices with branch_id NULL are not settled automatically, because
 *   their branch is unknown; they need an explicit data correction first.
 * - General allocation is oldest-first across opening receivables and
 *   invoices. Opening receivables order by ordering_date, invoices by the
 *   calendar date of sale_date. On the same date an opening receivable is
 *   settled before an invoice (it represents pre-system debt), then by id.
 * - Every settled amount creates an immutable ALLOCATION row. Excess over
 *   the branch due is advance: payment amount minus allocations. There is
 *   no advances table and outstanding_balance never goes below zero.
 * - Cash requires the signed-in cashier's own OPEN shift in the session
 *   branch. The shift row is locked inside the transaction, and drawer
 *   close locks the same row before aggregating, so a payment cannot slip
 *   into a shift while it is being closed. Non-cash payments have no shift.
 * - Idempotency-Key is optional for backward compatibility (the current
 *   frontend does not send it). When supplied, the same key and same
 *   canonical request returns the original payment without duplicating it;
 *   the same key with a different request is a 409 conflict.
 * - Lock order is customer, branch, shift, then targets. This matches the
 *   Stage 2B opening-receivable lock order (customer first).
 *
 * Stage 2E adds full payment reversal (reversePayment): ADMIN only,
 * mandatory reason, REVERSAL allocation rows reopen every target the
 * payment settled (including targets its advance was later consumed by),
 * and cash is paid back out of the current OPEN shift so a closed
 * original shift report never changes.
 */
class CustomerPaymentService
{
    /** Canonical settlement methods accepted from the existing frontend. */
    private const METHODS = [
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
    ];

    /**
     * Record a general khata payment and allocate it oldest-first.
     *
     * @param array $session Auth session (userId, branchId, role).
     * @param array $input Raw amount/payment_method/reference_no/notes and
     *                     optional idempotency_key values.
     * @return array Result payload for Response::success data.
     * @throws CustomerPaymentException Expected validation/state failure.
     */
    public static function recordGeneralPayment(array $session, int $customerId, array $input, string $ip): array
    {
        $payment = self::normalizeInput($input, 'Khata settlement');
        $branchId = self::sessionBranchId($session);
        $userId = (int)($session['userId'] ?? 0);
        $hash = self::requestHash('general', $customerId, null, $branchId, $userId, $payment);

        return self::runIdempotently($payment['idempotency_key'], $hash, static function () use (
            $session, $customerId, $payment, $branchId, $userId, $hash, $ip
        ): array {
            $pdo = Database::getConnection();
            Database::beginTransaction();
            try {
                $replay = self::findReplay($pdo, $payment['idempotency_key'], $hash);
                if ($replay !== null) {
                    Database::commit();
                    return $replay;
                }

                $customer = self::lockCustomer($pdo, $customerId);
                if ((int)$customer['is_walk_in'] === 1) {
                    throw new CustomerPaymentException(
                        'General khata payment cannot be recorded for the walk-in customer. Select a named customer.'
                    );
                }
                self::lockActiveBranch($pdo, $branchId);
                $shiftId = self::lockCashShiftIfNeeded($pdo, $payment['method'], $branchId, $userId);

                $targets = self::lockGeneralTargets($pdo, $customerId, $branchId);
                $paymentId = self::insertPayment(
                    $pdo, $customerId, $branchId, $shiftId, null, $payment, $userId, $hash
                );

                $remainingCents = $payment['amount_cents'];
                $allocations = [];
                foreach ($targets as $target) {
                    if ($remainingCents <= 0) {
                        break;
                    }
                    $allocateCents = min($remainingCents, $target['remaining_cents']);
                    if ($allocateCents <= 0) {
                        continue;
                    }
                    $allocations[] = self::applyAllocation(
                        $pdo, $paymentId, $customerId, $branchId, $userId, $target, $allocateCents
                    );
                    $remainingCents -= $allocateCents;
                }

                $allocatedCents = $payment['amount_cents'] - $remainingCents;
                $newBalanceCents = self::updateCustomerTotals(
                    $pdo, $customer, $payment['amount_cents'], $allocatedCents
                );

                self::insertAudit(
                    $pdo,
                    $userId,
                    'CUSTOMER_KHATA_PAYMENT',
                    'Customers',
                    $customerId,
                    sprintf(
                        'Received Rs. %s from customer #%d (%s) via %s at branch #%d%s. Payment #%d, allocated Rs. %s, advance Rs. %s.',
                        self::formatCents($payment['amount_cents']),
                        $customerId,
                        (string)$customer['name'],
                        $payment['method'],
                        $branchId,
                        $shiftId !== null ? ' shift #' . $shiftId : '',
                        $paymentId,
                        self::formatCents($allocatedCents),
                        self::formatCents($remainingCents)
                    ),
                    $ip
                );

                Database::commit();

                return self::result(
                    $paymentId, $customerId, $branchId, $shiftId, null, $payment,
                    $allocatedCents, $remainingCents, $newBalanceCents, $allocations, false
                );
            } catch (\Throwable $e) {
                Database::rollBack();
                throw $e;
            }
        });
    }

    /**
     * Record a payment against one invoice. Excess over the invoice due is
     * rejected with 422; it is never silently capped and never becomes an
     * advance through this endpoint.
     *
     * @throws CustomerPaymentException Expected validation/state failure.
     */
    public static function recordInvoicePayment(array $session, int $saleId, array $input, string $ip): array
    {
        $payment = self::normalizeInput($input, null);
        $branchId = self::sessionBranchId($session);
        $userId = (int)($session['userId'] ?? 0);
        $hash = self::requestHash('invoice', null, $saleId, $branchId, $userId, $payment);

        return self::runIdempotently($payment['idempotency_key'], $hash, static function () use (
            $saleId, $payment, $branchId, $userId, $hash, $ip
        ): array {
            $pdo = Database::getConnection();

            // The customer row must be locked first (Stage 2B lock order),
            // so resolve the invoice's customer before starting, then
            // re-read and re-check the invoice under lock inside.
            $lookup = $pdo->prepare('SELECT customer_id FROM sales WHERE id = ?');
            $lookup->execute([$saleId]);
            $customerIdValue = $lookup->fetchColumn();
            if ($customerIdValue === false) {
                throw new CustomerPaymentException('Invoice not found.', 404);
            }
            $customerId = (int)$customerIdValue;

            Database::beginTransaction();
            try {
                $replay = self::findReplay($pdo, $payment['idempotency_key'], $hash);
                if ($replay !== null) {
                    Database::commit();
                    return $replay;
                }

                // A walk-in invoice may still be settled here because the
                // target invoice is explicit, unlike a general payment.
                $customer = self::lockCustomer($pdo, $customerId);
                self::lockActiveBranch($pdo, $branchId);
                $shiftId = self::lockCashShiftIfNeeded($pdo, $payment['method'], $branchId, $userId);

                $saleStmt = $pdo->prepare(
                    'SELECT id, invoice_number, customer_id, branch_id, paid_amount, due_amount,
                            payment_method, payment_status, shift_id, sale_date, status
                     FROM sales WHERE id = ? FOR UPDATE'
                );
                $saleStmt->execute([$saleId]);
                $sale = $saleStmt->fetch(PDO::FETCH_ASSOC);
                if (!$sale || (int)$sale['customer_id'] !== $customerId) {
                    throw new CustomerPaymentException('Invoice not found.', 404);
                }
                if (($sale['status'] ?? 'COMPLETED') === 'VOID') {
                    throw new CustomerPaymentException(
                        'This invoice has been voided and cannot receive payments.',
                        409
                    );
                }
                if ($sale['branch_id'] === null) {
                    throw new CustomerPaymentException(
                        'This invoice has no branch recorded, so it cannot be settled automatically. Please correct the invoice branch first.'
                    );
                }
                if ((int)$sale['branch_id'] !== $branchId) {
                    throw new CustomerPaymentException(
                        'Forbidden: This invoice belongs to another branch. Switch to that branch to record its payment.',
                        403
                    );
                }

                $dueCents = self::decimalToCents((string)$sale['due_amount']);
                if ($dueCents <= 0) {
                    throw new CustomerPaymentException('This invoice has already been fully paid.');
                }
                if ($payment['amount_cents'] > $dueCents) {
                    throw new CustomerPaymentException(sprintf(
                        'Payment amount Rs. %s is greater than the invoice due amount Rs. %s. Excess payment against a specific invoice is not accepted.',
                        self::formatCents($payment['amount_cents']),
                        self::formatCents($dueCents)
                    ));
                }

                if ($payment['reference_no'] === null) {
                    $payment['reference_no'] = (string)$sale['invoice_number'];
                }
                if ($payment['notes'] === null) {
                    $payment['notes'] = 'Settlement against invoice ' . (string)$sale['invoice_number'];
                }

                $paymentId = self::insertPayment(
                    $pdo, $customerId, $branchId, $shiftId, $saleId, $payment, $userId, $hash
                );

                $target = [
                    'type' => 'sale',
                    'id' => $saleId,
                    'invoice_number' => (string)$sale['invoice_number'],
                    'paid_cents' => self::decimalToCents((string)$sale['paid_amount']),
                    'remaining_cents' => $dueCents,
                ];
                $allocation = self::applyAllocation(
                    $pdo, $paymentId, $customerId, $branchId, $userId, $target, $payment['amount_cents']
                );

                $newBalanceCents = self::updateCustomerTotals(
                    $pdo, $customer, $payment['amount_cents'], $payment['amount_cents']
                );

                self::insertAudit(
                    $pdo,
                    $userId,
                    'RECORD_PAYMENT',
                    'Sales',
                    $saleId,
                    sprintf(
                        'Received Rs. %s against invoice #%s from customer #%d (%s) via %s at branch #%d%s. Payment #%d.',
                        self::formatCents($payment['amount_cents']),
                        (string)$sale['invoice_number'],
                        $customerId,
                        (string)$customer['name'],
                        $payment['method'],
                        $branchId,
                        $shiftId !== null ? ' shift #' . $shiftId : '',
                        $paymentId
                    ),
                    $ip
                );

                Database::commit();

                $result = self::result(
                    $paymentId, $customerId, $branchId, $shiftId, $saleId, $payment,
                    $payment['amount_cents'], 0, $newBalanceCents, [$allocation], false
                );
                // Backward-compatible invoice fields for the existing UI.
                $result['invoice_number'] = (string)$sale['invoice_number'];
                $result['paid_amount'] = $allocation['paid_amount_after'];
                $result['due_amount'] = $allocation['due_amount_after'];
                $result['payment_status'] = $allocation['status_after'];
                return $result;
            } catch (\Throwable $e) {
                Database::rollBack();
                throw $e;
            }
        });
    }

    /**
     * Stage 2D: consume existing customer advance against a newly created
     * debt target (opening receivable or credit sale due).
     *
     * Caller contract: already inside a transaction, customer row already
     * locked FOR UPDATE (Stage 2B/2C lock order: customer first), and the
     * target row already inserted. This method locks the customer's
     * COMPLETED payments in the same branch oldest-first, creates immutable
     * ALLOCATION rows from their unallocated remainders, and updates the
     * target's settled/paid/due/status. It deliberately does NOT touch
     * customers.total_paid (the advance was counted when originally
     * received) and does NOT touch outstanding_balance: the caller adds
     * only (new debt - advance applied) to the balance, so a fully
     * advance-covered debt leaves the balance unchanged.
     *
     * Initial checkout payments have branch_id NULL, so the branch filter
     * excludes them: they were payment for their own invoice, not advance.
     * Advance allocation is not new cash. For a Cash-method sale in the
     * current shift, paid_amount rises by the allocation, but the Stage 2C
     * drawer formula subtracts settlement allocations on Cash sales and
     * adds the original customer cash payment in the shift it was received,
     * so the cash is counted exactly once, in the receiving shift.
     *
     * @param array $target ['type' => 'sale'|'opening_receivable', 'id' => int,
     *                      'remaining_cents' => int, plus 'paid_cents' and
     *                      'invoice_number' for a sale, or 'settled_cents'
     *                      and 'amount_cents' for an opening receivable]
     * @return array{advance_applied: float, advance_remaining: float, allocations: array}
     */
    public static function consumeAdvance(
        PDO $pdo,
        int $customerId,
        int $branchId,
        array $target,
        int $userId
    ): array {
        $remainingCents = (int)($target['remaining_cents'] ?? 0);
        if ($remainingCents <= 0 || $customerId <= 0 || $branchId <= 0) {
            return ['advance_applied' => 0.0, 'advance_remaining' => 0.0, 'allocations' => []];
        }

        $paymentStmt = $pdo->prepare(
            "SELECT id, amount FROM customer_payments
             WHERE customer_id = ? AND branch_id = ? AND status = 'COMPLETED'
             ORDER BY payment_date ASC, id ASC
             FOR UPDATE"
        );
        $paymentStmt->execute([$customerId, $branchId]);
        $payments = $paymentStmt->fetchAll(PDO::FETCH_ASSOC);
        if ($payments === []) {
            return ['advance_applied' => 0.0, 'advance_remaining' => 0.0, 'allocations' => []];
        }

        // Net allocated per payment (ALLOCATION minus REVERSAL), read after
        // locking the payment rows so a concurrent allocation/reversal
        // cannot change a remainder underneath us.
        $netStmt = $pdo->prepare(
            "SELECT payment_id,
                    COALESCE(SUM(CASE WHEN entry_type = 'REVERSAL' THEN -amount ELSE amount END), 0) AS net_allocated
             FROM customer_payment_allocations
             WHERE customer_id = ? AND branch_id = ?
             GROUP BY payment_id"
        );
        $netStmt->execute([$customerId, $branchId]);
        $netByPayment = [];
        foreach ($netStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $netByPayment[(int)$row['payment_id']] = self::decimalToCents((string)$row['net_allocated']);
        }

        $advanceBeforeCents = 0;
        $remainders = [];
        foreach ($payments as $payment) {
            $remainderCents = self::decimalToCents((string)$payment['amount'])
                - ($netByPayment[(int)$payment['id']] ?? 0);
            if ($remainderCents > 0) {
                $remainders[] = ['payment_id' => (int)$payment['id'], 'remainder_cents' => $remainderCents];
                $advanceBeforeCents += $remainderCents;
            }
        }

        $allocations = [];
        $appliedCents = 0;
        foreach ($remainders as $remainder) {
            if ($remainingCents <= 0) {
                break;
            }
            $allocateCents = min($remainingCents, $remainder['remainder_cents']);
            $allocations[] = self::applyAllocation(
                $pdo, $remainder['payment_id'], $customerId, $branchId, $userId, $target, $allocateCents
            );
            // Keep the in-memory target in step for the next allocation row.
            $target['remaining_cents'] -= $allocateCents;
            if ($target['type'] === 'sale') {
                $target['paid_cents'] = (int)($target['paid_cents'] ?? 0) + $allocateCents;
            } else {
                $target['settled_cents'] = (int)($target['settled_cents'] ?? 0) + $allocateCents;
            }
            $remainingCents -= $allocateCents;
            $appliedCents += $allocateCents;
        }

        return [
            'advance_applied' => $appliedCents / 100,
            'advance_remaining' => max(0, $advanceBeforeCents - $appliedCents) / 100,
            'allocations' => $allocations,
        ];
    }


    /**
     * Stage 2E: reverse a whole customer payment.
     *
     * ADMIN only (enforced by the controller and re-checked here),
     * mandatory reason, full reversal only. The original payment and its
     * ALLOCATION rows are preserved; one REVERSAL row is created per net
     * allocation, reopening every target the payment settled — including
     * a later sale/opening receivable that consumed this payment's
     * advance, because those allocations also carry this payment_id.
     *
     * Money: total_paid falls by the full payment amount,
     * outstanding_balance rises by the net allocated amount, and the
     * payment's advance (amount minus net allocations) disappears because
     * advance calculations only count COMPLETED payments. If total_paid
     * would go negative the data is already inconsistent, so the reversal
     * is rejected for manual review instead of silently clamping.
     *
     * Branch: the ADMIN must be signed in to the payment's branch, for
     * cash and non-cash alike, so branch accountability and the drawer
     * cash-out stay in the branch that received the money. Legacy and
     * checkout payments have branch_id NULL (checkout money paid its own
     * invoice and is represented by the sale in the drawer); they cannot
     * be reversed here and need the sale return/correction process.
     *
     * Store Credit payments are never reversible here (BIZ-02): they
     * are return/loading-fee khata credit, not money received.
     *
     * Cash: the ADMIN's own current OPEN shift in that branch is locked
     * and recorded as reversal_shift_id. CashDrawerController counts the
     * cash-out in that shift; the original receiving shift, open or
     * closed, is never rewritten. Non-cash reversal needs no shift.
     *
     * Lock order: customer, payment, branch, shift, targets — the same
     * customer-first order as Stage 2B/2C/2D. A second reversal (or a
     * double-submit) finds status REVERSED under lock and gets 409.
     *
     * @throws CustomerPaymentException Expected validation/state failure.
     */
    public static function reversePayment(
        array $session,
        int $customerId,
        int $paymentId,
        mixed $reasonInput,
        string $ip
    ): array {
        if (($session['role'] ?? '') !== 'ADMIN') {
            throw new CustomerPaymentException(
                'Forbidden: Administrator privileges required for this action.',
                403
            );
        }
        $reason = self::optionalText($reasonInput, 255);
        if ($reason === false || $reason === null) {
            throw new CustomerPaymentException(
                'A reason is required to reverse a payment (at most 255 characters).'
            );
        }
        $branchId = self::sessionBranchId($session);
        $userId = (int)($session['userId'] ?? 0);

        $pdo = Database::getConnection();
        Database::beginTransaction();
        try {
            $customer = self::lockCustomer($pdo, $customerId);

            $paymentStmt = $pdo->prepare(
                'SELECT id, customer_id, branch_id, shift_id, sale_id, amount,
                        payment_method, status, reference_no
                 FROM customer_payments WHERE id = ? FOR UPDATE'
            );
            $paymentStmt->execute([$paymentId]);
            $payment = $paymentStmt->fetch(PDO::FETCH_ASSOC);
            if (!$payment || (int)$payment['customer_id'] !== $customerId) {
                throw new CustomerPaymentException('Payment not found for this customer.', 404);
            }
            if (($payment['status'] ?? '') === 'REVERSED') {
                throw new CustomerPaymentException('This payment has already been reversed.', 409);
            }
            if (($payment['status'] ?? '') !== 'COMPLETED') {
                throw new CustomerPaymentException('Only a completed payment can be reversed.', 409);
            }
            // BIZ-02: Store Credit is khata credit created by a sales
            // return or a loading-fee reduction, not new money received
            // from the customer. Reversing it here would drop total_paid
            // (and reopen targets) though no money is handed back, so it
            // is rejected outright; a wrongly created credit needs a
            // separate correction, never a payment reversal.
            if (strcasecmp(trim((string)$payment['payment_method']), 'Store Credit') === 0) {
                throw new CustomerPaymentException(
                    'Store Credit cannot be reversed as a payment: it is khata credit from a sales return '
                    . 'or loading-fee reduction, not money received from the customer, so reversing it would '
                    . 'wrongly reduce the customer total paid. If this credit was created in error, it needs '
                    . 'a separate correction instead.',
                    422
                );
            }
            if ($payment['branch_id'] === null) {
                throw new CustomerPaymentException(
                    'This is a checkout or legacy payment with no branch recorded, so it cannot be reversed here. '
                    . 'Use the sale return or correction process for checkout money.'
                );
            }
            if ((int)$payment['branch_id'] !== $branchId) {
                throw new CustomerPaymentException(
                    'Forbidden: This payment belongs to another branch. Switch to that branch to reverse it.',
                    403
                );
            }

            self::lockActiveBranch($pdo, $branchId);
            $method = (string)$payment['payment_method'];
            $reversalShiftId = self::lockCashShiftIfNeeded(
                $pdo, $method, $branchId, $userId, 'reversing a cash payment'
            );

            $amountCents = self::decimalToCents((string)$payment['amount']);
            $totalPaidCents = self::decimalToCents((string)$customer['total_paid']);
            if ($totalPaidCents < $amountCents) {
                throw new CustomerPaymentException(
                    'Customer total paid is less than this payment amount, so the ledger is inconsistent. '
                    . 'Please review the customer ledger manually before reversing.',
                    409
                );
            }

            // Net allocations of this payment: each ALLOCATION amount
            // minus the SUM of REVERSAL amounts pointing at it. A sales
            // return credit can partially reverse an allocation (e.g.
            // Rs. 400 of Rs. 1,000), so an allocation with a REVERSAL row
            // is NOT fully reversed: only its remaining net (Rs. 600)
            // reopens here, and a further REVERSAL row records that
            // remainder (migration 019 allows several REVERSAL rows per
            // allocation). This includes advance-consumption allocations
            // created later against new debt.
            $allocStmt = $pdo->prepare(
                "SELECT a.id, a.sale_id, a.opening_receivable_id,
                        a.amount - COALESCE(r.reversed_amount, 0) AS net_amount
                 FROM customer_payment_allocations a
                 LEFT JOIN (
                     SELECT reversal_of_allocation_id, SUM(amount) AS reversed_amount
                     FROM customer_payment_allocations
                     WHERE entry_type = 'REVERSAL'
                     GROUP BY reversal_of_allocation_id
                 ) r ON r.reversal_of_allocation_id = a.id
                 WHERE a.payment_id = ? AND a.entry_type = 'ALLOCATION'
                 ORDER BY a.id ASC"
            );
            $allocStmt->execute([$paymentId]);
            $allocations = [];
            foreach ($allocStmt->fetchAll(PDO::FETCH_ASSOC) as $allocation) {
                $netCents = self::decimalToCents((string)$allocation['net_amount']);
                if ($netCents < 0) {
                    throw new CustomerPaymentException(
                        'Allocations of this payment have been reversed by more than their amount, '
                        . 'so the ledger is inconsistent. Please review the customer ledger manually before reversing.',
                        409
                    );
                }
                if ($netCents === 0) {
                    continue; // Already fully reversed; nothing left to reopen.
                }
                // Downstream reopens/reverses only the remaining net.
                $allocation['amount'] = self::centsToDecimal($netCents);
                $allocations[] = $allocation;
            }

            // Lock targets in a stable order (opening receivables by id,
            // then sales by id) before changing any of them.
            $openingIds = [];
            $saleIds = [];
            foreach ($allocations as $allocation) {
                if ($allocation['opening_receivable_id'] !== null) {
                    $openingIds[(int)$allocation['opening_receivable_id']] = true;
                }
                if ($allocation['sale_id'] !== null) {
                    $saleIds[(int)$allocation['sale_id']] = true;
                }
            }
            $openingRows = [];
            if ($openingIds !== []) {
                $ids = array_keys($openingIds);
                sort($ids);
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $stmt = $pdo->prepare(
                    "SELECT id, amount, settled_amount, status
                     FROM customer_opening_receivables
                     WHERE id IN ({$placeholders}) ORDER BY id ASC FOR UPDATE"
                );
                $stmt->execute($ids);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $openingRows[(int)$row['id']] = $row;
                }
            }
            $saleRows = [];
            if ($saleIds !== []) {
                $ids = array_keys($saleIds);
                sort($ids);
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $stmt = $pdo->prepare(
                    "SELECT id, invoice_number, grand_total, net_total, returned_amount,
                            paid_amount, due_amount, payment_status, status
                     FROM sales
                     WHERE id IN ({$placeholders}) ORDER BY id ASC FOR UPDATE"
                );
                $stmt->execute($ids);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $saleRows[(int)$row['id']] = $row;
                }
            }

            // Validate every target can reopen before writing anything.
            $allocatedCents = 0;
            foreach ($allocations as $allocation) {
                $cents = self::decimalToCents((string)$allocation['amount']);
                $allocatedCents += $cents;
                if ($allocation['opening_receivable_id'] !== null) {
                    $row = $openingRows[(int)$allocation['opening_receivable_id']] ?? null;
                    if (!$row || ($row['status'] ?? '') === 'VOID'
                        || self::decimalToCents((string)$row['settled_amount']) < $cents) {
                        throw new CustomerPaymentException(
                            'An opening receivable settled by this payment cannot be reopened safely. '
                            . 'Please review the customer ledger manually.',
                            409
                        );
                    }
                    $openingRows[(int)$row['id']]['settled_amount'] =
                        self::centsToDecimal(self::decimalToCents((string)$row['settled_amount']) - $cents);
                } else {
                    $row = $saleRows[(int)$allocation['sale_id']] ?? null;
                    // L-06: cap reopened due on the NET bill total
                    // (paid + due = net_total after returns), not the
                    // original grand_total. Capping on grand_total let
                    // a reversal reopen due for goods already returned,
                    // so the customer owed money for a returned item.
                    // Legacy rows without net_total derive it the same
                    // way the returns code does: grand - returned.
                    $netTotalCents = $row === null ? 0 : max(0, ($row['net_total'] ?? null) !== null
                        ? self::decimalToCents((string)$row['net_total'])
                        : self::decimalToCents((string)$row['grand_total'])
                            - self::decimalToCents((string)($row['returned_amount'] ?? '0')));
                    if (!$row
                        || ($row['status'] ?? 'COMPLETED') === 'VOID'
                        || self::decimalToCents((string)$row['paid_amount']) < $cents
                        || self::decimalToCents((string)$row['due_amount']) + $cents
                            > $netTotalCents) {
                        throw new CustomerPaymentException(
                            'An invoice settled by this payment cannot be reopened safely '
                            . '(it may have returns or corrections; the net bill total after returns is Rs. '
                            . self::formatCents($netTotalCents)
                            . ', and reopened due cannot exceed it). Please review the customer ledger manually.',
                            409
                        );
                    }
                    $saleRows[(int)$row['id']]['paid_amount'] =
                        self::centsToDecimal(self::decimalToCents((string)$row['paid_amount']) - $cents);
                    $saleRows[(int)$row['id']]['due_amount'] =
                        self::centsToDecimal(self::decimalToCents((string)$row['due_amount']) + $cents);
                }
            }
            if ($allocatedCents > $amountCents) {
                throw new CustomerPaymentException(
                    'Allocations exceed the payment amount, so the ledger is inconsistent. '
                    . 'Please review the customer ledger manually before reversing.',
                    409
                );
            }
            $advanceRemovedCents = $amountCents - $allocatedCents;

            // Create REVERSAL rows and reopen targets.
            $reversedAllocations = [];
            foreach ($allocations as $allocation) {
                $cents = self::decimalToCents((string)$allocation['amount']);
                $isSale = $allocation['sale_id'] !== null;
                $pdo->prepare(
                    'INSERT INTO customer_payment_allocations (
                        payment_id, customer_id, branch_id, sale_id, opening_receivable_id,
                        entry_type, amount, reversal_of_allocation_id, reversal_reason, created_by
                     ) VALUES (?, ?, ?, ?, ?, \'REVERSAL\', ?, ?, ?, ?)'
                )->execute([
                    $paymentId,
                    $customerId,
                    $branchId,
                    $isSale ? (int)$allocation['sale_id'] : null,
                    $isSale ? null : (int)$allocation['opening_receivable_id'],
                    self::centsToDecimal($cents),
                    (int)$allocation['id'],
                    $reason,
                    $userId,
                ]);
                $reversalAllocationId = (int)$pdo->lastInsertId();

                if ($isSale) {
                    $row = $saleRows[(int)$allocation['sale_id']];
                    $paidAfterCents = self::decimalToCents((string)$row['paid_amount']);
                    $dueAfterCents = self::decimalToCents((string)$row['due_amount']);
                    $statusAfter = $dueAfterCents === 0 ? 'PAID' : ($paidAfterCents > 0 ? 'PARTIAL' : 'DUE');
                    $pdo->prepare(
                        'UPDATE sales SET paid_amount = ?, due_amount = ?, payment_status = ? WHERE id = ?'
                    )->execute([
                        self::centsToDecimal($paidAfterCents),
                        self::centsToDecimal($dueAfterCents),
                        $statusAfter,
                        (int)$allocation['sale_id'],
                    ]);
                    $reversedAllocations[] = [
                        'reversal_allocation_id' => $reversalAllocationId,
                        'reversal_of_allocation_id' => (int)$allocation['id'],
                        'target_type' => 'sale',
                        'sale_id' => (int)$allocation['sale_id'],
                        'invoice_number' => (string)$row['invoice_number'],
                        'opening_receivable_id' => null,
                        'amount' => $cents / 100,
                        'paid_amount_after' => $paidAfterCents / 100,
                        'due_amount_after' => $dueAfterCents / 100,
                        'status_after' => $statusAfter,
                    ];
                } else {
                    $row = $openingRows[(int)$allocation['opening_receivable_id']];
                    $settledAfterCents = self::decimalToCents((string)$row['settled_amount']);
                    $remainingAfterCents = self::decimalToCents((string)$row['amount']) - $settledAfterCents;
                    $statusAfter = $settledAfterCents === 0 ? 'OPEN' : 'PARTIAL';
                    $pdo->prepare(
                        'UPDATE customer_opening_receivables SET settled_amount = ?, status = ? WHERE id = ?'
                    )->execute([
                        self::centsToDecimal($settledAfterCents),
                        $statusAfter,
                        (int)$allocation['opening_receivable_id'],
                    ]);
                    $reversedAllocations[] = [
                        'reversal_allocation_id' => $reversalAllocationId,
                        'reversal_of_allocation_id' => (int)$allocation['id'],
                        'target_type' => 'opening_receivable',
                        'sale_id' => null,
                        'invoice_number' => null,
                        'opening_receivable_id' => (int)$allocation['opening_receivable_id'],
                        'amount' => $cents / 100,
                        'settled_amount_after' => $settledAfterCents / 100,
                        'remaining_amount_after' => $remainingAfterCents / 100,
                        'status_after' => $statusAfter,
                    ];
                }
            }

            $newTotalPaidCents = $totalPaidCents - $amountCents;
            $newBalanceCents = self::decimalToCents((string)$customer['outstanding_balance'])
                + $allocatedCents;
            $pdo->prepare(
                'UPDATE customers SET total_paid = ?, outstanding_balance = ? WHERE id = ?'
            )->execute([
                self::centsToDecimal($newTotalPaidCents),
                self::centsToDecimal($newBalanceCents),
                $customerId,
            ]);

            $pdo->prepare(
                "UPDATE customer_payments
                 SET status = 'REVERSED', reversed_at = NOW(), reversal_reason = ?,
                     reversed_by = ?, reversal_shift_id = ?
                 WHERE id = ?"
            )->execute([$reason, $userId, $reversalShiftId, $paymentId]);

            self::insertAudit(
                $pdo,
                $userId,
                'REVERSE_CUSTOMER_PAYMENT',
                'Customers',
                $customerId,
                sprintf(
                    'Reversed payment #%d of Rs. %s from customer #%d (%s) via %s at branch #%d%s. '
                    . 'Udhaar reopened Rs. %s, advance removed Rs. %s. Reason: %s',
                    $paymentId,
                    self::formatCents($amountCents),
                    $customerId,
                    (string)$customer['name'],
                    $method,
                    $branchId,
                    $reversalShiftId !== null ? ' reversal shift #' . $reversalShiftId : '',
                    self::formatCents($allocatedCents),
                    self::formatCents($advanceRemovedCents),
                    $reason
                ),
                $ip
            );

            Database::commit();

            return [
                'payment_id' => $paymentId,
                'customer_id' => $customerId,
                'branch_id' => $branchId,
                'amount' => $amountCents / 100,
                'payment_method' => $method,
                'status' => 'REVERSED',
                'allocated_reopened' => $allocatedCents / 100,
                'advance_removed' => $advanceRemovedCents / 100,
                'new_balance' => $newBalanceCents / 100,
                'total_paid' => $newTotalPaidCents / 100,
                'reversal_shift_id' => $reversalShiftId,
                'reversal_reason' => $reason,
                'allocations' => $reversedAllocations,
            ];
        } catch (\Throwable $e) {
            Database::rollBack();
            throw $e;
        }
    }

    /**
     * Run a payment, converting a lost idempotency race (unique key) into
     * a replay/conflict answer instead of a duplicate payment.
     */
    private static function runIdempotently(?string $key, string $hash, callable $work): array
    {
        try {
            return $work();
        } catch (PDOException $e) {
            Database::rollBack();
            if ($key !== null && (string)$e->getCode() === '23000') {
                $pdo = Database::getConnection();
                $replay = self::findReplay($pdo, $key, $hash);
                if ($replay !== null) {
                    return $replay;
                }
            }
            throw $e;
        }
    }

    /**
     * Return the original payment result for a repeated key, throw 409 for
     * a key reused with a different request, or null when the key is new.
     */
    private static function findReplay(PDO $pdo, ?string $key, string $hash): ?array
    {
        if ($key === null) {
            return null;
        }

        $stmt = $pdo->prepare(
            'SELECT id, customer_id, branch_id, shift_id, sale_id, amount, payment_method,
                    status, reference_no, notes, idempotency_request_hash
             FROM customer_payments WHERE idempotency_key = ? FOR UPDATE'
        );
        $stmt->execute([$key]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$existing) {
            return null;
        }
        if (!is_string($existing['idempotency_request_hash'])
            || !hash_equals($existing['idempotency_request_hash'], $hash)) {
            throw new CustomerPaymentException(
                'Idempotency-Key has already been used for a different payment request.',
                409
            );
        }
        if (($existing['status'] ?? '') === 'REVERSED') {
            throw new CustomerPaymentException(
                'This payment has already been recorded and later reversed. Please use a new Idempotency-Key for a new payment.',
                409
            );
        }

        $paymentId = (int)$existing['id'];
        $allocStmt = $pdo->prepare(
            'SELECT id, sale_id, opening_receivable_id, entry_type, amount
             FROM customer_payment_allocations
             WHERE payment_id = ? ORDER BY id ASC'
        );
        $allocStmt->execute([$paymentId]);

        $allocations = [];
        $allocatedCents = 0;
        foreach ($allocStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cents = self::decimalToCents((string)$row['amount']);
            $isReversal = ($row['entry_type'] ?? '') === 'REVERSAL';
            $allocatedCents += $isReversal ? -$cents : $cents;
            $allocations[] = [
                'allocation_id' => (int)$row['id'],
                'target_type' => $row['sale_id'] !== null ? 'sale' : 'opening_receivable',
                'sale_id' => $row['sale_id'] !== null ? (int)$row['sale_id'] : null,
                'opening_receivable_id' => $row['opening_receivable_id'] !== null
                    ? (int)$row['opening_receivable_id'] : null,
                'entry_type' => (string)$row['entry_type'],
                'amount' => $cents / 100,
            ];
        }

        $amountCents = self::decimalToCents((string)$existing['amount']);
        $advanceCents = max(0, $amountCents - $allocatedCents);

        $balanceStmt = $pdo->prepare('SELECT outstanding_balance FROM customers WHERE id = ?');
        $balanceStmt->execute([(int)$existing['customer_id']]);
        $balanceCents = self::decimalToCents((string)($balanceStmt->fetchColumn() ?: '0'));

        $result = self::result(
            $paymentId,
            (int)$existing['customer_id'],
            $existing['branch_id'] !== null ? (int)$existing['branch_id'] : null,
            $existing['shift_id'] !== null ? (int)$existing['shift_id'] : null,
            $existing['sale_id'] !== null ? (int)$existing['sale_id'] : null,
            [
                'amount_cents' => $amountCents,
                'method' => (string)$existing['payment_method'],
                'reference_no' => $existing['reference_no'],
                'notes' => $existing['notes'],
            ],
            $allocatedCents,
            $advanceCents,
            max(0, $balanceCents),
            $allocations,
            true
        );

        if ($existing['sale_id'] !== null) {
            $saleStmt = $pdo->prepare(
                'SELECT invoice_number, paid_amount, due_amount, payment_status FROM sales WHERE id = ?'
            );
            $saleStmt->execute([(int)$existing['sale_id']]);
            $sale = $saleStmt->fetch(PDO::FETCH_ASSOC);
            if ($sale) {
                $result['invoice_number'] = (string)$sale['invoice_number'];
                $result['paid_amount'] = self::decimalToCents((string)$sale['paid_amount']) / 100;
                $result['due_amount'] = self::decimalToCents((string)$sale['due_amount']) / 100;
                $result['payment_status'] = (string)$sale['payment_status'];
            }
        }

        return $result;
    }

    private static function lockCustomer(PDO $pdo, int $customerId): array
    {
        $stmt = $pdo->prepare(
            'SELECT id, name, total_paid, outstanding_balance, is_walk_in
             FROM customers WHERE id = ? FOR UPDATE'
        );
        $stmt->execute([$customerId]);
        $customer = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$customer) {
            throw new CustomerPaymentException('Customer not found.', 404);
        }
        return $customer;
    }

    private static function lockActiveBranch(PDO $pdo, int $branchId): void
    {
        $stmt = $pdo->prepare('SELECT id, status FROM branches WHERE id = ? LOCK IN SHARE MODE');
        $stmt->execute([$branchId]);
        $branch = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$branch) {
            throw new CustomerPaymentException('Session branch does not exist. Please sign in again.');
        }
        if (($branch['status'] ?? '') !== 'ACTIVE') {
            throw new CustomerPaymentException('Session branch is not active. Cash and khata payments cannot be recorded for it.');
        }
    }

    /**
     * Cash must enter the signed-in cashier's own OPEN shift in the session
     * branch, matching CashDrawerController::status()/close() ownership.
     * Another cashier's shift is not used, so drawer accountability stays
     * with the cashier who received the cash.
     */
    private static function lockCashShiftIfNeeded(
        PDO $pdo,
        string $method,
        int $branchId,
        int $userId,
        string $action = 'recording a cash payment'
    ): ?int
    {
        if ($method !== 'Cash') {
            return null;
        }
        $stmt = $pdo->prepare(
            "SELECT id FROM cash_drawer_shifts
             WHERE status = 'OPEN' AND branch_id = ? AND cashier_id = ?
             ORDER BY opened_at DESC, id DESC
             LIMIT 1
             FOR UPDATE"
        );
        $stmt->execute([$branchId, $userId]);
        $shiftId = $stmt->fetchColumn();
        if ($shiftId === false) {
            throw new CustomerPaymentException(
                'No open cash drawer shift found for your branch. Please open a shift before ' . $action . '.',
                409
            );
        }
        return (int)$shiftId;
    }

    /**
     * Lock this branch's open opening receivables and unpaid invoices and
     * merge them oldest-first. Other-branch and NULL-branch invoices are
     * deliberately excluded from general allocation.
     */
    private static function lockGeneralTargets(PDO $pdo, int $customerId, int $branchId): array
    {
        $receivableStmt = $pdo->prepare(
            "SELECT id, amount, settled_amount, remaining_amount, status, ordering_date
             FROM customer_opening_receivables
             WHERE customer_id = ? AND branch_id = ?
               AND status IN ('OPEN', 'PARTIAL') AND remaining_amount > 0
             ORDER BY ordering_date ASC, id ASC
             FOR UPDATE"
        );
        $receivableStmt->execute([$customerId, $branchId]);

        $targets = [];
        foreach ($receivableStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $targets[] = [
                'type' => 'opening_receivable',
                'id' => (int)$row['id'],
                'date' => (string)$row['ordering_date'],
                'type_order' => 0,
                'amount_cents' => self::decimalToCents((string)$row['amount']),
                'settled_cents' => self::decimalToCents((string)$row['settled_amount']),
                'remaining_cents' => self::decimalToCents((string)$row['remaining_amount']),
            ];
        }

        $saleStmt = $pdo->prepare(
            "SELECT id, invoice_number, paid_amount, due_amount, sale_date
             FROM sales
             WHERE customer_id = ? AND branch_id = ? AND due_amount > 0 AND status <> 'VOID'
             ORDER BY sale_date ASC, id ASC
             FOR UPDATE"
        );
        $saleStmt->execute([$customerId, $branchId]);

        foreach ($saleStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $targets[] = [
                'type' => 'sale',
                'id' => (int)$row['id'],
                'invoice_number' => (string)$row['invoice_number'],
                // Compare calendar dates: ordering_date has no time part.
                'date' => substr((string)$row['sale_date'], 0, 10),
                'type_order' => 1,
                'paid_cents' => self::decimalToCents((string)$row['paid_amount']),
                'remaining_cents' => self::decimalToCents((string)$row['due_amount']),
            ];
        }

        usort($targets, static function (array $a, array $b): int {
            return [$a['date'], $a['type_order'], $a['id']]
                <=> [$b['date'], $b['type_order'], $b['id']];
        });

        return $targets;
    }

    private static function insertPayment(
        PDO $pdo,
        int $customerId,
        int $branchId,
        ?int $shiftId,
        ?int $saleId,
        array $payment,
        int $userId,
        string $hash
    ): int {
        $stmt = $pdo->prepare(
            'INSERT INTO customer_payments (
                customer_id, branch_id, shift_id, sale_id, amount, payment_method,
                status, reference_no, notes, received_by,
                idempotency_key, idempotency_request_hash
             ) VALUES (?, ?, ?, ?, ?, ?, \'COMPLETED\', ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $customerId,
            $branchId,
            $shiftId,
            $saleId,
            self::centsToDecimal($payment['amount_cents']),
            $payment['method'],
            $payment['reference_no'],
            $payment['notes'],
            $userId,
            $payment['idempotency_key'],
            $payment['idempotency_key'] !== null ? $hash : null,
        ]);
        return (int)$pdo->lastInsertId();
    }

    /** Insert one immutable allocation and update its target. */
    private static function applyAllocation(
        PDO $pdo,
        int $paymentId,
        int $customerId,
        int $branchId,
        int $userId,
        array $target,
        int $allocateCents
    ): array {
        $isSale = $target['type'] === 'sale';
        $stmt = $pdo->prepare(
            'INSERT INTO customer_payment_allocations (
                payment_id, customer_id, branch_id, sale_id, opening_receivable_id,
                entry_type, amount, reversal_of_allocation_id, reversal_reason, created_by
             ) VALUES (?, ?, ?, ?, ?, \'ALLOCATION\', ?, NULL, NULL, ?)'
        );
        $stmt->execute([
            $paymentId,
            $customerId,
            $branchId,
            $isSale ? $target['id'] : null,
            $isSale ? null : $target['id'],
            self::centsToDecimal($allocateCents),
            $userId,
        ]);
        $allocationId = (int)$pdo->lastInsertId();
        $remainingAfterCents = $target['remaining_cents'] - $allocateCents;

        if ($isSale) {
            $paidAfterCents = $target['paid_cents'] + $allocateCents;
            $statusAfter = $remainingAfterCents === 0 ? 'PAID' : 'PARTIAL';
            $pdo->prepare(
                'UPDATE sales SET paid_amount = ?, due_amount = ?, payment_status = ? WHERE id = ?'
            )->execute([
                self::centsToDecimal($paidAfterCents),
                self::centsToDecimal($remainingAfterCents),
                $statusAfter,
                $target['id'],
            ]);

            return [
                'allocation_id' => $allocationId,
                'target_type' => 'sale',
                'sale_id' => $target['id'],
                'invoice_number' => $target['invoice_number'] ?? null,
                'opening_receivable_id' => null,
                'amount' => $allocateCents / 100,
                'paid_amount_after' => $paidAfterCents / 100,
                'due_amount_after' => $remainingAfterCents / 100,
                'status_after' => $statusAfter,
            ];
        }

        $settledAfterCents = $target['settled_cents'] + $allocateCents;
        $statusAfter = $remainingAfterCents === 0 ? 'SETTLED' : 'PARTIAL';
        $pdo->prepare(
            'UPDATE customer_opening_receivables SET settled_amount = ?, status = ? WHERE id = ?'
        )->execute([
            self::centsToDecimal($settledAfterCents),
            $statusAfter,
            $target['id'],
        ]);

        return [
            'allocation_id' => $allocationId,
            'target_type' => 'opening_receivable',
            'sale_id' => null,
            'invoice_number' => null,
            'opening_receivable_id' => $target['id'],
            'amount' => $allocateCents / 100,
            'settled_amount_after' => $settledAfterCents / 100,
            'remaining_amount_after' => $remainingAfterCents / 100,
            'status_after' => $statusAfter,
        ];
    }

    /**
     * S-16: net existing same-branch advance against same-branch
     * due, oldest first. Advance-creating paths that are not a
     * payment (sales-return khata credit, sale-void advance
     * restore, loading-fee store credit) used to park the credit
     * as advance while other invoices/opening receivables of the
     * same branch still showed due — advance and due coexisting,
     * outstanding overstated until some later sale happened to
     * consume it. Callers invoke this in the same transaction
     * (customer row already locked, which serializes every khata
     * path for this customer) and subtract the applied amount
     * from outstanding_balance themselves, mirroring
     * consumeAdvance's contract. $excludeSaleId keeps a voiding /
     * returning bill from re-settling itself. Cross-branch due is
     * deliberately not netted: advance is branch money.
     *
     * @return array{advance_applied: float, advance_applied_cents: int, allocations: array}
     */
    public static function netAdvanceAgainstDue(
        PDO $pdo,
        int $customerId,
        int $branchId,
        int $userId,
        ?int $excludeSaleId = null
    ): array {
        $targets = self::lockGeneralTargets($pdo, $customerId, $branchId);
        $appliedCents = 0;
        $allocations = [];
        foreach ($targets as $target) {
            if ($excludeSaleId !== null && $target['type'] === 'sale'
                && (int)$target['id'] === $excludeSaleId) {
                continue;
            }
            $result = self::consumeAdvance($pdo, $customerId, $branchId, $target, $userId);
            $applied = (int)round(((float)$result['advance_applied']) * 100);
            if ($applied > 0) {
                $appliedCents += $applied;
                $allocations = array_merge($allocations, $result['allocations']);
            }
            if ((float)$result['advance_remaining'] <= 0.005) {
                // No advance left; later targets cannot settle.
                // (consumeAdvance reports 0 remaining both when the
                // advance is exhausted and when there never was any.)
                if ($applied === 0 && $appliedCents === 0) {
                    break;
                }
                if ($applied < (int)$target['remaining_cents']) {
                    break;
                }
            }
        }
        return [
            'advance_applied' => $appliedCents / 100,
            'advance_applied_cents' => $appliedCents,
            'allocations' => $allocations,
        ];
    }

    /**
     * total_paid grows by the full payment. outstanding_balance falls only
     * by the allocated part; the unallocated part is the customer's
     * advance, calculated from payment minus allocations.
     * S-17: no zero floor. Allocated money settles recorded due, so
     * it can never legitimately exceed the stored balance; if it
     * does, the ledger is already inconsistent and flooring at
     * zero would silently erase the difference. Reject for manual
     * review instead (same rule payment reversal already uses).
     */
    private static function updateCustomerTotals(
        PDO $pdo,
        array $customer,
        int $amountCents,
        int $allocatedCents
    ): int {
        $newTotalPaidCents = self::decimalToCents((string)$customer['total_paid']) + $amountCents;
        $newBalanceCents = self::decimalToCents((string)$customer['outstanding_balance'])
            - $allocatedCents;
        if ($newBalanceCents < 0) {
            throw new CustomerPaymentException(
                'Allocated amount exceeds the customer outstanding balance, so the ledger is inconsistent. '
                . 'Please review the customer ledger manually before recording this payment.',
                409
            );
        }
        $pdo->prepare(
            'UPDATE customers SET total_paid = ?, outstanding_balance = ? WHERE id = ?'
        )->execute([
            self::centsToDecimal($newTotalPaidCents),
            self::centsToDecimal($newBalanceCents),
            (int)$customer['id'],
        ]);
        return $newBalanceCents;
    }

    private static function result(
        int $paymentId,
        int $customerId,
        ?int $branchId,
        ?int $shiftId,
        ?int $saleId,
        array $payment,
        int $allocatedCents,
        int $advanceCents,
        int $newBalanceCents,
        array $allocations,
        bool $replay
    ): array {
        return [
            'payment_id' => $paymentId,
            'customer_id' => $customerId,
            'branch_id' => $branchId,
            'shift_id' => $shiftId,
            'sale_id' => $saleId,
            'amount' => $payment['amount_cents'] / 100,
            'payment_method' => $payment['method'],
            'allocated_amount' => $allocatedCents / 100,
            'advance_amount' => $advanceCents / 100,
            'new_balance' => $newBalanceCents / 100,
            'allocations' => $allocations,
            'idempotent_replay' => $replay,
        ];
    }

    private static function normalizeInput(array $input, ?string $defaultNotes): array
    {
        $amountCents = self::parseAmountToCents($input['amount'] ?? null);
        if ($amountCents === null || $amountCents <= 0) {
            throw new CustomerPaymentException(
                'Payment amount must be greater than zero and have at most 2 decimal places.'
            );
        }

        $rawMethod = $input['payment_method'] ?? 'Cash';
        if (!is_string($rawMethod) || trim($rawMethod) === '') {
            throw new CustomerPaymentException('Payment method is required.');
        }
        $methodKey = strtolower(trim($rawMethod));
        if (!isset(self::METHODS[$methodKey])) {
            // Credit/Khata is how debt is created, not how it is settled.
            throw new CustomerPaymentException(
                'Payment method must be Cash, Card, Bank Transfer, EasyPaisa/JazzCash, or Cheque.'
            );
        }

        $reference = self::optionalText($input['reference_no'] ?? null, 100);
        if ($reference === false) {
            throw new CustomerPaymentException('Reference number must be text of at most 100 characters.');
        }
        $notes = self::optionalText($input['notes'] ?? null, 2000);
        if ($notes === false) {
            throw new CustomerPaymentException('Notes must be text of at most 2000 characters.');
        }

        $key = $input['idempotency_key'] ?? null;
        if ($key !== null) {
            if (!is_string($key) || trim($key) === '' || strlen(trim($key)) > 128) {
                throw new CustomerPaymentException('Idempotency-Key must be text of at most 128 characters.');
            }
            $key = trim($key);
        }

        return [
            'amount_cents' => $amountCents,
            'method' => self::METHODS[$methodKey],
            'reference_no' => $reference,
            'notes' => $notes ?? $defaultNotes,
            'idempotency_key' => $key,
        ];
    }

    private static function requestHash(
        string $kind,
        ?int $customerId,
        ?int $saleId,
        int $branchId,
        int $userId,
        array $payment
    ): string {
        return hash('sha256', (string)json_encode([
            'kind' => $kind,
            'customer_id' => $customerId,
            'sale_id' => $saleId,
            'branch_id' => $branchId,
            'user_id' => $userId,
            'amount_cents' => $payment['amount_cents'],
            'payment_method' => $payment['method'],
            // Defaults filled from the invoice (reference/notes) are not
            // part of the hash, so a replay hashes identically.
            'reference_no' => $payment['reference_no'],
            'notes' => $payment['notes'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function sessionBranchId(array $session): int
    {
        $branchId = (int)($session['branchId'] ?? 0);
        if ($branchId <= 0) {
            throw new CustomerPaymentException('Session branch is missing. Please sign in again.');
        }
        return $branchId;
    }

    private static function insertAudit(
        PDO $pdo,
        int $userId,
        string $action,
        string $module,
        int $recordId,
        string $details,
        string $ip
    ): void {
        // Direct insert (not Auth::logAudit) so an audit failure rolls back
        // the financial change instead of being silently swallowed.
        $pdo->prepare(
            'INSERT INTO audit_logs (user_id, action, module, record_id, details, ip_address)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$userId, $action, $module, $recordId, $details, substr($ip, 0, 45)]);
    }

    /**
     * Parse a payment amount into integer cents without float arithmetic.
     * Capped at customer_payments.amount DECIMAL(12,2).
     */
    private static function parseAmountToCents(mixed $value): ?int
    {
        if (is_int($value)) {
            return ($value >= 0 && $value <= 9999999999) ? $value * 100 : null;
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                return null;
            }
            $cents = (int)round($value * 100);
            if (abs($value * 100 - $cents) > 0.000001) {
                return null;
            }
            return ($cents >= 0 && $cents <= 999999999999) ? $cents : null;
        }
        if (is_string($value)) {
            $value = trim($value);
            if (preg_match('/^([0-9]{1,10})(?:\.([0-9]{1,2}))?$/', $value, $m) !== 1) {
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

    private static function formatCents(int $cents): string
    {
        return number_format($cents / 100, 2);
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
}
