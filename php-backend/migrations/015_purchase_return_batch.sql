-- Migration 015: purchase return specific batch selection (Stage 3).
-- inventory_batches.purchase_item_id links a batch to the exact purchase
-- bill line that created it; purchase_return_items.batch_id records which
-- batch a return actually reduced. Both are nullable: legacy batches and
-- legacy returns stay valid with NULL, and nothing is fabricated.
-- Backfill is unambiguous-only: a batch is linked when its purchase bill
-- has exactly one purchase item for that product at the same unit cost.
-- Ambiguous legacy batches keep NULL and returns on them keep the FIFO
-- fallback until new purchases create linked batches.

ALTER TABLE `inventory_batches`
  ADD COLUMN `purchase_item_id` INT NULL AFTER `purchase_id`,
  ADD INDEX `idx_batch_purchase_item` (`purchase_item_id`),
  ADD CONSTRAINT `fk_batches_purchase_item` FOREIGN KEY (`purchase_item_id`)
    REFERENCES `purchase_items` (`id`) ON DELETE SET NULL;

ALTER TABLE `purchase_return_items`
  ADD COLUMN `batch_id` INT NULL AFTER `purchase_item_id`,
  ADD INDEX `idx_purchase_return_items_batch` (`batch_id`),
  ADD CONSTRAINT `fk_purchase_return_items_batch` FOREIGN KEY (`batch_id`)
    REFERENCES `inventory_batches` (`id`) ON DELETE SET NULL;

-- Unambiguous backfill only: exactly one matching purchase item on the
-- batch's purchase bill for the same product and unit cost.
UPDATE `inventory_batches` b
JOIN (
  SELECT b2.id AS batch_id, MIN(pi.id) AS item_id
  FROM `inventory_batches` b2
  JOIN `purchase_items` pi
    ON pi.purchase_id = b2.purchase_id
   AND pi.product_id = b2.product_id
   AND pi.unit_cost = b2.unit_cost
  WHERE b2.purchase_id IS NOT NULL
    AND b2.purchase_item_id IS NULL
  GROUP BY b2.id
  HAVING COUNT(*) = 1
) m ON m.batch_id = b.id
SET b.purchase_item_id = m.item_id
WHERE b.purchase_item_id IS NULL;
