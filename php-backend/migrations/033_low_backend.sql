-- Migration 033: LOW backend batch (2026-12-29 audit BE-07..DB-08).
-- Safe widening / tightening only; no data is rewritten or dropped.
-- Run BEFORE deploying the matching code is not required (code works
-- on both shapes), but run it before relying on the wider money
-- columns or the RESTRICT foreign keys. Back up first, as always.
--
-- DB-05 money width consistency: header totals were widened to
-- DECIMAL(14,2) earlier, but many component money columns stayed
-- DECIMAL(12,2) (max Rs. 9,999,999,999.99), so a valid total could
-- overflow its own tax/discount/payment/price parts. Widen every
-- remaining money column to DECIMAL(14,2). Quantities/stock stay
-- DECIMAL(12,2) and percentages keep their width: they are not
-- money. purchase_items / purchase_return_items unit_cost joins
-- the other unit costs at DECIMAL(14,4) (032 landed-cost precision).
-- MODIFY to a wider DECIMAL is lossless on MySQL and MariaDB.

ALTER TABLE `products`
  MODIFY `selling_price` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  MODIFY `wholesale_price` DECIMAL(14,2) NOT NULL DEFAULT 0.00;

ALTER TABLE `cash_drawer_shifts`
  MODIFY `opening_balance` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  MODIFY `cash_sales_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  MODIFY `other_sales_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  MODIFY `total_sales_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  MODIFY `cash_refunds_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  MODIFY `drawer_expenses_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  MODIFY `expected_closing_cash` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  MODIFY `actual_closing_cash` DECIMAL(14,2) DEFAULT NULL,
  MODIFY `cash_difference` DECIMAL(14,2) NOT NULL DEFAULT 0.00;

ALTER TABLE `drawer_expenses`
  MODIFY `amount` DECIMAL(14,2) NOT NULL;

ALTER TABLE `customers`
  MODIFY `credit_limit` DECIMAL(14,2) NOT NULL DEFAULT 0.00;

ALTER TABLE `customer_payments`
  MODIFY `amount` DECIMAL(14,2) NOT NULL;

ALTER TABLE `purchases`
  MODIFY `tax_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  MODIFY `discount_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00;

ALTER TABLE `purchase_items`
  MODIFY `unit_cost` DECIMAL(14,4) NOT NULL;

ALTER TABLE `supplier_payments`
  MODIFY `amount` DECIMAL(14,2) NOT NULL;

ALTER TABLE `sales`
  MODIFY `tax_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  MODIFY `discount_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  MODIFY `loading_fee` DECIMAL(14,2) NOT NULL DEFAULT 0.00;

ALTER TABLE `sale_items`
  MODIFY `unit_price` DECIMAL(14,2) NOT NULL,
  MODIFY `discount` DECIMAL(14,2) NOT NULL DEFAULT 0.00;

ALTER TABLE `sales_return_items`
  MODIFY `unit_price` DECIMAL(14,2) NOT NULL;

ALTER TABLE `inventory_batches`
  MODIFY `retail_selling_price` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  MODIFY `wholesale_selling_price` DECIMAL(14,2) NOT NULL DEFAULT 0.00;

ALTER TABLE `inventory_batch_transactions`
  MODIFY `unit_price` DECIMAL(14,2) NOT NULL DEFAULT 0.00;

ALTER TABLE `product_price_history`
  MODIFY `old_selling_price` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  MODIFY `new_selling_price` DECIMAL(14,2) NOT NULL DEFAULT 0.00;

ALTER TABLE `quotations`
  MODIFY `discount_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  MODIFY `loading_fee` DECIMAL(14,2) NOT NULL DEFAULT 0.00;

ALTER TABLE `quotation_items`
  MODIFY `unit_price` DECIMAL(14,2) NOT NULL;

ALTER TABLE `purchase_return_items`
  MODIFY `unit_cost` DECIMAL(14,4) NOT NULL;

ALTER TABLE `paint_card_returns`
  MODIFY `card_amount` DECIMAL(14,2) NOT NULL;

ALTER TABLE `paint_card_claim_settlements`
  MODIFY `amount` DECIMAL(14,2) NOT NULL;

ALTER TABLE `hawala_payments`
  MODIFY `amount` DECIMAL(14,2) NOT NULL;

ALTER TABLE `hawala_client_funds`
  MODIFY `amount` DECIMAL(14,2) NOT NULL;

