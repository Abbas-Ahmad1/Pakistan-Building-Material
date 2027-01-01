<?php
declare(strict_types=1);

namespace App\Core;

use PDO;

/**
 * Canonical drawer-cash metric (BIZ-13): the ONE expected-cash
 * formula, shared by CashDrawerController (Z-report) and
 * ZakatController (cash in hand) so the two can never drift apart
 * again — Zakat's private copy had silently missed the paint-card
 * and hawala terms and the loading-fee add-back.
 */
class DrawerCashHelper
{
    /** Migration 052 column probe (void_shift_id), cached per table. */
    private static function hasVoidShiftColumn(PDO $pdo, string $table): bool
    {
        static $cache = [];
        if (!isset($cache[$table])) {
            try {
                $cache[$table] = (bool)$pdo->query(
                    "SHOW COLUMNS FROM {$table} LIKE 'void_shift_id'"
                )->fetchColumn();
            } catch (\Throwable $e) {
                $cache[$table] = false;
            }
        }
        return $cache[$table];
    }

    /** Migration 052 unpay-events table probe. */
    private static function hasUnpayEventsTable(PDO $pdo): bool
    {
        static $exists = null;
        if ($exists === null) {
            try {
                $exists = (bool)$pdo->query(
                    "SHOW TABLES LIKE 'hawala_receiver_unpay_events'"
                )->fetchColumn();
            } catch (\Throwable $e) {
                $exists = false;
            }
        }
        return $exists;
    }

