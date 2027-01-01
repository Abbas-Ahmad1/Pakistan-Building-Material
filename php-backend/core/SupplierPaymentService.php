<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;

/**
 * Stage D: supplier payment allocation, mirroring CustomerPaymentService.
 *
 * - ADMIN only for recording and reversing supplier payments.
 * - Money in integer cents. Payment branch is always the session branch;
 *   a general payment only settles opening payables and purchase bills of
 *   that branch, oldest-first (same date: opening payable first).
 * - Immutable ALLOCATION rows; excess is advance. Advance sources are
 *   COMPLETED payments and purchase-return credits: advance for a branch
 *   is (payments + return totals) minus net allocations. There is no
 *   advances table and payable_balance never goes below zero.
 * - Cash requires the ADMIN's own OPEN shift in the session branch; the
 *   drawer subtracts supplier cash paid in that shift. Reversal cash-in
 *   is counted in the reversal shift, never rewriting a closed shift.
 * - Idempotency-Key semantics match customer payments.
 * - Lock order: supplier, branch, shift, targets.
 */
class SupplierPaymentService
{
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

    public static function recordGeneralPayment(array $session, int $supplierId, array $input, string $ip): array
    {
        self::requireAdmin($session);
        $payment = self::normalizeInput($input, 'Supplier ledger disbursement');
        $branchId = self::sessionBranchId($session);
        $userId = (int)($session['userId'] ?? 0);
        $hash = self::requestHash('general', $supplierId, null, $branchId, $userId, $payment);

        return self::runIdempotently($payment['idempotency_key'], $hash, static function () use (
            $supplierId, $payment, $branchId, $userId, $hash, $ip
        ): array {
            $pdo = Database::getConnection();
            Database::beginTransaction();
            try {
                $replay = self::findReplay($pdo, $payment['idempotency_key'], $hash);
                if ($replay !== null) {
                    Database::commit();
                    return $replay;
                }
                $supplier = self::lockSupplier($pdo, $supplierId);
                self::lockActiveBranch($pdo, $branchId);
                $shiftId = self::lockCashShiftIfNeeded($pdo, $payment['method'], $branchId, $userId);
                $targets = self::lockGeneralTargets($pdo, $supplierId, $branchId);
                $paymentId = self::insertPayment($pdo, $supplierId, $branchId, $shiftId, null, $payment, $userId, $hash);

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
                        $pdo, $paymentId, null, $supplierId, $branchId, $userId, $target, $allocateCents
                    );
                    $remainingCents -= $allocateCents;
                }
                $allocatedCents = $payment['amount_cents'] - $remainingCents;
                $newBalanceCents = self::updateSupplierTotals($pdo, $supplier, $payment['amount_cents'], $allocatedCents);
                self::insertAudit($pdo, $userId, 'SUPPLIER_PAYMENT', 'Suppliers', $supplierId, sprintf(
                    'Paid Rs. %s to supplier #%d (%s) via %s at branch #%d%s. Payment #%d, allocated Rs. %s, advance Rs. %s.',
                    self::formatCents($payment['amount_cents']), $supplierId, (string)$supplier['company'],
                    $payment['method'], $branchId, $shiftId !== null ? ' shift #' . $shiftId : '',
                    $paymentId, self::formatCents($allocatedCents), self::formatCents($remainingCents)
                ), $ip);
                Database::commit();
                return self::result($paymentId, $supplierId, $branchId, $shiftId, null, $payment,
                    $allocatedCents, $remainingCents, $newBalanceCents, $allocations, false);
            } catch (\Throwable $e) {
                Database::rollBack();
                throw $e;
            }
        });
    }

    /** Payment against one purchase bill; excess is rejected 422. */
    public static function recordPurchasePayment(array $session, int $purchaseId, array $input, string $ip): array
    {
        self::requireAdmin($session);
        $payment = self::normalizeInput($input, null);
        $branchId = self::sessionBranchId($session);
        $userId = (int)($session['userId'] ?? 0);
        $hash = self::requestHash('purchase', null, $purchaseId, $branchId, $userId, $payment);

        return self::runIdempotently($payment['idempotency_key'], $hash, static function () use (
            $purchaseId, $payment, $branchId, $userId, $hash, $ip
        ): array {
            $pdo = Database::getConnection();
            $lookup = $pdo->prepare('SELECT supplier_id FROM purchases WHERE id = ?');
            $lookup->execute([$purchaseId]);
            $supplierIdValue = $lookup->fetchColumn();
            if ($supplierIdValue === false) {
                throw new SupplierPaymentException('Purchase bill not found.', 404);
            }
            $supplierId = (int)$supplierIdValue;

            Database::beginTransaction();
            try {
                $replay = self::findReplay($pdo, $payment['idempotency_key'], $hash);
                if ($replay !== null) {
                    Database::commit();
                    return $replay;
                }
                $supplier = self::lockSupplier($pdo, $supplierId);
                self::lockActiveBranch($pdo, $branchId);
                $shiftId = self::lockCashShiftIfNeeded($pdo, $payment['method'], $branchId, $userId);

                $stmt = $pdo->prepare(
                    'SELECT id, purchase_number, supplier_id, branch_id, paid_amount, due_amount, payment_status
                     FROM purchases WHERE id = ? FOR UPDATE'
                );
                $stmt->execute([$purchaseId]);
                $purchase = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$purchase || (int)$purchase['supplier_id'] !== $supplierId) {
                    throw new SupplierPaymentException('Purchase bill not found.', 404);
                }
                if ($purchase['branch_id'] === null) {
                    throw new SupplierPaymentException(
                        'This purchase bill has no branch recorded, so it cannot be settled automatically. Please correct the purchase branch first.'
                    );
                }
                if ((int)$purchase['branch_id'] !== $branchId) {
                    throw new SupplierPaymentException(
                        'Forbidden: This purchase bill belongs to another branch. Switch to that branch to record its payment.', 403
                    );
                }
                $dueCents = self::decimalToCents((string)$purchase['due_amount']);
                if ($dueCents <= 0) {
                    throw new SupplierPaymentException('This purchase bill has already been fully paid.');
                }
                if ($payment['amount_cents'] > $dueCents) {
                    throw new SupplierPaymentException(sprintf(
                        'Payment amount Rs. %s is greater than the purchase bill due amount Rs. %s. Excess payment against a specific bill is not accepted.',
                        self::formatCents($payment['amount_cents']), self::formatCents($dueCents)
                    ));
                }
                if ($payment['reference_no'] === null) {
                    $payment['reference_no'] = (string)$purchase['purchase_number'];
                }
                if ($payment['notes'] === null) {
                    $payment['notes'] = 'Settlement against purchase bill ' . (string)$purchase['purchase_number'];
                }
                $paymentId = self::insertPayment($pdo, $supplierId, $branchId, $shiftId, $purchaseId, $payment, $userId, $hash);
                $target = [
                    'type' => 'purchase', 'id' => $purchaseId,
                    'purchase_number' => (string)$purchase['purchase_number'],
                    'paid_cents' => self::decimalToCents((string)$purchase['paid_amount']),
                    'remaining_cents' => $dueCents,
                ];
                $allocation = self::applyAllocation($pdo, $paymentId, null, $supplierId, $branchId, $userId, $target, $payment['amount_cents']);
                $newBalanceCents = self::updateSupplierTotals($pdo, $supplier, $payment['amount_cents'], $payment['amount_cents']);
                self::insertAudit($pdo, $userId, 'SUPPLIER_PAYMENT', 'Purchases', $purchaseId, sprintf(
                    'Paid Rs. %s against purchase bill #%s to supplier #%d (%s) via %s at branch #%d%s. Payment #%d.',
                    self::formatCents($payment['amount_cents']), (string)$purchase['purchase_number'],
                    $supplierId, (string)$supplier['company'], $payment['method'], $branchId,
                    $shiftId !== null ? ' shift #' . $shiftId : '', $paymentId
                ), $ip);
                Database::commit();
                $result = self::result($paymentId, $supplierId, $branchId, $shiftId, $purchaseId, $payment,
                    $payment['amount_cents'], 0, $newBalanceCents, [$allocation], false);
                $result['purchase_number'] = (string)$purchase['purchase_number'];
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
     * Consume existing supplier advance (payments + return credits) against
     * a newly created debt target. Caller is inside a transaction with the
     * supplier row locked and the target row inserted. Does not touch
     * suppliers.paid_amount (counted when advance was received/credited)
     * or payable_balance (caller adds only uncovered debt).
     */
    public static function consumeAdvance(PDO $pdo, int $supplierId, int $branchId, array $target, int $userId): array
    {
        $remainingCents = (int)($target['remaining_cents'] ?? 0);
        if ($remainingCents <= 0 || $supplierId <= 0 || $branchId <= 0) {
            return ['advance_applied' => 0.0, 'advance_remaining' => 0.0, 'allocations' => []];
        }
        $sources = self::lockAdvanceSources($pdo, $supplierId, $branchId);
        $advanceBeforeCents = 0;
        foreach ($sources as $source) {
            $advanceBeforeCents += $source['remainder_cents'];
        }
        $allocations = [];
        $appliedCents = 0;
        foreach ($sources as $source) {
            if ($remainingCents <= 0) {
                break;
            }
            $allocateCents = min($remainingCents, $source['remainder_cents']);
            $allocations[] = self::applyAllocation(
                $pdo, $source['payment_id'], $source['purchase_return_id'],
                $supplierId, $branchId, $userId, $target, $allocateCents
            );
            $target['remaining_cents'] -= $allocateCents;
            if ($target['type'] === 'purchase') {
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
     * S-16: net existing same-branch advance (payments + purchase
     * return credits) against same-branch due, oldest first.
     * A purchase return's excess credit used to park as advance
     * while other bills/opening payables of the same branch still
     * showed due. Caller is inside a transaction with the
     * supplier row locked (serializing every supplier-money path
     * for this supplier) and subtracts the applied amount from
     * payable_balance itself, mirroring consumeAdvance.
     * $excludePurchaseId keeps the returning bill from
     * re-settling itself. Cross-branch due is not netted.
     *
     * @return array{advance_applied: float, advance_applied_cents: int, allocations: array}
     */
    public static function netAdvanceAgainstDue(
        PDO $pdo,
        int $supplierId,
        int $branchId,
        int $userId,
        ?int $excludePurchaseId = null
    ): array {
        $targets = self::lockGeneralTargets($pdo, $supplierId, $branchId);
        $appliedCents = 0;
        $allocations = [];
        foreach ($targets as $target) {
            if ($excludePurchaseId !== null && $target['type'] === 'purchase'
                && (int)$target['id'] === $excludePurchaseId) {
                continue;
            }
            $result = self::consumeAdvance($pdo, $supplierId, $branchId, $target, $userId);
            $applied = (int)round(((float)$result['advance_applied']) * 100);
            if ($applied > 0) {
                $appliedCents += $applied;
                $allocations = array_merge($allocations, $result['allocations']);
            }
            if ((float)$result['advance_remaining'] <= 0.005
                && $applied < (int)$target['remaining_cents']) {
                break;
            }
        }
        return [
            'advance_applied' => $appliedCents / 100,
            'advance_applied_cents' => $appliedCents,
            'allocations' => $allocations,
        ];
    }

    /** Advance available in a branch, in cents (read-only helper). */
    public static function advanceAvailableCents(PDO $pdo, int $supplierId, int $branchId): int
    {
        $stmt = $pdo->prepare(
            "SELECT
                COALESCE((SELECT SUM(amount) FROM supplier_payments
                          WHERE supplier_id = ? AND branch_id = ? AND status = 'COMPLETED'), 0)
              + COALESCE((SELECT SUM(total_amount) FROM purchase_returns
                          WHERE supplier_id = ? AND branch_id = ?), 0)
              - COALESCE((SELECT SUM(CASE WHEN entry_type = 'REVERSAL' THEN -amount ELSE amount END)
                          FROM supplier_payment_allocations
                          WHERE supplier_id = ? AND branch_id = ?), 0) AS advance_amount"
        );
        $stmt->execute([$supplierId, $branchId, $supplierId, $branchId, $supplierId, $branchId]);
        return max(0, self::decimalToCents((string)($stmt->fetchColumn() ?: '0')));
    }

    /**
     * Reverse a whole supplier payment. ADMIN only, mandatory reason.
     * REVERSAL rows reopen every target (including targets its advance was
     * later consumed by). Cash comes back into the current OPEN shift.
     */
    public static function reversePayment(array $session, int $supplierId, int $paymentId, mixed $reasonInput, string $ip): array
    {
        self::requireAdmin($session);
        $reason = self::optionalText($reasonInput, 255);
        if ($reason === false || $reason === null) {
            throw new SupplierPaymentException('A reason is required to reverse a payment (at most 255 characters).');
        }
        $branchId = self::sessionBranchId($session);
        $userId = (int)($session['userId'] ?? 0);

        $pdo = Database::getConnection();
        Database::beginTransaction();
        try {
            $supplier = self::lockSupplier($pdo, $supplierId);
            $stmt = $pdo->prepare(
                'SELECT id, supplier_id, branch_id, shift_id, purchase_id, amount, payment_method, status
                 FROM supplier_payments WHERE id = ? FOR UPDATE'
            );
            $stmt->execute([$paymentId]);
            $payment = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$payment || (int)$payment['supplier_id'] !== $supplierId) {
                throw new SupplierPaymentException('Payment not found for this supplier.', 404);
            }
            if (($payment['status'] ?? '') === 'REVERSED') {
                throw new SupplierPaymentException('This payment has already been reversed.', 409);
            }
            if (($payment['status'] ?? '') !== 'COMPLETED') {
                throw new SupplierPaymentException('Only a completed payment can be reversed.', 409);
            }
            if ($payment['branch_id'] === null) {
                throw new SupplierPaymentException(
                    'This is a legacy payment with no branch recorded, so it cannot be reversed here. Please review the supplier ledger manually.'
                );
            }
            if ((int)$payment['branch_id'] !== $branchId) {
                throw new SupplierPaymentException(
                    'Forbidden: This payment belongs to another branch. Switch to that branch to reverse it.', 403
                );
            }
            self::lockActiveBranch($pdo, $branchId);
            $method = (string)$payment['payment_method'];
            $reversalShiftId = self::lockCashShiftIfNeeded($pdo, $method, $branchId, $userId, 'reversing a cash payment');

            $amountCents = self::decimalToCents((string)$payment['amount']);
            $paidTotalCents = self::decimalToCents((string)$supplier['paid_amount']);
            if ($paidTotalCents < $amountCents) {
                throw new SupplierPaymentException(
                    'Supplier total paid is less than this payment amount, so the ledger is inconsistent. Please review manually before reversing.', 409
                );
            }

            // Net allocations: ALLOCATION amount minus the SUM of
            // REVERSAL amounts pointing at it, mirroring the customer
            // side. A partially reversed allocation still has a
            // remaining net to reopen; only a net of zero is fully
            // reversed (migration 019 allows several REVERSAL rows per
            // allocation).
            $allocStmt = $pdo->prepare(
                "SELECT a.id, a.purchase_id, a.opening_payable_id,
                        a.amount - COALESCE(r.reversed_amount, 0) AS net_amount
                 FROM supplier_payment_allocations a
                 LEFT JOIN (
                     SELECT reversal_of_allocation_id, SUM(amount) AS reversed_amount
                     FROM supplier_payment_allocations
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
                    throw new SupplierPaymentException(
                        'Allocations of this payment have been reversed by more than their amount, '
                        . 'so the ledger is inconsistent. Please review the supplier ledger manually before reversing.', 409
                    );
                }
                if ($netCents === 0) {
                    continue; // Already fully reversed; nothing left to reopen.
                }
                // Downstream reopens/reverses only the remaining net.
                $allocation['amount'] = self::centsToDecimal($netCents);
                $allocations[] = $allocation;
            }

            $openingIds = [];
            $purchaseIds = [];
            foreach ($allocations as $allocation) {
                if ($allocation['opening_payable_id'] !== null) {
                    $openingIds[(int)$allocation['opening_payable_id']] = true;
                }
                if ($allocation['purchase_id'] !== null) {
                    $purchaseIds[(int)$allocation['purchase_id']] = true;
                }
            }
            $openingRows = self::lockRowsByIds($pdo,
                'SELECT id, amount, settled_amount, status FROM supplier_opening_payables WHERE id IN (%s) ORDER BY id ASC FOR UPDATE',
                array_keys($openingIds));
            $purchaseRows = self::lockRowsByIds($pdo,
                'SELECT id, purchase_number, grand_total, returned_amount, paid_amount, due_amount, payment_status FROM purchases WHERE id IN (%s) ORDER BY id ASC FOR UPDATE',
                array_keys($purchaseIds));

            $allocatedCents = 0;
            foreach ($allocations as $allocation) {
                $cents = self::decimalToCents((string)$allocation['amount']);
                $allocatedCents += $cents;
                if ($allocation['opening_payable_id'] !== null) {
                    $row = $openingRows[(int)$allocation['opening_payable_id']] ?? null;
                    if (!$row || ($row['status'] ?? '') === 'VOID'
                        || self::decimalToCents((string)$row['settled_amount']) < $cents) {
                        throw new SupplierPaymentException(
                            'An opening payable settled by this payment cannot be reopened safely. Please review the supplier ledger manually.', 409
                        );
                    }
                    $openingRows[(int)$row['id']]['settled_amount'] =
                        self::centsToDecimal(self::decimalToCents((string)$row['settled_amount']) - $cents);
                } else {
                    $row = $purchaseRows[(int)$allocation['purchase_id']] ?? null;
                    $maxDueCents = self::decimalToCents((string)($row['grand_total'] ?? '0'))
                        - self::decimalToCents((string)($row['returned_amount'] ?? '0'));
                    if (!$row
                        || self::decimalToCents((string)$row['paid_amount']) < $cents
                        || self::decimalToCents((string)$row['due_amount']) + $cents > $maxDueCents) {
                        throw new SupplierPaymentException(
                            'A purchase bill settled by this payment cannot be reopened safely (it may have returns or corrections). Please review the supplier ledger manually.', 409
                        );
                    }
                    $purchaseRows[(int)$row['id']]['paid_amount'] =
                        self::centsToDecimal(self::decimalToCents((string)$row['paid_amount']) - $cents);
                    $purchaseRows[(int)$row['id']]['due_amount'] =
                        self::centsToDecimal(self::decimalToCents((string)$row['due_amount']) + $cents);
                }
            }
            if ($allocatedCents > $amountCents) {
                throw new SupplierPaymentException(
                    'Allocations exceed the payment amount, so the ledger is inconsistent. Please review manually before reversing.', 409
                );
            }
            $advanceRemovedCents = $amountCents - $allocatedCents;

            $reversedAllocations = [];
            foreach ($allocations as $allocation) {
                $cents = self::decimalToCents((string)$allocation['amount']);
                $isPurchase = $allocation['purchase_id'] !== null;
                $pdo->prepare(
                    'INSERT INTO supplier_payment_allocations (
                        payment_id, purchase_return_id, supplier_id, branch_id, purchase_id, opening_payable_id,
                        entry_type, amount, reversal_of_allocation_id, reversal_reason, created_by
                     ) VALUES (?, NULL, ?, ?, ?, ?, \'REVERSAL\', ?, ?, ?, ?)'
                )->execute([
                    $paymentId, $supplierId, $branchId,
                    $isPurchase ? (int)$allocation['purchase_id'] : null,
                    $isPurchase ? null : (int)$allocation['opening_payable_id'],
                    self::centsToDecimal($cents), (int)$allocation['id'], $reason, $userId,
                ]);
                $reversalAllocationId = (int)$pdo->lastInsertId();
                if ($isPurchase) {
                    $row = $purchaseRows[(int)$allocation['purchase_id']];
                    $paidAfter = self::decimalToCents((string)$row['paid_amount']);
                    $dueAfter = self::decimalToCents((string)$row['due_amount']);
                    $statusAfter = $dueAfter === 0 ? 'PAID' : ($paidAfter > 0 ? 'PARTIAL' : 'DUE');
                    $pdo->prepare('UPDATE purchases SET paid_amount = ?, due_amount = ?, payment_status = ? WHERE id = ?')
                        ->execute([self::centsToDecimal($paidAfter), self::centsToDecimal($dueAfter), $statusAfter, (int)$allocation['purchase_id']]);
                    $reversedAllocations[] = [
                        'reversal_allocation_id' => $reversalAllocationId,
                        'reversal_of_allocation_id' => (int)$allocation['id'],
                        'target_type' => 'purchase',
                        'purchase_id' => (int)$allocation['purchase_id'],
                        'purchase_number' => (string)$row['purchase_number'],
                        'opening_payable_id' => null,
                        'amount' => $cents / 100,
                        'paid_amount_after' => $paidAfter / 100,
                        'due_amount_after' => $dueAfter / 100,
                        'status_after' => $statusAfter,
                    ];
                } else {
                    $row = $openingRows[(int)$allocation['opening_payable_id']];
                    $settledAfter = self::decimalToCents((string)$row['settled_amount']);
                    $remainingAfter = self::decimalToCents((string)$row['amount']) - $settledAfter;
                    $statusAfter = $settledAfter === 0 ? 'OPEN' : 'PARTIAL';
                    $pdo->prepare('UPDATE supplier_opening_payables SET settled_amount = ?, status = ? WHERE id = ?')
                        ->execute([self::centsToDecimal($settledAfter), $statusAfter, (int)$allocation['opening_payable_id']]);
                    $reversedAllocations[] = [
                        'reversal_allocation_id' => $reversalAllocationId,
                        'reversal_of_allocation_id' => (int)$allocation['id'],
                        'target_type' => 'opening_payable',
                        'purchase_id' => null,
                        'purchase_number' => null,
                        'opening_payable_id' => (int)$allocation['opening_payable_id'],
                        'amount' => $cents / 100,
                        'settled_amount_after' => $settledAfter / 100,
                        'remaining_amount_after' => $remainingAfter / 100,
                        'status_after' => $statusAfter,
                    ];
                }
            }

            $newPaidCents = $paidTotalCents - $amountCents;
            $newBalanceCents = self::decimalToCents((string)$supplier['payable_balance']) + $allocatedCents;
            $pdo->prepare('UPDATE suppliers SET paid_amount = ?, payable_balance = ? WHERE id = ?')
                ->execute([self::centsToDecimal($newPaidCents), self::centsToDecimal($newBalanceCents), $supplierId]);
            $pdo->prepare(
                "UPDATE supplier_payments SET status = 'REVERSED', reversed_at = NOW(), reversal_reason = ?, reversed_by = ?, reversal_shift_id = ? WHERE id = ?"
            )->execute([$reason, $userId, $reversalShiftId, $paymentId]);
            self::insertAudit($pdo, $userId, 'REVERSE_SUPPLIER_PAYMENT', 'Suppliers', $supplierId, sprintf(
                'Reversed supplier payment #%d of Rs. %s to supplier #%d (%s) via %s at branch #%d%s. Payable reopened Rs. %s, advance removed Rs. %s. Reason: %s',
                $paymentId, self::formatCents($amountCents), $supplierId, (string)$supplier['company'], $method, $branchId,
                $reversalShiftId !== null ? ' reversal shift #' . $reversalShiftId : '',
                self::formatCents($allocatedCents), self::formatCents($advanceRemovedCents), $reason
            ), $ip);
            Database::commit();
            return [
                'payment_id' => $paymentId,
                'supplier_id' => $supplierId,
                'branch_id' => $branchId,
                'amount' => $amountCents / 100,
                'payment_method' => $method,
                'status' => 'REVERSED',
                'allocated_reopened' => $allocatedCents / 100,
                'advance_removed' => $advanceRemovedCents / 100,
                'new_balance' => $newBalanceCents / 100,
                'paid_amount' => $newPaidCents / 100,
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
     * M-15: paint-card claim settled by adjustment against purchase
     * bills. The claim receivable falls in PaintCardsController;
     * here the supplier payable falls by the same money: a
     * supplier_payments row (method 'Paint Card Adjustment', never
     * cash/bank, so drawer and bank-flow reports ignore it) is
     * allocated FIFO to the branch's open opening payables/purchase
     * bills, excess becoming advance exactly like a payment.
     * Caller is INSIDE a transaction with the supplier row locked;
     * this method never begins/commits. Returns payment id +
     * allocated/advance split. Idempotency key is derived from the
     * settlement id so reverse can find the row.
     */
    public static function recordPaintAdjustment(
        PDO $pdo, int $supplierId, int $branchId, ?int $purchaseId,
        int $amountCents, int $settlementId, ?string $billReference,
        int $userId, string $ip
    ): array {
        $supplier = self::lockSupplier($pdo, $supplierId);
        $payment = [
            'amount_cents' => $amountCents,
            'method' => 'Paint Card Adjustment',
            'reference_no' => $billReference !== null && $billReference !== ''
                ? substr($billReference, 0, 100) : null,
            'notes' => 'Paint card claim adjusted in purchase bill'
                . ($billReference ? ' ' . $billReference : '')
                . ' (settlement #' . $settlementId . ')',
            'idempotency_key' => 'paint-adj-' . $settlementId,
        ];
        $paymentId = self::insertPayment(
            $pdo, $supplierId, $branchId, null, $purchaseId, $payment, $userId, null
        );
        $remainingCents = $amountCents;
        $allocations = [];
        foreach (self::lockGeneralTargets($pdo, $supplierId, $branchId) as $target) {
            if ($remainingCents <= 0) {
                break;
            }
            $allocateCents = min($remainingCents, $target['remaining_cents']);
            if ($allocateCents <= 0) {
                continue;
            }
            $allocations[] = self::applyAllocation(
                $pdo, $paymentId, null, $supplierId, $branchId, $userId, $target, $allocateCents
            );
            $remainingCents -= $allocateCents;
        }
        $allocatedCents = $amountCents - $remainingCents;
        $newBalanceCents = self::updateSupplierTotals($pdo, $supplier, $amountCents, $allocatedCents);
        self::insertAudit($pdo, $userId, 'PAINT_CARD_ADJUSTMENT', 'Suppliers', $supplierId, sprintf(
            'Paint card claim Rs. %s adjusted against supplier #%d (%s) bills at branch #%d. Payment #%d, payable reduced Rs. %s, advance Rs. %s, new payable Rs. %s.',
            self::formatCents($amountCents), $supplierId, (string)$supplier['company'], $branchId,
            $paymentId, self::formatCents($allocatedCents), self::formatCents($remainingCents),
            self::formatCents($newBalanceCents)
        ), $ip);
        return [
            'payment_id' => $paymentId,
            'allocated_amount' => $allocatedCents / 100,
            'advance_amount' => $remainingCents / 100,
            'new_balance' => $newBalanceCents / 100,
            'allocations' => $allocations,
        ];
    }

    /**
     * M-15: reverse the supplier side of an Adjusted paint
     * settlement, inside the caller's transaction (supplier row
     * locked by caller or here). Reopens every allocated target,
     * restores payable_balance/paid_amount, marks the adjustment
     * payment REVERSED. No drawer movement (never cash). Returns
     * false when no adjustment payment exists (legacy settlement
     * recorded before this fix: nothing to reopen).
     */
    public static function reversePaintAdjustment(
        PDO $pdo, int $supplierId, int $settlementId, string $reason,
        int $userId, string $ip
    ): bool {
        $stmt = $pdo->prepare(
            "SELECT id, branch_id, amount, status FROM supplier_payments
             WHERE idempotency_key = ? AND supplier_id = ?
               AND payment_method = 'Paint Card Adjustment' FOR UPDATE"
        );
        $stmt->execute(['paint-adj-' . $settlementId, $supplierId]);
        $payment = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$payment) {
            return false;
        }
        if (($payment['status'] ?? '') === 'REVERSED') {
            return true;
        }
        $paymentId = (int)$payment['id'];
        $branchId = (int)$payment['branch_id'];
        $amountCents = self::decimalToCents((string)$payment['amount']);
        $supplier = self::lockSupplier($pdo, $supplierId);

        $allocStmt = $pdo->prepare(
            "SELECT a.id, a.purchase_id, a.opening_payable_id,
                    a.amount - COALESCE(r.reversed_amount, 0) AS net_amount
             FROM supplier_payment_allocations a
             LEFT JOIN (
                 SELECT reversal_of_allocation_id, SUM(amount) AS reversed_amount
                 FROM supplier_payment_allocations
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
                throw new SupplierPaymentException(
                    'Allocations of this paint adjustment have been reversed by more than their amount, so the ledger is inconsistent. Please review the supplier ledger manually.', 409
                );
            }
            if ($netCents === 0) {
                continue;
            }
            $allocation['amount'] = self::centsToDecimal($netCents);
            $allocations[] = $allocation;
        }
        $openingIds = [];
        $purchaseIds = [];
        foreach ($allocations as $allocation) {
            if ($allocation['opening_payable_id'] !== null) {
                $openingIds[(int)$allocation['opening_payable_id']] = true;
            }
            if ($allocation['purchase_id'] !== null) {
                $purchaseIds[(int)$allocation['purchase_id']] = true;
            }
        }
        $openingRows = self::lockRowsByIds($pdo,
            'SELECT id, amount, settled_amount, status FROM supplier_opening_payables WHERE id IN (%s) ORDER BY id ASC FOR UPDATE',
            array_keys($openingIds));
        $purchaseRows = self::lockRowsByIds($pdo,
            'SELECT id, purchase_number, grand_total, returned_amount, paid_amount, due_amount, payment_status FROM purchases WHERE id IN (%s) ORDER BY id ASC FOR UPDATE',
            array_keys($purchaseIds));
        $allocatedCents = 0;
        foreach ($allocations as $allocation) {
            $cents = self::decimalToCents((string)$allocation['amount']);
            $allocatedCents += $cents;
            if ($allocation['opening_payable_id'] !== null) {
                $row = $openingRows[(int)$allocation['opening_payable_id']] ?? null;
                if (!$row || ($row['status'] ?? '') === 'VOID'
                    || self::decimalToCents((string)$row['settled_amount']) < $cents) {
                    throw new SupplierPaymentException(
                        'An opening payable settled by this paint adjustment cannot be reopened safely. Please review the supplier ledger manually.', 409
                    );
                }
                $openingRows[(int)$row['id']]['settled_amount'] =
                    self::centsToDecimal(self::decimalToCents((string)$row['settled_amount']) - $cents);
            } else {
                $row = $purchaseRows[(int)$allocation['purchase_id']] ?? null;
                $maxDueCents = self::decimalToCents((string)($row['grand_total'] ?? '0'))
                    - self::decimalToCents((string)($row['returned_amount'] ?? '0'));
                if (!$row
                    || self::decimalToCents((string)$row['paid_amount']) < $cents
                    || self::decimalToCents((string)$row['due_amount']) + $cents > $maxDueCents) {
                    throw new SupplierPaymentException(
                        'A purchase bill settled by this paint adjustment cannot be reopened safely. Please review the supplier ledger manually.', 409
                    );
                }
                $purchaseRows[(int)$row['id']]['paid_amount'] =
                    self::decimalToCents((string)$row['paid_amount']) - $cents;
                $purchaseRows[(int)$row['id']]['due_amount'] =
                    self::decimalToCents((string)$row['due_amount']) + $cents;
            }
        }
        if ($allocatedCents > $amountCents) {
            throw new SupplierPaymentException(
                'Allocations exceed the paint adjustment amount, so the ledger is inconsistent. Please review manually.', 409
            );
        }
        foreach ($allocations as $allocation) {
            $cents = self::decimalToCents((string)$allocation['amount']);
            $isPurchase = $allocation['purchase_id'] !== null;
            $pdo->prepare(
                'INSERT INTO supplier_payment_allocations (
                    payment_id, purchase_return_id, supplier_id, branch_id, purchase_id, opening_payable_id,
                    entry_type, amount, reversal_of_allocation_id, reversal_reason, created_by
                 ) VALUES (?, NULL, ?, ?, ?, ?, \'REVERSAL\', ?, ?, ?, ?)'
            )->execute([
                $paymentId, $supplierId, $branchId,
                $isPurchase ? (int)$allocation['purchase_id'] : null,
                $isPurchase ? null : (int)$allocation['opening_payable_id'],
                self::centsToDecimal($cents), (int)$allocation['id'], $reason, $userId,
            ]);
            if ($isPurchase) {
                $row = $purchaseRows[(int)$allocation['purchase_id']];
                $paidAfter = (int)$row['paid_amount'];
                $dueAfter = (int)$row['due_amount'];
                $statusAfter = $dueAfter === 0 ? 'PAID' : ($paidAfter > 0 ? 'PARTIAL' : 'DUE');
                $pdo->prepare('UPDATE purchases SET paid_amount = ?, due_amount = ?, payment_status = ? WHERE id = ?')
                    ->execute([self::centsToDecimal($paidAfter), self::centsToDecimal($dueAfter), $statusAfter, (int)$allocation['purchase_id']]);
            } else {
                $row = $openingRows[(int)$allocation['opening_payable_id']];
                $settledAfter = self::decimalToCents((string)$row['settled_amount']);
                $statusAfter = $settledAfter === 0 ? 'OPEN' : 'PARTIAL';
                $pdo->prepare('UPDATE supplier_opening_payables SET settled_amount = ?, status = ? WHERE id = ?')
                    ->execute([self::centsToDecimal($settledAfter), $statusAfter, (int)$allocation['opening_payable_id']]);
            }
        }
        $paidTotalCents = self::decimalToCents((string)$supplier['paid_amount']);
        if ($paidTotalCents < $amountCents) {
            throw new SupplierPaymentException(
                'Supplier total paid is less than this paint adjustment amount, so the ledger is inconsistent. Please review manually before reversing.', 409
            );
        }
        $newPaidCents = $paidTotalCents - $amountCents;
        $newBalanceCents = self::decimalToCents((string)$supplier['payable_balance']) + $allocatedCents;
        $pdo->prepare('UPDATE suppliers SET paid_amount = ?, payable_balance = ? WHERE id = ?')
            ->execute([self::centsToDecimal($newPaidCents), self::centsToDecimal($newBalanceCents), $supplierId]);
        $pdo->prepare(
            "UPDATE supplier_payments SET status = 'REVERSED', reversed_at = NOW(), reversal_reason = ?, reversed_by = ? WHERE id = ?"
        )->execute([$reason, $userId, $paymentId]);
        self::insertAudit($pdo, $userId, 'REVERSE_PAINT_CARD_ADJUSTMENT', 'Suppliers', $supplierId, sprintf(
            'Reversed paint card adjustment payment #%d of Rs. %s for supplier #%d (%s). Payable reopened Rs. %s. Reason: %s',
            $paymentId, self::formatCents($amountCents), $supplierId, (string)$supplier['company'],
            self::formatCents($allocatedCents), $reason
        ), $ip);
        return true;
    }

    private static function lockRowsByIds(PDO $pdo, string $sqlTemplate, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        sort($ids);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare(sprintf($sqlTemplate, $placeholders));
        $stmt->execute($ids);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[(int)$row['id']] = $row;
        }
        return $rows;
    }

    private static function runIdempotently(?string $key, string $hash, callable $work): array
    {
        try {
            return $work();
        } catch (PDOException $e) {
            Database::rollBack();
            if ($key !== null && (string)$e->getCode() === '23000') {
                $replay = self::findReplay(Database::getConnection(), $key, $hash);
                if ($replay !== null) {
                    return $replay;
                }
            }
            throw $e;
        }
    }

    private static function findReplay(PDO $pdo, ?string $key, string $hash): ?array
    {
        if ($key === null) {
            return null;
        }
        $stmt = $pdo->prepare(
            'SELECT id, supplier_id, branch_id, shift_id, purchase_id, amount, payment_method, status, reference_no, notes, idempotency_request_hash
             FROM supplier_payments WHERE idempotency_key = ? FOR UPDATE'
        );
        $stmt->execute([$key]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$existing) {
            return null;
        }
        if (!is_string($existing['idempotency_request_hash'])
            || !hash_equals($existing['idempotency_request_hash'], $hash)) {
            throw new SupplierPaymentException('Idempotency-Key has already been used for a different payment request.', 409);
        }
        if (($existing['status'] ?? '') === 'REVERSED') {
            throw new SupplierPaymentException(
                'This payment has already been recorded and later reversed. Please use a new Idempotency-Key for a new payment.', 409
            );
        }
        $paymentId = (int)$existing['id'];
        $allocStmt = $pdo->prepare(
            'SELECT a.id, a.purchase_id, a.opening_payable_id, a.entry_type, a.amount, p.purchase_number
             FROM supplier_payment_allocations a
             LEFT JOIN purchases p ON p.id = a.purchase_id
             WHERE a.payment_id = ? ORDER BY a.id ASC'
        );
        $allocStmt->execute([$paymentId]);
        $allocations = [];
        $allocatedCents = 0;
        foreach ($allocStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cents = self::decimalToCents((string)$row['amount']);
            $allocatedCents += ($row['entry_type'] ?? '') === 'REVERSAL' ? -$cents : $cents;
            $allocations[] = [
                'allocation_id' => (int)$row['id'],
                'target_type' => $row['purchase_id'] !== null ? 'purchase' : 'opening_payable',
                'purchase_id' => $row['purchase_id'] !== null ? (int)$row['purchase_id'] : null,
                'purchase_number' => $row['purchase_number'],
                'opening_payable_id' => $row['opening_payable_id'] !== null ? (int)$row['opening_payable_id'] : null,
                'entry_type' => (string)$row['entry_type'],
                'amount' => $cents / 100,
            ];
        }
        $amountCents = self::decimalToCents((string)$existing['amount']);
        $balanceStmt = $pdo->prepare('SELECT payable_balance FROM suppliers WHERE id = ?');
        $balanceStmt->execute([(int)$existing['supplier_id']]);
        $balanceCents = self::decimalToCents((string)($balanceStmt->fetchColumn() ?: '0'));
        $result = self::result(
            $paymentId, (int)$existing['supplier_id'],
            $existing['branch_id'] !== null ? (int)$existing['branch_id'] : null,
            $existing['shift_id'] !== null ? (int)$existing['shift_id'] : null,
            $existing['purchase_id'] !== null ? (int)$existing['purchase_id'] : null,
            ['amount_cents' => $amountCents, 'method' => (string)$existing['payment_method'],
             'reference_no' => $existing['reference_no'], 'notes' => $existing['notes']],
            $allocatedCents, max(0, $amountCents - $allocatedCents), max(0, $balanceCents), $allocations, true
        );
        if ($existing['purchase_id'] !== null) {
            $pStmt = $pdo->prepare('SELECT purchase_number, paid_amount, due_amount, payment_status FROM purchases WHERE id = ?');
            $pStmt->execute([(int)$existing['purchase_id']]);
            $purchase = $pStmt->fetch(PDO::FETCH_ASSOC);
            if ($purchase) {
                $result['purchase_number'] = (string)$purchase['purchase_number'];
                $result['paid_amount'] = self::decimalToCents((string)$purchase['paid_amount']) / 100;
                $result['due_amount'] = self::decimalToCents((string)$purchase['due_amount']) / 100;
                $result['payment_status'] = (string)$purchase['payment_status'];
            }
        }
        return $result;
    }

    private static function requireAdmin(array $session): void
    {
        if (($session['role'] ?? '') !== 'ADMIN') {
            throw new SupplierPaymentException('Forbidden: Administrator privileges required for this action.', 403);
        }
    }

    public static function lockSupplier(PDO $pdo, int $supplierId): array
    {
        $stmt = $pdo->prepare(
            'SELECT id, name, company, total_purchases, paid_amount, payable_balance, status
             FROM suppliers WHERE id = ? FOR UPDATE'
        );
        $stmt->execute([$supplierId]);
        $supplier = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$supplier) {
            throw new SupplierPaymentException('Supplier not found.', 404);
        }
        return $supplier;
    }

    public static function lockActiveBranch(PDO $pdo, int $branchId): void
    {
        $stmt = $pdo->prepare('SELECT id, status FROM branches WHERE id = ? LOCK IN SHARE MODE');
        $stmt->execute([$branchId]);
        $branch = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$branch) {
            throw new SupplierPaymentException('Session branch does not exist. Please sign in again.');
        }
        if (($branch['status'] ?? '') !== 'ACTIVE') {
            throw new SupplierPaymentException('Session branch is not active. Supplier payments cannot be recorded for it.');
        }
    }

    public static function lockCashShiftIfNeeded(
        PDO $pdo, string $method, int $branchId, int $userId,
        string $action = 'recording a cash supplier payment'
    ): ?int {
        if ($method !== 'Cash') {
            return null;
        }
        $stmt = $pdo->prepare(
            "SELECT id FROM cash_drawer_shifts
             WHERE status = 'OPEN' AND branch_id = ? AND cashier_id = ?
             ORDER BY opened_at DESC, id DESC LIMIT 1 FOR UPDATE"
        );
        $stmt->execute([$branchId, $userId]);
        $shiftId = $stmt->fetchColumn();
        if ($shiftId === false) {
            throw new SupplierPaymentException(
                'No open cash drawer shift found for your branch. Please open a shift before ' . $action . '.', 409
            );
        }
        return (int)$shiftId;
    }

    private static function lockGeneralTargets(PDO $pdo, int $supplierId, int $branchId): array
    {
        $stmt = $pdo->prepare(
            "SELECT id, amount, settled_amount, remaining_amount, ordering_date
             FROM supplier_opening_payables
             WHERE supplier_id = ? AND branch_id = ? AND status IN ('OPEN', 'PARTIAL') AND remaining_amount > 0
             ORDER BY ordering_date ASC, id ASC FOR UPDATE"
        );
        $stmt->execute([$supplierId, $branchId]);
        $targets = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $targets[] = [
                'type' => 'opening_payable', 'id' => (int)$row['id'],
                'date' => (string)$row['ordering_date'], 'type_order' => 0,
                'amount_cents' => self::decimalToCents((string)$row['amount']),
                'settled_cents' => self::decimalToCents((string)$row['settled_amount']),
                'remaining_cents' => self::decimalToCents((string)$row['remaining_amount']),
            ];
        }
        $stmt = $pdo->prepare(
            'SELECT id, purchase_number, paid_amount, due_amount, purchase_date
             FROM purchases
             WHERE supplier_id = ? AND branch_id = ? AND due_amount > 0
             ORDER BY purchase_date ASC, id ASC FOR UPDATE'
        );
        $stmt->execute([$supplierId, $branchId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $targets[] = [
                'type' => 'purchase', 'id' => (int)$row['id'],
                'purchase_number' => (string)$row['purchase_number'],
                'date' => substr((string)$row['purchase_date'], 0, 10), 'type_order' => 1,
                'paid_cents' => self::decimalToCents((string)$row['paid_amount']),
                'remaining_cents' => self::decimalToCents((string)$row['due_amount']),
            ];
        }
        usort($targets, static fn (array $a, array $b): int =>
            [$a['date'], $a['type_order'], $a['id']] <=> [$b['date'], $b['type_order'], $b['id']]);
        return $targets;
    }

    /** Advance sources oldest-first: payments and return credits. */
    private static function lockAdvanceSources(PDO $pdo, int $supplierId, int $branchId): array
    {
        $payStmt = $pdo->prepare(
            "SELECT id, amount, payment_date FROM supplier_payments
             WHERE supplier_id = ? AND branch_id = ? AND status = 'COMPLETED'
             ORDER BY payment_date ASC, id ASC FOR UPDATE"
        );
        $payStmt->execute([$supplierId, $branchId]);
        $payments = $payStmt->fetchAll(PDO::FETCH_ASSOC);

        $retStmt = $pdo->prepare(
            'SELECT id, total_amount, created_at FROM purchase_returns
             WHERE supplier_id = ? AND branch_id = ?
             ORDER BY created_at ASC, id ASC FOR UPDATE'
        );
        $retStmt->execute([$supplierId, $branchId]);
        $returns = $retStmt->fetchAll(PDO::FETCH_ASSOC);

        $netStmt = $pdo->prepare(
            "SELECT payment_id, purchase_return_id,
                    COALESCE(SUM(CASE WHEN entry_type = 'REVERSAL' THEN -amount ELSE amount END), 0) AS net_allocated
             FROM supplier_payment_allocations
             WHERE supplier_id = ? AND branch_id = ?
             GROUP BY payment_id, purchase_return_id"
        );
        $netStmt->execute([$supplierId, $branchId]);
        $netByPayment = [];
        $netByReturn = [];
        foreach ($netStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($row['payment_id'] !== null) {
                $netByPayment[(int)$row['payment_id']] = self::decimalToCents((string)$row['net_allocated']);
            }
            if ($row['purchase_return_id'] !== null) {
                $netByReturn[(int)$row['purchase_return_id']] = self::decimalToCents((string)$row['net_allocated']);
            }
        }
        $sources = [];
        foreach ($payments as $payment) {
            $remainder = self::decimalToCents((string)$payment['amount']) - ($netByPayment[(int)$payment['id']] ?? 0);
            if ($remainder > 0) {
                $sources[] = [
                    'payment_id' => (int)$payment['id'], 'purchase_return_id' => null,
                    'remainder_cents' => $remainder, 'date' => (string)$payment['payment_date'], 'type_order' => 0,
                ];
            }
        }
        foreach ($returns as $return) {
            $remainder = self::decimalToCents((string)$return['total_amount']) - ($netByReturn[(int)$return['id']] ?? 0);
            if ($remainder > 0) {
                $sources[] = [
                    'payment_id' => null, 'purchase_return_id' => (int)$return['id'],
                    'remainder_cents' => $remainder, 'date' => (string)$return['created_at'], 'type_order' => 1,
                ];
            }
        }
        usort($sources, static fn (array $a, array $b): int =>
            [$a['date'], $a['type_order'], $a['payment_id'] ?? $a['purchase_return_id']]
            <=> [$b['date'], $b['type_order'], $b['payment_id'] ?? $b['purchase_return_id']]);
        return $sources;
    }

    public static function insertPayment(
        PDO $pdo, int $supplierId, int $branchId, ?int $shiftId, ?int $purchaseId,
        array $payment, int $userId, ?string $hash
    ): int {
        $stmt = $pdo->prepare(
            'INSERT INTO supplier_payments (
                supplier_id, branch_id, shift_id, purchase_id, amount, payment_method,
                status, reference_no, notes, paid_by, idempotency_key, idempotency_request_hash
             ) VALUES (?, ?, ?, ?, ?, ?, \'COMPLETED\', ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $supplierId, $branchId, $shiftId, $purchaseId,
            self::centsToDecimal($payment['amount_cents']), $payment['method'],
            $payment['reference_no'], $payment['notes'], $userId,
            $payment['idempotency_key'] ?? null,
            ($payment['idempotency_key'] ?? null) !== null ? $hash : null,
        ]);
        return (int)$pdo->lastInsertId();
    }

    /** Insert one immutable allocation and update its target. */
    public static function applyAllocation(
        PDO $pdo, ?int $paymentId, ?int $purchaseReturnId, int $supplierId, int $branchId,
        int $userId, array $target, int $allocateCents
    ): array {
        $isPurchase = $target['type'] === 'purchase';
        $stmt = $pdo->prepare(
            'INSERT INTO supplier_payment_allocations (
                payment_id, purchase_return_id, supplier_id, branch_id, purchase_id, opening_payable_id,
                entry_type, amount, reversal_of_allocation_id, reversal_reason, created_by
             ) VALUES (?, ?, ?, ?, ?, ?, \'ALLOCATION\', ?, NULL, NULL, ?)'
        );
        $stmt->execute([
            $paymentId, $purchaseReturnId, $supplierId, $branchId,
            $isPurchase ? $target['id'] : null,
            $isPurchase ? null : $target['id'],
            self::centsToDecimal($allocateCents), $userId,
        ]);
        $allocationId = (int)$pdo->lastInsertId();
        $remainingAfter = $target['remaining_cents'] - $allocateCents;
        if ($isPurchase) {
            $paidAfter = (int)($target['paid_cents'] ?? 0) + $allocateCents;
            $statusAfter = $remainingAfter === 0 ? 'PAID' : 'PARTIAL';
            $pdo->prepare('UPDATE purchases SET paid_amount = ?, due_amount = ?, payment_status = ? WHERE id = ?')
                ->execute([self::centsToDecimal($paidAfter), self::centsToDecimal($remainingAfter), $statusAfter, $target['id']]);
            return [
                'allocation_id' => $allocationId, 'target_type' => 'purchase',
                'purchase_id' => $target['id'], 'purchase_number' => $target['purchase_number'] ?? null,
                'opening_payable_id' => null, 'amount' => $allocateCents / 100,
                'paid_amount_after' => $paidAfter / 100, 'due_amount_after' => $remainingAfter / 100,
                'status_after' => $statusAfter,
            ];
        }
        $settledAfter = (int)($target['settled_cents'] ?? 0) + $allocateCents;
        $statusAfter = $remainingAfter === 0 ? 'SETTLED' : 'PARTIAL';
        $pdo->prepare('UPDATE supplier_opening_payables SET settled_amount = ?, status = ? WHERE id = ?')
            ->execute([self::centsToDecimal($settledAfter), $statusAfter, $target['id']]);
        return [
            'allocation_id' => $allocationId, 'target_type' => 'opening_payable',
            'purchase_id' => null, 'purchase_number' => null,
            'opening_payable_id' => $target['id'], 'amount' => $allocateCents / 100,
            'settled_amount_after' => $settledAfter / 100, 'remaining_amount_after' => $remainingAfter / 100,
            'status_after' => $statusAfter,
        ];
    }

    private static function updateSupplierTotals(PDO $pdo, array $supplier, int $amountCents, int $allocatedCents): int
    {
        $newPaid = self::decimalToCents((string)$supplier['paid_amount']) + $amountCents;
        // S-17: no zero floor — allocated money settles recorded
        // due and cannot legitimately exceed the stored payable;
        // flooring would silently erase a ledger inconsistency.
        $newBalance = self::decimalToCents((string)$supplier['payable_balance']) - $allocatedCents;
        if ($newBalance < 0) {
            throw new SupplierPaymentException(
                'Allocated amount exceeds the supplier payable balance, so the ledger is inconsistent. '
                . 'Please review the supplier ledger manually before recording this payment.',
                409
            );
        }
        $pdo->prepare('UPDATE suppliers SET paid_amount = ?, payable_balance = ? WHERE id = ?')
            ->execute([self::centsToDecimal($newPaid), self::centsToDecimal($newBalance), (int)$supplier['id']]);
        return $newBalance;
    }

    private static function result(
        int $paymentId, int $supplierId, ?int $branchId, ?int $shiftId, ?int $purchaseId,
        array $payment, int $allocatedCents, int $advanceCents, int $newBalanceCents,
        array $allocations, bool $replay
    ): array {
        return [
            'payment_id' => $paymentId,
            'supplier_id' => $supplierId,
            'branch_id' => $branchId,
            'shift_id' => $shiftId,
            'purchase_id' => $purchaseId,
            'amount' => $payment['amount_cents'] / 100,
            'payment_method' => $payment['method'],
            'allocated_amount' => $allocatedCents / 100,
            'advance_amount' => $advanceCents / 100,
            'new_balance' => $newBalanceCents / 100,
            'allocations' => $allocations,
            'idempotent_replay' => $replay,
        ];
    }

    public static function normalizeInput(array $input, ?string $defaultNotes): array
    {
        $amountCents = self::parseAmountToCents($input['amount'] ?? null);
        if ($amountCents === null || $amountCents <= 0) {
            throw new SupplierPaymentException('Payment amount must be greater than zero and have at most 2 decimal places.');
        }
        $rawMethod = $input['payment_method'] ?? 'Cash';
        if (!is_string($rawMethod) || trim($rawMethod) === '') {
            throw new SupplierPaymentException('Payment method is required.');
        }
        $methodKey = strtolower(trim($rawMethod));
        if (!isset(self::METHODS[$methodKey])) {
            throw new SupplierPaymentException('Payment method must be Cash, Card, Bank Transfer, EasyPaisa/JazzCash, or Cheque.');
        }
        $reference = self::optionalText($input['reference_no'] ?? null, 100);
        if ($reference === false) {
            throw new SupplierPaymentException('Reference number must be text of at most 100 characters.');
        }
        $notes = self::optionalText($input['notes'] ?? null, 2000);
        if ($notes === false) {
            throw new SupplierPaymentException('Notes must be text of at most 2000 characters.');
        }
        $key = $input['idempotency_key'] ?? null;
        if ($key !== null) {
            if (!is_string($key) || trim($key) === '' || strlen(trim($key)) > 128) {
                throw new SupplierPaymentException('Idempotency-Key must be text of at most 128 characters.');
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

    private static function requestHash(string $kind, ?int $supplierId, ?int $purchaseId, int $branchId, int $userId, array $payment): string
    {
        return hash('sha256', (string)json_encode([
            'kind' => $kind, 'supplier_id' => $supplierId, 'purchase_id' => $purchaseId,
            'branch_id' => $branchId, 'user_id' => $userId,
            'amount_cents' => $payment['amount_cents'], 'payment_method' => $payment['method'],
            'reference_no' => $payment['reference_no'], 'notes' => $payment['notes'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function sessionBranchId(array $session): int
    {
        $branchId = (int)($session['branchId'] ?? 0);
        if ($branchId <= 0) {
            throw new SupplierPaymentException('Session branch is missing. Please sign in again.');
        }
        return $branchId;
    }

    public static function insertAudit(PDO $pdo, int $userId, string $action, string $module, int $recordId, string $details, string $ip): void
    {
        $pdo->prepare(
            'INSERT INTO audit_logs (user_id, action, module, record_id, details, ip_address) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$userId, $action, $module, $recordId, $details, substr($ip, 0, 45)]);
    }

    public static function parseAmountToCents(mixed $value): ?int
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

    public static function decimalToCents(string $value): int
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

    public static function centsToDecimal(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $abs = abs($cents);
        return sprintf('%s%d.%02d', $sign, intdiv($abs, 100), $abs % 100);
    }

    public static function formatCents(int $cents): string
    {
        return number_format($cents / 100, 2);
    }

    public static function optionalText(mixed $value, int $maxLength): string|null|false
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