ALTER TABLE `hawala_orders`
  MODIFY `total_amount` DECIMAL(14,2) NOT NULL;

ALTER TABLE `hawala_order_receivers`
  MODIFY `amount` DECIMAL(14,2) NOT NULL;

-- DB-06 CASCADE on financial history: deleting a sale/purchase/
-- return/shift/transfer/batch parent silently erased its money
-- lines. The application never deletes those parents (void/reverse
-- flows preserve history), so RESTRICT only stops manual SQL /
-- future code from destroying financial history by accident.
-- Kept CASCADE deliberately: branch_stocks and product_price_history
-- (product/branch hard-delete of a no-history record relies on it),
-- quotation_items (quotation delete removes items explicitly),
-- subcategories and user_sessions (not financial history).

ALTER TABLE `stock_transfer_items`
  DROP FOREIGN KEY `fk_transfer_items_transfer`,
  ADD CONSTRAINT `fk_transfer_items_transfer` FOREIGN KEY (`transfer_id`) REFERENCES `stock_transfers` (`id`) ON DELETE RESTRICT;

ALTER TABLE `drawer_expenses`
  DROP FOREIGN KEY `fk_drawer_exp_shift`,
  ADD CONSTRAINT `fk_drawer_exp_shift` FOREIGN KEY (`shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE RESTRICT;

ALTER TABLE `purchase_items`
  DROP FOREIGN KEY `fk_purchase_items_purchase`,
  ADD CONSTRAINT `fk_purchase_items_purchase` FOREIGN KEY (`purchase_id`) REFERENCES `purchases` (`id`) ON DELETE RESTRICT;

ALTER TABLE `sale_items`
  DROP FOREIGN KEY `fk_sale_items_sale`,
  ADD CONSTRAINT `fk_sale_items_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`id`) ON DELETE RESTRICT;

ALTER TABLE `sale_delivery_logs`
  DROP FOREIGN KEY `fk_del_sale`,
  ADD CONSTRAINT `fk_del_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`id`) ON DELETE RESTRICT;

ALTER TABLE `sale_delivery_logs`
  DROP FOREIGN KEY `fk_del_item`,
  ADD CONSTRAINT `fk_del_item` FOREIGN KEY (`sale_item_id`) REFERENCES `sale_items` (`id`) ON DELETE RESTRICT;

ALTER TABLE `sales_return_items`
  DROP FOREIGN KEY `fk_ret_items_return`,
  ADD CONSTRAINT `fk_ret_items_return` FOREIGN KEY (`return_id`) REFERENCES `sales_returns` (`id`) ON DELETE RESTRICT;

ALTER TABLE `inventory_batch_transactions`
  DROP FOREIGN KEY `fk_batch_tx_batch`,
  ADD CONSTRAINT `fk_batch_tx_batch` FOREIGN KEY (`batch_id`) REFERENCES `inventory_batches` (`id`) ON DELETE RESTRICT;

-- DB-07 migration 017 index, incremental path: 017 skipped adding
-- uq_customers_phone_canonical when duplicate mobiles existed at
-- upgrade time, and nothing ever retried it. Retry here with the
-- same guard: add the index only when it is missing AND no
-- duplicates remain. If duplicates still exist this is a no-op and
-- the migrator status warning keeps naming the manual merge step
-- (017 header) instead of the migration crashing every later run.

SET @dup_count_033 = (
  SELECT COUNT(*) FROM (
    SELECT `phone_canonical` FROM `customers`
    WHERE `phone_canonical` IS NOT NULL
    GROUP BY `phone_canonical`
    HAVING COUNT(*) > 1
  ) AS `dups_033`
);

SET @index_exists_033 = (
  SELECT COUNT(*) FROM `information_schema`.`STATISTICS`
  WHERE `TABLE_SCHEMA` = DATABASE()
    AND `TABLE_NAME` = 'customers'
    AND `INDEX_NAME` = 'uq_customers_phone_canonical'
);

SET @sql_033 = IF(
  @dup_count_033 = 0 AND @index_exists_033 = 0,
  'ALTER TABLE `customers` ADD UNIQUE INDEX `uq_customers_phone_canonical` (`phone_canonical`)',
  'SELECT 1'
);

PREPARE `stmt_033` FROM @sql_033;
EXECUTE `stmt_033`;
DEALLOCATE PREPARE `stmt_033`;
