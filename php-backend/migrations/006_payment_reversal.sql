-- =========================================================================
-- Migration 006: Customer Payment Reversal (Stage 2E)
-- =========================================================================
-- Records who reversed a customer payment and in which cash drawer shift
-- the cash was paid back out. The original payment row and its immutable
-- allocations are preserved; reversal creates REVERSAL allocation rows
-- (schema from migration 005) and marks the payment REVERSED.
--
-- reversal_shift_id is the shift that physically returns the cash. It is
-- deliberately separate from shift_id (the shift that received the cash),
-- so reversing in a later shift never rewrites the closed original
-- shift report: the cash-out is counted in the reversal shift instead.
-- Non-cash reversals leave reversal_shift_id NULL.
--
-- NOTE: The migration runner strips comments and splits statements on
-- semicolons. This migration is a single ALTER statement, so it is
-- splitter-safe.

ALTER TABLE `customer_payments`
  ADD COLUMN `reversed_by` INT NULL AFTER `reversal_reason`,
  ADD COLUMN `reversal_shift_id` INT NULL AFTER `reversed_by`,
  ADD INDEX `idx_cust_payments_reversal_shift` (`reversal_shift_id`),
  ADD CONSTRAINT `fk_cust_payments_reversed_by` FOREIGN KEY (`reversed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_cust_payments_reversal_shift` FOREIGN KEY (`reversal_shift_id`) REFERENCES `cash_drawer_shifts` (`id`);