    /**
     * Drawer cash metrics without double-counting khata settlements.
     *
     * sales.paid_amount grows both at checkout and when a later settlement
     * allocation pays part of the invoice. Physical cash in this shift is:
     *
     *   opening
     *   + Cash-method sales paid_amount for this shift
     *   - net settlement allocations on those Cash-method sales
     *     (that paid_amount growth was not checkout cash in this shift;
     *      it may have been non-cash, or cash received in another shift)
     *   + Cash customer payments received in this shift
     *     (opening-debt, invoice and advance cash alike)
     *   - Cash payment reversals paid back out in this shift
     *   - cash refunds - drawer expenses
     *
     * Stage 2E reversal cases:
     * - Same shift: a payment received and reversed in this shift nets to
     *   zero. It is excluded from cash-in (status REVERSED with
     *   reversal_shift_id = this shift) and is not subtracted again as
     *   cash-out, because the cash never left this drawer's count.
     * - Later shift: cash-in stays counted in the receiving shift even
     *   after reversal, so a closed shift report never changes, and the
     *   cash-out is subtracted in the reversal shift that physically
     *   returns the money.
     * - Non-cash reversal has reversal_shift_id NULL and no drawer effect.
     * Settlement allocations are net of REVERSAL rows, and reopening a
     * Cash invoice restores paid_amount by the same amount, so that pair
     * also nets to zero in whichever shift the invoice belongs to.
     *
     * So a cash settlement of a Cash invoice from this same shift counts
     * once (paid_amount growth is removed, the payment itself is added),
     * cash for opening debt or a Credit/Bank invoice counts once through
     * the payment, and a non-cash settlement of a Cash invoice adds no
     * drawer cash. Initial checkout payments keep shift_id NULL and are
     * represented by the sale itself, never by customer_payments.
     * Stage C: cash checkout now always carries the cashier's OPEN
     * shift_id, and paid_amount is capped at the bill total while
     * tendered/change are record-only — so a Rs. 620 bill paid with a
     * Rs. 1,000 note adds exactly Rs. 620 here, never Rs. 1,000.
     * Legacy settlements recorded before allocations existed have no
     * allocation row and remain counted through paid_amount, as before.
     *
     * VOID sales (migration 014) are deliberately NOT excluded from
     * the cash/other sales sums above, nor from the settlement and
     * sales-return terms keyed to the original sale's shift: the cash
     * really entered this drawer, and excluding it would rewrite a
     * closed shift's Z-report. The void cash refund is paid out of
     * the then-current OPEN shift and must be recorded against that
     * shift by the void endpoint (its own cash-out term there), the
     * same way a later-shift payment reversal is handled above. A
     * same-shift void then nets to zero; a later-shift void leaves
     * this shift untouched and subtracts in the refunding shift.
     * Void REVERSAL allocations (reversal_reason 'SALE_VOID: ...') are
     * excluded from the settlement term below: the void restores that
     * money as advance, and counting the reversal here would raise
     * this shift's expected cash by the allocated amount.
     *
     * Loading-fee Store Credit (BIZ-03): a later fee reduction drops
     * a Cash sale's paid_amount by the credit parked on the khata
     * while the cash stays in this drawer, so that credit is added
     * back in the cash-sales term below (like return excess) and a
     * closed shift's expected cash never moves. See the inline note.
     */
    public static function metrics(PDO $pdo, int $shiftId): array
    {
        // paid_amount drops by a return's excess_amount; add back only
        // the cash-retained part (excess - external_refund_amount, F04)
        // so the original (possibly closed) shift never changes. The
        // external part was bank/card money that never sat in this
        // drawer as cash; adding it back would invent drawer cash
        // (excess 400, external 300 -> add back 100, not 400). The cash
        // part leaves in the refund shift via cash_refunds_amount below.
        //
        // BIZ-03: a later loading-fee reduction on a fully/over-paid
        // bill likewise drops paid_amount by the Store Credit excess
        // it parks on the khata, but no cash leaves any drawer — the
        // money is still physically in the original shift. Add that
        // credit back here, exactly like the return excess, or the
        // recomputed expected cash of a CLOSED shift falls by the
        // credit amount. The full credit is added back (there is no
        // external-refund part: nothing was refunded), and only for
        // Cash-method sales, because only their paid_amount feeds this
        // term — a Bank/Credit sale's paid_amount never entered
        // expected cash, so adding its credit back would invent cash.
        // Settlement allocations are untouched by a fee reduction, so
        // cash_sales - settlements returns to the pre-reduction value
        // whether the bill was paid at checkout, by later settlement,
        // or a mix. When the credit is later spent, its allocation on
        // the new sale nets against that sale's paid_amount growth in
        // the settlement term, so it is never counted twice. The
        // credit row is identified by the trace updateLoadingFee
        // writes (Store Credit, sale_id NULL, reference = invoice
        // number, same customer/branch, loading-fee notes), which
        // also covers credits created before this fix; return Store
        // Credit carries the return number and different notes, so it
        // cannot match and double-count with the return add-back.
        // Status is deliberately not filtered: the add-back mirrors
        // the paid_amount drop, which stands whatever later happens
        // to the credit itself.
        $cashSalesStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(s.paid_amount), 0)
                  + COALESCE((SELECT SUM(sr.excess_amount - COALESCE(sr.external_refund_amount, 0)) FROM sales_returns sr
                              INNER JOIN sales s2 ON sr.sale_id = s2.id
                              WHERE s2.shift_id = ? AND s2.payment_method = 'Cash'), 0)
                  + COALESCE((SELECT SUM(cp.amount) FROM customer_payments cp
                              INNER JOIN sales s3
                                ON cp.reference_no = s3.invoice_number
                               AND cp.customer_id = s3.customer_id
                               AND cp.branch_id <=> s3.branch_id
                              WHERE s3.shift_id = ? AND s3.payment_method = 'Cash'
                                AND cp.payment_method = 'Store Credit'
                                AND cp.sale_id IS NULL
                                AND cp.notes LIKE 'Khata credit from loading fee reduction on invoice #%'), 0)
             FROM sales s
             WHERE s.shift_id = ? AND s.payment_method = 'Cash'"
        );
        $cashSalesStmt->execute([$shiftId, $shiftId, $shiftId]);

        $otherSalesStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(paid_amount), 0) FROM sales
             WHERE shift_id = ? AND payment_method != 'Cash'"
        );
        $otherSalesStmt->execute([$shiftId]);

        // Cash received in this shift. A payment reversed in a LATER
        // shift still counts here (the cash really was in this drawer,
        // and a closed report must not change); only a payment reversed
        // in this same shift is excluded, netting it to zero.
        $customerCashStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(amount), 0) FROM customer_payments
             WHERE shift_id = ? AND payment_method = 'Cash'
               AND (status = 'COMPLETED' OR reversal_shift_id IS NULL OR reversal_shift_id <> ?)"
        );
        $customerCashStmt->execute([$shiftId, $shiftId]);

        // Cash paid back out in this shift for payments received in an
        // earlier shift. Same-shift reversals are already netted above
        // and must not be subtracted a second time.
        $reversalCashOutStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(amount), 0) FROM customer_payments
             WHERE reversal_shift_id = ? AND payment_method = 'Cash'
               AND status = 'REVERSED'
               AND (shift_id IS NULL OR shift_id <> ?)"
        );
        $reversalCashOutStmt->execute([$shiftId, $shiftId]);

        // Stage D: cash paid out to suppliers in this shift. A payment
        // reversed in a LATER shift still counts here (closed report
        // unchanged); same-shift reversal nets to zero. Initial purchase
        // cash payments carry shift_id and are counted here exactly once;
        // no other drawer term represents purchase cash.
        $supplierCashStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(amount), 0) FROM supplier_payments
             WHERE shift_id = ? AND payment_method = 'Cash'
               AND (status = 'COMPLETED' OR reversal_shift_id IS NULL OR reversal_shift_id <> ?)"
        );
        $supplierCashStmt->execute([$shiftId, $shiftId]);

        // Cash back in from reversing a supplier payment paid in an
        // earlier shift. Same-shift reversals already netted above.
        $supplierReversalStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(amount), 0) FROM supplier_payments
             WHERE reversal_shift_id = ? AND payment_method = 'Cash'
               AND status = 'REVERSED'
               AND (shift_id IS NULL OR shift_id <> ?)"
        );
        $supplierReversalStmt->execute([$shiftId, $shiftId]);

        $settlementStmt = $pdo->prepare(
            "SELECT COALESCE(SUM(
                        CASE WHEN a.entry_type = 'REVERSAL'
                                  AND (a.reversal_reason LIKE 'SALE_VOID:%' OR a.reversal_reason LIKE 'SALES_RETURN:%') THEN 0
                             WHEN a.entry_type = 'REVERSAL' THEN -a.amount
                             ELSE a.amount END
                    ), 0)
             FROM customer_payment_allocations a
             INNER JOIN sales s ON s.id = a.sale_id
             WHERE s.shift_id = ? AND s.payment_method = 'Cash'"
        );
        $settlementStmt->execute([$shiftId]);

        $expStmt = $pdo->prepare(
            'SELECT COALESCE(SUM(amount), 0) FROM drawer_expenses WHERE shift_id = ?'
        );
        $expStmt->execute([$shiftId]);

        // Paint card claims (migration 025): cash paid out for a
        // returned prize card leaves this drawer; cash claim money
        // received back from the company enters it. VOID returns are
        // excluded (void is only allowed while the shift is OPEN, so
        // a closed report never changes). Tables may not exist until
        // migration 025 runs, so guard instead of breaking the drawer.
        // L-18: every term below is integer cents parsed from
        // the DECIMAL sum string, like the older terms — the
        // paint/hawala/loading/udhaar terms used to be float
        // casts, so expected cash could drift a paisa.
        // R-24 correcting entries (migration 052): cash handed
        // back/taken out in THIS shift to correct an entry whose
        // original shift is already closed. Same-shift voids net
        // in the original leg instead and never reach these terms.
        $correctionInCents = 0;
        $correctionOutCents = 0;
        $paintCardOutCents = 0;
        $paintCardInCents = 0;
        $paintCardReversalOutCents = 0;
        static $paintTablesExist = null;
        if ($paintTablesExist === null) {
            try {
                $paintTablesExist = (bool)$pdo->query(
                    "SHOW TABLES LIKE 'paint_card_returns'"
                )->fetchColumn();
            } catch (\Throwable $e) {
                $paintTablesExist = false;
            }
        }
        // BIZ-16 reversal columns arrive with migration 032; until
        // it runs the drawer keeps the pre-reversal formula instead
        // of breaking on a missing column.
        static $reversalColumnsExist = null;
        if ($reversalColumnsExist === null) {
            try {
                $reversalColumnsExist = (bool)$pdo->query(
                    "SHOW COLUMNS FROM paint_card_claim_settlements LIKE 'status'"
                )->fetchColumn();
            } catch (\Throwable $e) {
                $reversalColumnsExist = false;
            }
        }
        if ($paintTablesExist) {
            if (self::hasVoidShiftColumn($pdo, 'paint_card_returns')) {
                // R-24: voided after this shift closed (void_shift_id
                // is the correcting shift) still counts here; voided
                // while open (void_shift_id = this shift) nets out.
                $paintOutStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(card_amount), 0) FROM paint_card_returns
                     WHERE shift_id = ?
                       AND (status = 'ACTIVE'
                            OR (void_shift_id IS NOT NULL AND void_shift_id <> ?))"
                );
                $paintOutStmt->execute([$shiftId, $shiftId]);
                $paintCorrStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(card_amount), 0) FROM paint_card_returns
                     WHERE status = 'VOID' AND void_shift_id = ?
                       AND (shift_id IS NULL OR shift_id <> ?)"
                );
                $paintCorrStmt->execute([$shiftId, $shiftId]);
                $correctionInCents += self::decimalToCents((string)$paintCorrStmt->fetchColumn());
            } else {
                $paintOutStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(card_amount), 0) FROM paint_card_returns
                     WHERE shift_id = ? AND status = 'ACTIVE'"
                );
                $paintOutStmt->execute([$shiftId]);
            }
            $paintCardOutCents = self::decimalToCents((string)$paintOutStmt->fetchColumn());

            // BIZ-16/R-02: a settlement reversed in this same shift
            // nets to zero here (reversal_shift_id = this shift);
            // reversed in a later shift it still counts here
            // (closed report unchanged) and leaves via the reversal
            // cash-out term in that later shift. Legacy rows
            // reversed while the original shift was OPEN before
            // R-02 carry reversal_shift_id NULL — for a Cash row
            // with a shift_id that is unambiguously a same-shift
            // reversal (the closed-shift path always records the
            // cash-out shift), so REVERSED + NULL is also excluded
            // here instead of counting cash that was handed back.
            // A closed shift's stored expected-cash snapshot is
            // untouched; only a still-open shift's live expected
            // cash (and the recomputed detail term) corrects.
            if ($reversalColumnsExist) {
                $paintInStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(amount), 0) FROM paint_card_claim_settlements
                     WHERE shift_id = ? AND method = 'Cash'
                       AND (status = 'ACTIVE'
                            OR (reversal_shift_id IS NOT NULL AND reversal_shift_id <> ?))"
                );
                $paintInStmt->execute([$shiftId, $shiftId]);
                $paintCardInCents = self::decimalToCents((string)$paintInStmt->fetchColumn());

                $paintReversalStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(amount), 0) FROM paint_card_claim_settlements
                     WHERE reversal_shift_id = ? AND method = 'Cash'
                       AND status = 'REVERSED'
                       AND (shift_id IS NULL OR shift_id <> ?)"
                );
                $paintReversalStmt->execute([$shiftId, $shiftId]);
                $paintCardReversalOutCents = self::decimalToCents((string)$paintReversalStmt->fetchColumn());
            } else {
                $paintInStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(amount), 0) FROM paint_card_claim_settlements
                     WHERE shift_id = ? AND method = 'Cash'"
                );
                $paintInStmt->execute([$shiftId]);
                $paintCardInCents = self::decimalToCents((string)$paintInStmt->fetchColumn());
            }
        }

        // Hawala Hundi (migration 027): cash paid to a receiver
        // leaves this drawer; cash advance/settlement received from
        // the client enters it. VOID payments are excluded (void is
        // only allowed while the shift is OPEN). Guarded until the
        // migration runs, like paint cards above.
        $hawalaOutCents = 0;
        $hawalaInCents = 0;
        $hawalaReversalOutCents = 0;
        static $hawalaTablesExist = null;
        if ($hawalaTablesExist === null) {
            try {
                $hawalaTablesExist = (bool)$pdo->query(
                    "SHOW TABLES LIKE 'hawala_payments'"
                )->fetchColumn();
            } catch (\Throwable $e) {
                $hawalaTablesExist = false;
            }
        }
        if ($hawalaTablesExist) {
            if (self::hasVoidShiftColumn($pdo, 'hawala_payments')) {
                $hawalaOutStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(amount), 0) FROM hawala_payments
                     WHERE shift_id = ?
                       AND (status = 'ACTIVE'
                            OR (void_shift_id IS NOT NULL AND void_shift_id <> ?))"
                );
                $hawalaOutStmt->execute([$shiftId, $shiftId]);
                $hawalaCorrStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(amount), 0) FROM hawala_payments
                     WHERE status = 'VOID' AND void_shift_id = ?
                       AND (shift_id IS NULL OR shift_id <> ?)"
                );
                $hawalaCorrStmt->execute([$shiftId, $shiftId]);
                $correctionInCents += self::decimalToCents((string)$hawalaCorrStmt->fetchColumn());
            } else {
                $hawalaOutStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(amount), 0) FROM hawala_payments
                     WHERE shift_id = ? AND status = 'ACTIVE'"
                );
                $hawalaOutStmt->execute([$shiftId]);
            }
            $hawalaOutCents = self::decimalToCents((string)$hawalaOutStmt->fetchColumn());

            // BIZ-16/R-02: same reversal rule as paint settlements
            // above, including legacy REVERSED + NULL (same-shift
            // reversal recorded before R-02) netting to zero.
            if ($reversalColumnsExist) {
                $hawalaInStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(amount), 0) FROM hawala_client_funds
                     WHERE shift_id = ? AND method = 'Cash'
                       AND (status = 'ACTIVE'
                            OR (reversal_shift_id IS NOT NULL AND reversal_shift_id <> ?))"
                );
                $hawalaInStmt->execute([$shiftId, $shiftId]);
                $hawalaInCents = self::decimalToCents((string)$hawalaInStmt->fetchColumn());

                $hawalaReversalStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(amount), 0) FROM hawala_client_funds
                     WHERE reversal_shift_id = ? AND method = 'Cash'
                       AND status = 'REVERSED'
                       AND (shift_id IS NULL OR shift_id <> ?)"
                );
                $hawalaReversalStmt->execute([$shiftId, $shiftId]);
                $hawalaReversalOutCents = self::decimalToCents((string)$hawalaReversalStmt->fetchColumn());
            } else {
                $hawalaInStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(amount), 0) FROM hawala_client_funds
                     WHERE shift_id = ? AND method = 'Cash'"
                );
                $hawalaInStmt->execute([$shiftId]);
                $hawalaInCents = self::decimalToCents((string)$hawalaInStmt->fetchColumn());
            }
        }

        // Hawala orders (migration 028): ticking a CASH receiver
        // pays cash out of this drawer, exactly like a direct
        // hawala payment, so PAID receivers keyed to the shift add
        // to hawala cash out. Unticking (ADMIN, shift OPEN) flips
        // back to PENDING and the term drops out. R-01: a non-cash
        // order (BANK/JAZZCASH/EASYPAISA, migration 046) never
        // touches the drawer — new payouts record shift_id NULL,
        // and the method filter below also keeps legacy non-cash
        // payouts (forced onto a shift before R-01) out of
        // expected cash. Guarded until migration 028 runs.
        static $hawalaOrderTablesExist = null;
        if ($hawalaOrderTablesExist === null) {
            try {
                $hawalaOrderTablesExist = (bool)$pdo->query(
                    "SHOW TABLES LIKE 'hawala_order_receivers'"
                )->fetchColumn();
            } catch (\Throwable $e) {
                $hawalaOrderTablesExist = false;
            }
        }
        if ($hawalaOrderTablesExist) {
            static $hawalaOrderMethodExists = null;
            if ($hawalaOrderMethodExists === null) {
                try {
                    $hawalaOrderMethodExists = (bool)$pdo->query(
                        "SHOW COLUMNS FROM hawala_orders LIKE 'payment_method'"
                    )->fetchColumn();
                } catch (\Throwable $e) {
                    $hawalaOrderMethodExists = false;
                }
            }
            if ($hawalaOrderMethodExists) {
                $hawalaOrderOutStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(r.amount), 0)
                     FROM hawala_order_receivers r
                     INNER JOIN hawala_orders o ON o.id = r.order_id
                     WHERE r.shift_id = ? AND r.status = 'PAID'
                       AND COALESCE(o.payment_method, 'CASH') = 'CASH'"
                );
            } else {
                // Pre-046: every order payout was drawer cash.
                $hawalaOrderOutStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(amount), 0) FROM hawala_order_receivers
                     WHERE shift_id = ? AND status = 'PAID'"
                );
            }
            $hawalaOrderOutStmt->execute([$shiftId]);
            $hawalaOutCents += self::decimalToCents((string)$hawalaOrderOutStmt->fetchColumn());

            // R-05/R-24 unpay events: a receiver unticked after
            // this (original) shift closed keeps its cash-out here
            // via the event (the receiver row itself is PENDING
            // again); the cash back in is a correcting entry in
            // the shift that took it. Same-shift unticks net to
            // zero (correction = original) and add nothing.
            if (self::hasUnpayEventsTable($pdo)) {
                $unpayOutStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(amount), 0)
                     FROM hawala_receiver_unpay_events
                     WHERE original_shift_id = ? AND payment_method = 'CASH'
                       AND correction_shift_id IS NOT NULL
                       AND correction_shift_id <> ?"
                );
                $unpayOutStmt->execute([$shiftId, $shiftId]);
                $hawalaOutCents += self::decimalToCents((string)$unpayOutStmt->fetchColumn());
                $unpayCorrStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(amount), 0)
                     FROM hawala_receiver_unpay_events
                     WHERE correction_shift_id = ? AND payment_method = 'CASH'
                       AND (original_shift_id IS NULL OR original_shift_id <> ?)"
                );
                $unpayCorrStmt->execute([$shiftId, $shiftId]);
                $correctionInCents += self::decimalToCents((string)$unpayCorrStmt->fetchColumn());
            }
        }

        // Loading / Unloading (migration 036): cash paid to the
        // mazdoor leaves this drawer. The fee itself entered via
        // the bill's paid_amount, so only the payout is a term
        // here. VOID payments excluded (void only while OPEN).
        // Guarded until migration 036 runs, like paint/hawala.
        $loadingFeeOutCents = 0;
        static $loadingTableExists = null;
        if ($loadingTableExists === null) {
            try {
                $loadingTableExists = (bool)$pdo->query(
                    "SHOW TABLES LIKE 'loading_fee_payments'"
                )->fetchColumn();
            } catch (\Throwable $e) {
                $loadingTableExists = false;
            }
        }
        if ($loadingTableExists) {
            if (self::hasVoidShiftColumn($pdo, 'loading_fee_payments')) {
                $loadingOutStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(amount), 0) FROM loading_fee_payments
                     WHERE shift_id = ?
                       AND (status = 'ACTIVE'
                            OR (void_shift_id IS NOT NULL AND void_shift_id <> ?))"
                );
                $loadingOutStmt->execute([$shiftId, $shiftId]);
                $loadingCorrStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(amount), 0) FROM loading_fee_payments
                     WHERE status = 'VOID' AND void_shift_id = ?
                       AND (shift_id IS NULL OR shift_id <> ?)"
                );
                $loadingCorrStmt->execute([$shiftId, $shiftId]);
                $correctionInCents += self::decimalToCents((string)$loadingCorrStmt->fetchColumn());
            } else {
                $loadingOutStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(amount), 0) FROM loading_fee_payments
                     WHERE shift_id = ? AND status = 'ACTIVE'"
                );
                $loadingOutStmt->execute([$shiftId]);
            }
            $loadingFeeOutCents = self::decimalToCents((string)$loadingOutStmt->fetchColumn());
        }

        // General Udhaar (migration 038): cash loan given leaves
        // this drawer, repayment cash returns to the shift that
        // received it. Neither is sale/expense/profit. VOID rows
        // excluded (void only while OPEN, so closed reports never
        // change). Guarded until migration 038 runs.
        $udhaarOutCents = 0;
        $udhaarInCents = 0;
        static $udhaarTablesExist = null;
        if ($udhaarTablesExist === null) {
            try {
                $udhaarTablesExist = (bool)$pdo->query(
                    "SHOW TABLES LIKE 'general_loans'"
                )->fetchColumn();
            } catch (\Throwable $e) {
                $udhaarTablesExist = false;
            }
        }
        if ($udhaarTablesExist) {
            if (self::hasVoidShiftColumn($pdo, 'general_loans')) {
                $udhaarOutStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(amount), 0) FROM general_loans
                     WHERE shift_id = ?
                       AND (status <> 'VOID'
                            OR (void_shift_id IS NOT NULL AND void_shift_id <> ?))"
                );
                $udhaarOutStmt->execute([$shiftId, $shiftId]);
                $loanCorrStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(amount), 0) FROM general_loans
                     WHERE status = 'VOID' AND void_shift_id = ?
                       AND (shift_id IS NULL OR shift_id <> ?)"
                );
                $loanCorrStmt->execute([$shiftId, $shiftId]);
                $correctionInCents += self::decimalToCents((string)$loanCorrStmt->fetchColumn());
            } else {
                $udhaarOutStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(amount), 0) FROM general_loans
                     WHERE shift_id = ? AND status <> 'VOID'"
                );
                $udhaarOutStmt->execute([$shiftId]);
            }
            $udhaarOutCents = self::decimalToCents((string)$udhaarOutStmt->fetchColumn());

            if (self::hasVoidShiftColumn($pdo, 'general_loan_repayments')) {
                $udhaarInStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(amount), 0) FROM general_loan_repayments
                     WHERE shift_id = ?
                       AND (status = 'ACTIVE'
                            OR (void_shift_id IS NOT NULL AND void_shift_id <> ?))"
                );
                $udhaarInStmt->execute([$shiftId, $shiftId]);
                // Voiding a repayment hands the cash back OUT.
                $repayCorrStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(amount), 0) FROM general_loan_repayments
                     WHERE status = 'VOID' AND void_shift_id = ?
                       AND (shift_id IS NULL OR shift_id <> ?)"
                );
                $repayCorrStmt->execute([$shiftId, $shiftId]);
                $correctionOutCents += self::decimalToCents((string)$repayCorrStmt->fetchColumn());
            } else {
                $udhaarInStmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(amount), 0) FROM general_loan_repayments
                     WHERE shift_id = ? AND status = 'ACTIVE'"
                );
                $udhaarInStmt->execute([$shiftId]);
            }
            $udhaarInCents = self::decimalToCents((string)$udhaarInStmt->fetchColumn());
        }

        // Cash refunds out of THIS shift: sales-return refunds keyed to
        // the refund shift that paid them (sales_returns.shift_id,
        // migration 016; legacy NULL rows keep the original sale shift)
        // plus sale-void cash refunds keyed to the void shift.
        $refStmt = $pdo->prepare(
            "SELECT COALESCE((SELECT SUM(sr.cash_refund_amount)
                              FROM sales_returns sr
                              INNER JOIN sales s ON sr.sale_id = s.id
                              WHERE COALESCE(sr.shift_id, s.shift_id) = ?), 0)
                  + COALESCE((SELECT SUM(void_cash_refund) FROM sales
                              WHERE void_shift_id = ? AND status = 'VOID'), 0)"
        );
        $refStmt->execute([$shiftId, $shiftId]);

        return [
            'cash_sales_amount' => self::decimalToCents((string)$cashSalesStmt->fetchColumn()) / 100,
            'other_sales_amount' => self::decimalToCents((string)$otherSalesStmt->fetchColumn()) / 100,
            'customer_cash_payments_amount' => self::decimalToCents((string)$customerCashStmt->fetchColumn()) / 100,
            'reversal_cash_out_amount' => self::decimalToCents((string)$reversalCashOutStmt->fetchColumn()) / 100,
            'supplier_cash_payments_amount' => self::decimalToCents((string)$supplierCashStmt->fetchColumn()) / 100,
            'supplier_reversal_cash_in_amount' => self::decimalToCents((string)$supplierReversalStmt->fetchColumn()) / 100,
            'settlement_allocations_on_cash_sales_amount' => self::decimalToCents((string)$settlementStmt->fetchColumn()) / 100,
            'drawer_expenses_amount' => self::decimalToCents((string)$expStmt->fetchColumn()) / 100,
            'paint_card_cash_out_amount' => $paintCardOutCents / 100,
            'paint_card_claim_cash_in_amount' => $paintCardInCents / 100,
            'hawala_cash_out_amount' => $hawalaOutCents / 100,
            'hawala_client_cash_in_amount' => $hawalaInCents / 100,
            'paint_card_reversal_cash_out_amount' => $paintCardReversalOutCents / 100,
            'hawala_reversal_cash_out_amount' => $hawalaReversalOutCents / 100,
            'loading_fee_cash_out_amount' => $loadingFeeOutCents / 100,
            'general_udhaar_cash_out_amount' => $udhaarOutCents / 100,
            'general_udhaar_cash_in_amount' => $udhaarInCents / 100,
            'cash_refunds_amount' => self::decimalToCents((string)$refStmt->fetchColumn()) / 100,
            'correction_cash_in_amount' => $correctionInCents / 100,
            'correction_cash_out_amount' => $correctionOutCents / 100,
        ];
    }

    public static function expectedCash(float $openingFloat, array $metrics): float
    {
        // Integer-cents arithmetic throughout (L-18); metrics
        // arrive as exact cents/100, so round() recovers the
        // exact paisa count with no float drift.
        $cents = (int)round($openingFloat * 100)
            + (int)round($metrics['cash_sales_amount'] * 100)
            - (int)round($metrics['settlement_allocations_on_cash_sales_amount'] * 100)
            + (int)round($metrics['customer_cash_payments_amount'] * 100)
            - (int)round(($metrics['reversal_cash_out_amount'] ?? 0) * 100)
            - (int)round(($metrics['supplier_cash_payments_amount'] ?? 0) * 100)
            + (int)round(($metrics['supplier_reversal_cash_in_amount'] ?? 0) * 100)
            - (int)round($metrics['cash_refunds_amount'] * 100)
            - (int)round($metrics['drawer_expenses_amount'] * 100)
            - (int)round(($metrics['paint_card_cash_out_amount'] ?? 0) * 100)
            + (int)round(($metrics['paint_card_claim_cash_in_amount'] ?? 0) * 100)
            - (int)round(($metrics['hawala_cash_out_amount'] ?? 0) * 100)
            + (int)round(($metrics['hawala_client_cash_in_amount'] ?? 0) * 100)
            - (int)round(($metrics['paint_card_reversal_cash_out_amount'] ?? 0) * 100)
            - (int)round(($metrics['hawala_reversal_cash_out_amount'] ?? 0) * 100)
            - (int)round(($metrics['loading_fee_cash_out_amount'] ?? 0) * 100)
            - (int)round(($metrics['general_udhaar_cash_out_amount'] ?? 0) * 100)
            + (int)round(($metrics['general_udhaar_cash_in_amount'] ?? 0) * 100)
            + (int)round(($metrics['correction_cash_in_amount'] ?? 0) * 100)
            - (int)round(($metrics['correction_cash_out_amount'] ?? 0) * 100);
        return $cents / 100;
    }

    /** Parse a signed DECIMAL string from MySQL into integer cents. */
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

}
