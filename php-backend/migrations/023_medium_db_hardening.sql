-- Migration 023: MEDIUM batch DB hardening (DB-01..06).
--
-- What this adds, one statement at a time so the migrator can resume
-- after any failure and replay safely (already-applied DDL is
-- skipped by name):
--   1. Foreign keys that were missing (payment -> sale/purchase,
--      delivery recorded_by, batch-transaction sale_item,
--      price-history branch, idempotency user). ON DELETE SET NULL:
--      history rows survive, only the link is cleared.
--   2. Cascade history loss: inventory_batches (product/branch) and
--      opening_balances (branch) become RESTRICT, so deleting a
--      product/branch can no longer silently erase stock layers or
--      opening balances. Branch/product delete guards already block
--      these cases in the API; this is the database backstop.
--      branch_stocks and product_price_history keep CASCADE on
--      purpose: product delete removes branch_stocks explicitly,
--      and every product has an initial price-history row, so
--      RESTRICT there would make every product undeletable.
--   3. Conservative CHECK constraints the application already
--      enforces (positive quantities/amounts, non-negative prices,
--      returned <= sold, branch status/is_main values).
--   4. Uniqueness the application assumed but the DB did not
--      enforce: subcategory name per category, exactly one main
--      branch (generated marker), one OPEN shift per cashier
--      (generated marker).
--   5. No silent branch defaults: branch_id DEFAULT 1 removed
--      (every writer sets branch explicitly; a forgotten branch
--      must fail/be NULL, never silently become branch 1).
--   6. Indexes for branch sales analytics and login IP throttling.
--
-- Existing-data safety: nothing is deleted or rewritten. If legacy
-- rows violate a new FK/CHECK/UNIQUE, that statement FAILS LOUDLY
-- and the migration stops (later statements do not run); fix the
-- named rows and rerun -- applied statements are skipped. Unlike
-- migration 017's mobile index, nothing here is silently skipped.
-- Pre-flight checks for the uniqueness rules:
--   SELECT is_main, COUNT(*) FROM branches WHERE is_main = 1;
--   SELECT cashier_id, COUNT(*) c FROM cash_drawer_shifts
--     WHERE status = 'OPEN' GROUP BY cashier_id HAVING c > 1;
--   SELECT category_id, name, COUNT(*) c FROM subcategories
--     GROUP BY category_id, name HAVING c > 1;

-- 1. Missing foreign keys
ALTER TABLE `customer_payments` ADD CONSTRAINT `fk_cust_payments_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`id`) ON DELETE SET NULL;
ALTER TABLE `supplier_payments` ADD CONSTRAINT `fk_sup_payments_purchase` FOREIGN KEY (`purchase_id`) REFERENCES `purchases` (`id`) ON DELETE SET NULL;
ALTER TABLE `sale_delivery_logs` ADD CONSTRAINT `fk_del_recorded_by` FOREIGN KEY (`recorded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;
ALTER TABLE `inventory_batch_transactions` ADD CONSTRAINT `fk_batch_tx_sale_item` FOREIGN KEY (`sale_item_id`) REFERENCES `sale_items` (`id`) ON DELETE SET NULL;
ALTER TABLE `product_price_history` ADD CONSTRAINT `fk_price_hist_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE SET NULL;
ALTER TABLE `idempotency_records` ADD CONSTRAINT `fk_idempotency_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL;

-- 2. Cascade -> RESTRICT for stock layers and opening balances
ALTER TABLE `inventory_batches` DROP FOREIGN KEY `fk_batches_product`;
ALTER TABLE `inventory_batches` ADD CONSTRAINT `fk_batches_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`);
ALTER TABLE `inventory_batches` DROP FOREIGN KEY `fk_batches_branch`;
ALTER TABLE `inventory_batches` ADD CONSTRAINT `fk_batches_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`);
ALTER TABLE `opening_balances` DROP FOREIGN KEY `fk_opening_branch`;
ALTER TABLE `opening_balances` ADD CONSTRAINT `fk_opening_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`);

