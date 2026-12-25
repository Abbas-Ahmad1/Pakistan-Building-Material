-- Migration 021: sales-return COGS/profit reversal amounts.
-- Profit & loss attributes a return to the month it was recorded in,
-- not the month of the original sale, so each return must carry the
-- exact COGS and gross-profit amounts it reversed. New returns store
-- them at processing time; existing returns are backfilled from the
-- batch-restore audit rows (inventory_batch_transactions SALE_RETURN),
-- falling back to returned quantity x original sale-line unit cost for
-- legacy returns without batch rows. Profit reversed is always
-- refund value minus COGS reversed, matching the return transaction.
ALTER TABLE `sales_returns` ADD COLUMN `cogs_reversed_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `excess_amount`;
ALTER TABLE `sales_returns` ADD COLUMN `profit_reversed_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `cogs_reversed_amount`;
UPDATE `sales_returns` sr
SET sr.`cogs_reversed_amount` = COALESCE((
        SELECT SUM(bt.`quantity` * bt.`unit_cost`)
        FROM `inventory_batch_transactions` bt
        WHERE bt.`transaction_type` = 'SALE_RETURN'
          AND bt.`reference_id` = sr.`id`
    ), (
        SELECT SUM(sri.`returned_quantity` * si.`unit_cost`)
        FROM `sales_return_items` sri
        INNER JOIN `sale_items` si ON si.`id` = sri.`sale_item_id`
        WHERE sri.`return_id` = sr.`id`
    ), 0.00);
UPDATE `sales_returns`
SET `profit_reversed_amount` = ROUND(`total_refund_amount` - `cogs_reversed_amount`, 2);
