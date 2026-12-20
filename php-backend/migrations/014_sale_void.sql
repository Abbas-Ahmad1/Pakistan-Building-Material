-- Migration 014: ADMIN sale void (Stage 2 of pre-deployment plan).
-- A voided sale keeps its invoice, grand_total, paid_amount, COGS and
-- profit as the pre-void snapshot; status='VOID' excludes it from every
-- revenue/profit/due aggregation. due_amount and net_total are set to 0
-- by the void transaction, and the void_* snapshot columns record how
-- the bill was unwound: checkout money refunded (void_checkout_refund,
-- of which void_cash_refund left the void shift's drawer), khata
-- allocations restored as advance (void_advance_restored), and unpaid
-- due cancelled (void_due_cancelled). Identity at void time:
--   grand_total = void_checkout_refund + void_advance_restored
--               + void_due_cancelled.
-- Existing sales are COMPLETED with zero snapshots; nothing is
-- backfilled or fabricated.

ALTER TABLE `sales`
  ADD COLUMN `status` ENUM('COMPLETED', 'VOID') NOT NULL DEFAULT 'COMPLETED' AFTER `loading_fee`,
  ADD COLUMN `voided_at` DATETIME NULL AFTER `status`,
  ADD COLUMN `voided_by` INT NULL AFTER `voided_at`,
  ADD COLUMN `void_reason` VARCHAR(500) NULL AFTER `voided_by`,
  ADD COLUMN `void_shift_id` INT NULL AFTER `void_reason`,
  ADD COLUMN `void_checkout_refund` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `void_shift_id`,
  ADD COLUMN `void_cash_refund` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `void_checkout_refund`,
  ADD COLUMN `void_advance_restored` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `void_cash_refund`,
  ADD COLUMN `void_due_cancelled` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `void_advance_restored`,
  ADD COLUMN `void_refund_reference` VARCHAR(100) NULL AFTER `void_due_cancelled`,
  ADD INDEX `idx_sales_void_status` (`status`),
  ADD CONSTRAINT `fk_sales_voided_by` FOREIGN KEY (`voided_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_sales_void_shift` FOREIGN KEY (`void_shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `chk_sales_void` CHECK (
    (`status` = 'COMPLETED' AND `voided_at` IS NULL AND `void_reason` IS NULL)
    OR (`status` = 'VOID' AND `voided_at` IS NOT NULL
        AND `void_reason` IS NOT NULL AND TRIM(`void_reason`) <> '')
  ),
  ADD CONSTRAINT `chk_sales_void_amounts` CHECK (
    `void_checkout_refund` >= 0 AND `void_cash_refund` >= 0
    AND `void_cash_refund` <= `void_checkout_refund`
    AND `void_advance_restored` >= 0 AND `void_due_cancelled` >= 0
  );

-- Stock restored by a void is its own audit type, never disguised as a
-- customer return (sales_returns rows block voiding entirely).
ALTER TABLE `inventory_transactions`
  MODIFY COLUMN `transaction_type`
    ENUM('PURCHASE', 'SALE', 'PURCHASE_RETURN', 'SALE_RETURN', 'SALE_VOID', 'ADJUSTMENT_IN', 'ADJUSTMENT_OUT')
    NOT NULL;
