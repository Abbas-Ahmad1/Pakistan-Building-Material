-- Migration 032: MEDIUM business-money fixes (2026-12-29 audit).
-- NOTE: 031 is reserved for the CNIC work by another agent; this
-- migration is independent of it and must run before the matching
-- code is deployed (drawer/summary queries read the new columns).
--
-- BIZ-07 landed-cost precision: batch/WAC unit costs widen from
-- DECIMAL(12,2) to DECIMAL(14,4). A landed unit cost rounded to the
-- paisa (e.g. Rs. 1.005 -> 1.01) multiplied by a large quantity
-- distorted batch value/COGS; 4dp keeps batch value reconciling to
-- the purchase grand total within a paisa. Money columns stay 2dp.
-- BIZ-18: sale_items.order_discount_allocated records each line's
-- share of the order discount (line_profit is net of it for new
-- sales; legacy rows keep 0 and reports allocate on read).
-- BIZ-16: paint settlements and hawala client funds gain a
-- reversal state (ADMIN reversal with reason/audit). Cash received
-- in a now-closed shift is handed back from the reversal shift
-- (reversal_shift_id), so a closed Z-report never changes; the
-- drawer metric mirrors the customer-payment reversal rule.

ALTER TABLE `products`
  MODIFY `purchase_price` DECIMAL(14,4) NOT NULL DEFAULT 0.0000,
  MODIFY `previous_cost` DECIMAL(14,4) NOT NULL DEFAULT 0.0000,
  MODIFY `weighted_avg_cost` DECIMAL(14,4) NOT NULL DEFAULT 0.0000;

ALTER TABLE `inventory_batches`
  MODIFY `unit_cost` DECIMAL(14,4) NOT NULL DEFAULT 0.0000;

ALTER TABLE `inventory_batch_transactions`
  MODIFY `unit_cost` DECIMAL(14,4) NOT NULL,
  MODIFY `cogs_unit_cost` DECIMAL(14,4) DEFAULT NULL;

ALTER TABLE `inventory_transactions`
  MODIFY `unit_cost` DECIMAL(14,4) NOT NULL DEFAULT 0.0000;

ALTER TABLE `sale_items`
  MODIFY `unit_cost` DECIMAL(14,4) NOT NULL,
  ADD COLUMN `order_discount_allocated` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `discount`;

ALTER TABLE `product_price_history`
  MODIFY `old_cost` DECIMAL(14,4) NOT NULL DEFAULT 0.0000,
  MODIFY `new_cost` DECIMAL(14,4) NOT NULL DEFAULT 0.0000;

ALTER TABLE `paint_card_claim_settlements`
  ADD COLUMN `status` ENUM('ACTIVE', 'REVERSED') NOT NULL DEFAULT 'ACTIVE' AFTER `method`,
  ADD COLUMN `reversal_reason` VARCHAR(255) DEFAULT NULL,
  ADD COLUMN `reversed_by` INT DEFAULT NULL,
  ADD COLUMN `reversed_at` DATETIME DEFAULT NULL,
  ADD COLUMN `reversal_shift_id` INT DEFAULT NULL,
  ADD INDEX `idx_paint_settlements_status` (`status`),
  ADD CONSTRAINT `fk_paint_settlements_reverser` FOREIGN KEY (`reversed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_paint_settlements_reversal_shift` FOREIGN KEY (`reversal_shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL;

ALTER TABLE `hawala_client_funds`
  ADD COLUMN `status` ENUM('ACTIVE', 'REVERSED') NOT NULL DEFAULT 'ACTIVE' AFTER `method`,
  ADD COLUMN `reversal_reason` VARCHAR(255) DEFAULT NULL,
  ADD COLUMN `reversed_by` INT DEFAULT NULL,
  ADD COLUMN `reversed_at` DATETIME DEFAULT NULL,
  ADD COLUMN `reversal_shift_id` INT DEFAULT NULL,
  ADD INDEX `idx_hawala_funds_status` (`status`),
  ADD CONSTRAINT `fk_hawala_funds_reverser` FOREIGN KEY (`reversed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_hawala_funds_reversal_shift` FOREIGN KEY (`reversal_shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL;
