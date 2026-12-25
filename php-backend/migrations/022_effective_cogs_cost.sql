-- Migration 022: effective COGS cost per batch allocation (HIGH F01).
-- Under WEIGHTED_AVERAGE (AVCO) costing, sale COGS is charged at the
-- product weighted-average cost, but inventory_batch_transactions only
-- stored the depleted batch's FIFO unit_cost, so a sales return / sale
-- void reversed COGS at the FIFO cost and profit never matched the
-- original sale. cogs_unit_cost records the effective per-unit cost
-- actually charged to COGS on each SALE allocation (WAC under AVCO,
-- batch cost under FIFO); SALE_RETURN / SALE_VOID rows carry the same
-- value so the reversal is exact. unit_cost keeps its meaning: the
-- batch layer's own cost (stock valuation / restore).
-- Legacy rows are backfilled from the sale line's effective unit_cost
-- (sale_items.unit_cost already stores the effective COGS cost);
-- rows with no sale line stay NULL and code falls back to unit_cost.
ALTER TABLE `inventory_batch_transactions`
  ADD COLUMN `cogs_unit_cost` DECIMAL(12,2) DEFAULT NULL AFTER `unit_cost`;

UPDATE `inventory_batch_transactions` bt
INNER JOIN `sale_items` si ON si.`id` = bt.`sale_item_id`
SET bt.`cogs_unit_cost` = si.`unit_cost`
WHERE bt.`transaction_type` IN ('SALE', 'SALE_RETURN', 'SALE_VOID')
  AND bt.`cogs_unit_cost` IS NULL;
