-- Migration 041: inter-branch stock transfer reversal (M-20,
-- 2026-12-31 master audit Batch D).
--
-- Until now a completed transfer could not be undone except by
-- making a brand-new transfer back, which re-ran FIFO at the
-- destination and could move different cost layers than the ones
-- that originally arrived. Now POST /api/branches/transfers/{id}/
-- reverse (ADMIN only) creates a linked reversal transfer
-- (reversal_of_id -> original, branches swapped), marks the
-- original REVERSED with reversed_at/reversed_by, and restores the
-- exact batch layers. The UNIQUE index on reversal_of_id makes a
-- second reversal of the same transfer impossible at the DB level
-- (NULLs never collide, so ordinary transfers are unaffected).
--
-- stock_transfer_batch_layers is the layer ledger the old schema
-- lacked: transfer() used to create destination batches with the
-- same batch number/cost but recorded no link back to the source
-- batch, so exact restoration was unprovable. Every moved slice
-- now records source batch, destination batch and a full cost
-- snapshot. Transfers made before this migration have no layer
-- rows; reversal falls back to the destination batches stamped
-- "(Transfer #<number>)" in their notes and only proceeds when
-- those layers are still fully intact, otherwise it blocks 409.
--
-- Deploy order: run this migration with (or before) the Batch D
-- code; the code requires these columns/table (same convention as
-- migration 039).

ALTER TABLE `stock_transfers`
  MODIFY COLUMN `status` ENUM('COMPLETED', 'PENDING', 'CANCELLED', 'REVERSED') NOT NULL DEFAULT 'COMPLETED',
  ADD COLUMN `reversal_of_id` INT DEFAULT NULL AFTER `status`,
  ADD COLUMN `reversed_at` DATETIME DEFAULT NULL AFTER `reversal_of_id`,
  ADD COLUMN `reversed_by` INT DEFAULT NULL AFTER `reversed_at`,
  ADD UNIQUE INDEX `uq_transfers_reversal_of` (`reversal_of_id`),
  ADD INDEX `idx_transfers_reversed_by` (`reversed_by`),
  ADD CONSTRAINT `fk_transfers_reversal_of` FOREIGN KEY (`reversal_of_id`) REFERENCES `stock_transfers` (`id`) ON DELETE RESTRICT,
  ADD CONSTRAINT `fk_transfers_reversed_by` FOREIGN KEY (`reversed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

CREATE TABLE `stock_transfer_batch_layers` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `transfer_id` INT NOT NULL,
  `product_id` INT NOT NULL,
  `source_batch_id` INT DEFAULT NULL,
  `destination_batch_id` INT DEFAULT NULL,
  `supplier_id` INT DEFAULT NULL,
  `purchase_id` INT DEFAULT NULL,
  `purchase_item_id` INT DEFAULT NULL,
  `batch_number` VARCHAR(100) NOT NULL,
  `unit_cost` DECIMAL(14,4) NOT NULL DEFAULT 0.0000,
  `retail_selling_price` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `wholesale_selling_price` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `quantity` DECIMAL(12,2) NOT NULL,
  `received_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_transfer_layers_transfer` (`transfer_id`),
  INDEX `idx_transfer_layers_product` (`product_id`),
  INDEX `idx_transfer_layers_dest_batch` (`destination_batch_id`),
  CONSTRAINT `fk_transfer_layers_transfer` FOREIGN KEY (`transfer_id`) REFERENCES `stock_transfers` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_transfer_layers_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
  CONSTRAINT `fk_transfer_layers_source_batch` FOREIGN KEY (`source_batch_id`) REFERENCES `inventory_batches` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_transfer_layers_dest_batch` FOREIGN KEY (`destination_batch_id`) REFERENCES `inventory_batches` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_transfer_layers_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_transfer_layers_purchase` FOREIGN KEY (`purchase_id`) REFERENCES `purchases` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_transfer_layers_purchase_item` FOREIGN KEY (`purchase_item_id`) REFERENCES `purchase_items` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_transfer_layers_qty` CHECK (`quantity` > 0 AND `unit_cost` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
