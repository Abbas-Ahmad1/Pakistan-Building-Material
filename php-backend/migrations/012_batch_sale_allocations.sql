-- =========================================================================
-- Migration 012: Batch sale allocations (Stage G batch-wise selling price)
-- inventory_batch_transactions records, for every SALE allocation, which
-- sale_item it belongs to and the batch selling price actually charged,
-- so sales returns can restore the original batch/cost/price.
-- =========================================================================

ALTER TABLE `inventory_batch_transactions`
  ADD COLUMN `unit_price` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `unit_cost`,
  ADD COLUMN `sale_item_id` INT DEFAULT NULL AFTER `reference_id`,
  ADD INDEX `idx_batch_tx_sale_item` (`sale_item_id`);