-- 3. CHECK constraints
ALTER TABLE `branches` ADD CONSTRAINT `chk_branches_status` CHECK (`status` IN ('ACTIVE', 'INACTIVE'));
ALTER TABLE `branches` ADD CONSTRAINT `chk_branches_is_main` CHECK (`is_main` IN (0, 1));
ALTER TABLE `products` ADD CONSTRAINT `chk_products_prices` CHECK (`purchase_price` >= 0 AND `selling_price` >= 0 AND `wholesale_price` >= 0 AND `weighted_avg_cost` >= 0 AND `minimum_stock` >= 0);
ALTER TABLE `sale_items` ADD CONSTRAINT `chk_sale_items_qty` CHECK (`quantity` > 0 AND `unit_price` >= 0 AND `discount` >= 0 AND `returned_quantity` >= 0 AND `returned_quantity` <= `quantity`);
ALTER TABLE `purchase_items` ADD CONSTRAINT `chk_purchase_items_qty` CHECK (`quantity` > 0 AND `unit_cost` >= 0);
ALTER TABLE `quotation_items` ADD CONSTRAINT `chk_quotation_items_qty` CHECK (`quantity` > 0 AND `unit_price` >= 0);
ALTER TABLE `stock_transfer_items` ADD CONSTRAINT `chk_transfer_items_qty` CHECK (`quantity` > 0);
ALTER TABLE `customer_payments` ADD CONSTRAINT `chk_cust_payments_amount` CHECK (`amount` > 0);
ALTER TABLE `supplier_payments` ADD CONSTRAINT `chk_sup_payments_amount` CHECK (`amount` > 0);
ALTER TABLE `expenses` ADD CONSTRAINT `chk_expenses_amount` CHECK (`amount` > 0);
ALTER TABLE `drawer_expenses` ADD CONSTRAINT `chk_drawer_expenses_amount` CHECK (`amount` > 0);
ALTER TABLE `inventory_batches` ADD CONSTRAINT `chk_batches_quantities` CHECK (`initial_quantity` >= 0 AND `remaining_quantity` >= 0 AND `unit_cost` >= 0);
ALTER TABLE `cash_drawer_shifts` ADD CONSTRAINT `chk_shifts_opening` CHECK (`opening_balance` >= 0);
ALTER TABLE `customers` ADD CONSTRAINT `chk_customers_credit_limit` CHECK (`credit_limit` >= 0);
ALTER TABLE `zakat_records` ADD CONSTRAINT `chk_zakat_rate` CHECK (`zakat_rate` >= 0 AND `zakat_rate` <= 100);

-- 4. Uniqueness
ALTER TABLE `subcategories` ADD UNIQUE INDEX `uq_subcategories_category_name` (`category_id`, `name`);
ALTER TABLE `branches` ADD COLUMN `main_marker` TINYINT GENERATED ALWAYS AS (IF(`is_main` = 1, 1, NULL)) STORED;
ALTER TABLE `branches` ADD UNIQUE INDEX `uq_branches_one_main` (`main_marker`);
ALTER TABLE `cash_drawer_shifts` ADD COLUMN `open_cashier_id` INT GENERATED ALWAYS AS (IF(`status` = 'OPEN', `cashier_id`, NULL)) STORED;
ALTER TABLE `cash_drawer_shifts` ADD UNIQUE INDEX `uq_shifts_one_open_per_cashier` (`open_cashier_id`);

-- 5. Remove silent branch defaults
ALTER TABLE `users` MODIFY COLUMN `branch_id` INT NULL DEFAULT NULL;
ALTER TABLE `user_sessions` MODIFY COLUMN `branch_id` INT NULL DEFAULT NULL;
ALTER TABLE `sales` MODIFY COLUMN `branch_id` INT NULL DEFAULT NULL;
ALTER TABLE `inventory_transactions` MODIFY COLUMN `branch_id` INT NULL DEFAULT NULL;
ALTER TABLE `inventory_batches` MODIFY COLUMN `branch_id` INT NOT NULL;

-- 6. Indexes
ALTER TABLE `sales` ADD INDEX `idx_sales_branch_date` (`branch_id`, `sale_date`);
ALTER TABLE `login_attempts` ADD INDEX `idx_login_attempts_ip_time` (`ip_address`, `attempted_at`);
