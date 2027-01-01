-- ============================================================================
-- Hardware Store POS & ERP - Production Database Schema for MySQL 8+
-- Engineered for High-Concurrency, Transactional Financial Integrity & UTF8MB4
-- ============================================================================

-- ============================================================================
-- WARNING - FRESH INSTALL ONLY (DB-01): this file DROPS and recreates every
-- business table below. It is NOT an update and NOT a restore. Import it
-- exactly once, into a brand-new EMPTY database, then import seed.sql.
-- To update a live database use the migrations (migrate_schema.php); to
-- recover data restore a backup. Never import with mysql --force and never
-- use phpMyAdmin options that skip/continue past errors: the guard below
-- must be able to stop the import.
--
-- FRESH-INSTALL GUARD: before the first DROP, the statements below check
-- whether any table this file would drop already contains rows. If data is
-- found (or no database is selected) the import ABORTS with an error naming
-- ABORT_existing_data_found... and nothing is dropped.
-- A fresh empty database imports normally; so does a schema-only database
-- whose tables are all still empty (e.g. retrying a failed first import
-- before seed.sql ran). The schema_migrations bookkeeping tables are not
-- checked and never dropped: this file records migrations 001-052 there.
-- If the guard aborts on a database you truly mean to wipe: take a backup
-- first, then drop and recreate the whole database yourself and re-import
-- into the empty database. Do not edit out the guard to force it through.
-- ============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

-- Guard step 1: build one "SELECT 1 FROM <table> LIMIT 1" per guarded
-- table that actually exists in the selected database.
SET SESSION group_concat_max_len = 1048576;
SET @pos_guard_tables_sql = NULL;
SELECT GROUP_CONCAT(CONCAT('(SELECT 1 FROM `', TABLE_NAME, '` LIMIT 1)') SEPARATOR ' UNION ALL ')
  INTO @pos_guard_tables_sql
  FROM information_schema.TABLES
 WHERE TABLE_SCHEMA = DATABASE()
   AND TABLE_TYPE = 'BASE TABLE'
   AND TABLE_NAME IN (
     'roles', 'branches', 'users', 'user_sessions',
     'categories', 'subcategories', 'suppliers', 'products',
     'branch_stocks', 'stock_transfers', 'stock_transfer_items', 'stock_transfer_batch_layers', 'cash_drawer_shifts',
     'drawer_expenses', 'customers', 'customer_payments', 'purchases',
     'purchase_items', 'supplier_payments', 'sales', 'sale_items',
     'sale_delivery_logs', 'sales_returns', 'sales_return_items', 'inventory_transactions',
     'inventory_batches', 'inventory_batch_transactions', 'product_price_history', 'expenses',
     'quotations', 'quotation_items', 'zakat_records', 'settings',
     'audit_logs', 'customer_opening_receivables', 'customer_payment_allocations', 'supplier_opening_payables',
     'purchase_returns', 'purchase_return_items', 'supplier_payment_allocations', 'login_attempts',
     'opening_balances', 'idempotency_records', 'sale_loading_fee_adjustments', 'paint_card_returns',
     'paint_card_claim_settlements', 'hawala_payments', 'hawala_client_funds', 'hawala_orders',
     'hawala_order_receivers', 'hawala_form_links', 'hawala_requests', 'hawala_request_receivers', 'loading_fee_payments', 'general_loans', 'general_loan_repayments', 'riyal_transactions', 'rate_limit_buckets', 'passkey_credentials', 'passkey_challenges', 'hawala_receiver_unpay_events'
   );

-- Guard step 2: count how many guarded tables hold at least one row.
DROP TEMPORARY TABLE IF EXISTS `pos_fresh_install_guard`;
CREATE TEMPORARY TABLE `pos_fresh_install_guard` (`existing_tables_with_rows` INT NOT NULL);
SET @pos_guard_check_sql = IF(@pos_guard_tables_sql IS NULL,
  'INSERT INTO `pos_fresh_install_guard` VALUES (0)',
  CONCAT('INSERT INTO `pos_fresh_install_guard` SELECT COUNT(*) FROM (', @pos_guard_tables_sql, ') AS pos_guard_existing'));
PREPARE pos_guard_check_stmt FROM @pos_guard_check_sql;
EXECUTE pos_guard_check_stmt;
DEALLOCATE PREPARE pos_guard_check_stmt;
SELECT `existing_tables_with_rows` INTO @pos_guard_existing_tables FROM `pos_fresh_install_guard`;
DROP TEMPORARY TABLE `pos_fresh_install_guard`;

-- Guard step 3: abort before any DROP when existing data was found. The
-- deliberately missing table name is the error message every importer
-- (phpMyAdmin, mysql CLI, PDO) shows; on a fresh database this is a no-op.
SET @pos_guard_abort_sql = IF(DATABASE() IS NULL OR @pos_guard_existing_tables > 0,
  'SELECT * FROM `ABORT_existing_data_found_do_not_reimport_database_sql`',
  'SELECT 1 AS pos_fresh_install_guard_ok');
PREPARE pos_guard_abort_stmt FROM @pos_guard_abort_sql;
EXECUTE pos_guard_abort_stmt;
DEALLOCATE PREPARE pos_guard_abort_stmt;

SET FOREIGN_KEY_CHECKS = 0;
SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';

-- 1. ROLES
DROP TABLE IF EXISTS `roles`;
CREATE TABLE `roles` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `name` VARCHAR(50) NOT NULL UNIQUE,
  `description` VARCHAR(255) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. BRANCHES (Multi-location POS)
DROP TABLE IF EXISTS `branches`;
CREATE TABLE `branches` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `name` VARCHAR(150) NOT NULL UNIQUE,
  `code` VARCHAR(50) NOT NULL UNIQUE,
  `address` TEXT DEFAULT NULL,
  `phone` VARCHAR(50) DEFAULT NULL,
  `manager_name` VARCHAR(100) DEFAULT NULL,
  `is_main` TINYINT(1) NOT NULL DEFAULT 0,
  -- Migration 023: exactly one main branch, DB-enforced.
  `main_marker` TINYINT GENERATED ALWAYS AS (IF(`is_main` = 1, 1, NULL)) STORED,
  `status` VARCHAR(20) NOT NULL DEFAULT 'ACTIVE',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_branches_code` (`code`),
  INDEX `idx_branches_status` (`status`),
  UNIQUE INDEX `uq_branches_one_main` (`main_marker`),
  CONSTRAINT `chk_branches_status` CHECK (`status` IN ('ACTIVE', 'INACTIVE')),
  CONSTRAINT `chk_branches_is_main` CHECK (`is_main` IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. USERS
DROP TABLE IF EXISTS `users`;
CREATE TABLE `users` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `name` VARCHAR(100) NOT NULL,
  `username` VARCHAR(50) NOT NULL UNIQUE,
  `email` VARCHAR(100) NOT NULL UNIQUE,
  `password_hash` VARCHAR(255) NOT NULL,
  `role_id` INT NOT NULL,
  `branch_id` INT NULL DEFAULT NULL,
  `status` ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_users_role` (`role_id`),
  INDEX `idx_users_branch` (`branch_id`),
  INDEX `idx_users_status` (`status`),
  CONSTRAINT `fk_users_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`),
  CONSTRAINT `fk_users_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. USER SESSIONS & TOKENS (Database-Backed Persistent Authentication)
DROP TABLE IF EXISTS `user_sessions`;
CREATE TABLE `user_sessions` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `token` VARCHAR(128) NOT NULL UNIQUE,
  `user_id` INT NOT NULL,
  `branch_id` INT NULL DEFAULT NULL,
  `ip_address` VARCHAR(45) DEFAULT NULL,
  `user_agent` TEXT DEFAULT NULL,
  `expires_at` DATETIME NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_sessions_token` (`token`),
  INDEX `idx_sessions_user` (`user_id`),
  INDEX `idx_sessions_expires` (`expires_at`),
  CONSTRAINT `fk_sessions_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sessions_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4b. ADMIN PASSKEY (FINGERPRINT) CREDENTIALS & CHALLENGES (migration 048)
-- ADMIN-only WebAuthn login; cashiers can never register/use one.
DROP TABLE IF EXISTS `passkey_challenges`;
DROP TABLE IF EXISTS `passkey_credentials`;
CREATE TABLE `passkey_credentials` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT NOT NULL,
  `credential_id` VARCHAR(512) NOT NULL,
  `public_key_pem` TEXT NOT NULL,
  `sign_count` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `device_name` VARCHAR(100) NOT NULL DEFAULT 'This device',
  `transports` VARCHAR(100) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_used_at` DATETIME DEFAULT NULL,
  UNIQUE INDEX `uq_passkey_credential` (`credential_id`),
  INDEX `idx_passkey_user` (`user_id`),
  CONSTRAINT `fk_passkey_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `passkey_challenges` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `challenge_hash` CHAR(64) NOT NULL,
  `purpose` ENUM('register','login') NOT NULL,
  `user_id` INT DEFAULT NULL,
  `expires_at` DATETIME NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE INDEX `uq_passkey_challenge` (`challenge_hash`),
  INDEX `idx_passkey_challenge_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- B-03 credential-revoke guard: a password reset/change, role
-- change (demotion or promotion) or status change (deactivate or
-- reactivate) deletes the user's passkey credentials/challenges
-- at the database level, whichever code path made the update, so
-- a fingerprint registered before it can never be resurrected.
-- The password condition requires the OLD hash to already be at
-- the current bcrypt cost ($2y$12$): a cost-upgrade rehash of the
-- same password at login (old cost < 12) is not a password
-- change and must not wipe devices. Role/status changes also
-- delete sessions here; password changes revoke sessions in the
-- controllers (all on admin reset, other sessions on self
-- change, so the just-proven current session is not killed).
-- Existing databases get these triggers via migration 051; the
-- controllers also purge on admin reset/role/status change,
-- self change / proven login /
-- passkey login as defence in depth.
DROP TRIGGER IF EXISTS `trg_users_passkey_revoke`;
CREATE TRIGGER `trg_users_passkey_revoke`
AFTER UPDATE ON `users`
FOR EACH ROW
DELETE FROM `passkey_credentials`
 WHERE `user_id` = OLD.`id`
   AND ((OLD.`password_hash` <> NEW.`password_hash` AND OLD.`password_hash` LIKE '$2y$12$%')
        OR OLD.`role_id` <> NEW.`role_id`
        OR OLD.`status` <> NEW.`status`);

DROP TRIGGER IF EXISTS `trg_users_passkey_challenge_revoke`;
CREATE TRIGGER `trg_users_passkey_challenge_revoke`
AFTER UPDATE ON `users`
FOR EACH ROW
DELETE FROM `passkey_challenges`
 WHERE `user_id` = OLD.`id`
   AND ((OLD.`password_hash` <> NEW.`password_hash` AND OLD.`password_hash` LIKE '$2y$12$%')
        OR OLD.`role_id` <> NEW.`role_id`
        OR OLD.`status` <> NEW.`status`);

DROP TRIGGER IF EXISTS `trg_users_session_revoke`;
CREATE TRIGGER `trg_users_session_revoke`
AFTER UPDATE ON `users`
FOR EACH ROW
DELETE FROM `user_sessions`
 WHERE `user_id` = OLD.`id`
   AND (OLD.`role_id` <> NEW.`role_id` OR OLD.`status` <> NEW.`status`);

-- 5. CATEGORIES
DROP TABLE IF EXISTS `categories`;
CREATE TABLE `categories` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `name` VARCHAR(100) NOT NULL UNIQUE,
  `code` VARCHAR(50) NOT NULL UNIQUE,
  `description` TEXT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_categories_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. SUBCATEGORIES
DROP TABLE IF EXISTS `subcategories`;
CREATE TABLE `subcategories` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `category_id` INT NOT NULL,
  `name` VARCHAR(100) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_subcategories_category` (`category_id`),
  UNIQUE INDEX `uq_subcategories_category_name` (`category_id`, `name`),
  CONSTRAINT `fk_subcategories_category` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. SUPPLIERS
DROP TABLE IF EXISTS `suppliers`;
CREATE TABLE `suppliers` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `name` VARCHAR(150) NOT NULL,
  `company` VARCHAR(150) NOT NULL,
  `phone` VARCHAR(50) NOT NULL,
  `email` VARCHAR(100) DEFAULT NULL,
  `address` TEXT DEFAULT NULL,
  `total_purchases` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `paid_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `payable_balance` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `status` VARCHAR(20) NOT NULL DEFAULT 'ACTIVE',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_suppliers_company` (`company`),
  INDEX `idx_suppliers_phone` (`phone`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. PRODUCTS
DROP TABLE IF EXISTS `products`;
CREATE TABLE `products` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `sku` VARCHAR(100) NOT NULL UNIQUE,
  `barcode` VARCHAR(100) DEFAULT NULL UNIQUE,
  `name` VARCHAR(255) NOT NULL,
  `category_id` INT NOT NULL,
  `subcategory_id` INT DEFAULT NULL,
  `brand` VARCHAR(100) DEFAULT NULL,
  `variant_group` VARCHAR(255) DEFAULT NULL,
  `color_name` VARCHAR(100) DEFAULT NULL,
  `color_code` VARCHAR(50) DEFAULT NULL,
  `packing` VARCHAR(50) DEFAULT NULL,
  `description` TEXT DEFAULT NULL,
  `unit` VARCHAR(30) NOT NULL DEFAULT 'Piece',
  `purchase_price` DECIMAL(14,4) NOT NULL DEFAULT 0.0000,
  `previous_cost` DECIMAL(14,4) NOT NULL DEFAULT 0.00,
  `cost_change_percent` DECIMAL(8,2) NOT NULL DEFAULT 0.00,
  `selling_price` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `wholesale_price` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `pricing_mode` ENUM('FIXED', 'MARKUP', 'MARGIN') NOT NULL DEFAULT 'FIXED',
  `markup_percentage` DECIMAL(8,2) NOT NULL DEFAULT 0.00,
  `margin_percentage` DECIMAL(8,2) NOT NULL DEFAULT 0.00,
  `auto_price_update` TINYINT(1) NOT NULL DEFAULT 0,
  `last_cost_update` DATETIME DEFAULT NULL,
  `weighted_avg_cost` DECIMAL(14,4) NOT NULL DEFAULT 0.0000,
  `current_stock` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `minimum_stock` DECIMAL(12,2) NOT NULL DEFAULT 5.00,
  `supplier_id` INT DEFAULT NULL,
  `image_url` TEXT DEFAULT NULL,
  `show_on_storefront` TINYINT(1) NOT NULL DEFAULT 1,
  `status` ENUM('active', 'inactive', 'discontinued') NOT NULL DEFAULT 'active',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_products_sku` (`sku`),
  INDEX `idx_products_barcode` (`barcode`),
  INDEX `idx_products_name` (`name`),
  INDEX `idx_products_category` (`category_id`),
  INDEX `idx_products_supplier` (`supplier_id`),
  INDEX `idx_products_status` (`status`),
  INDEX `idx_products_variant_group` (`variant_group`),
  INDEX `idx_products_color_code` (`color_code`),
  CONSTRAINT `fk_products_category` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`),
  CONSTRAINT `fk_products_subcategory` FOREIGN KEY (`subcategory_id`) REFERENCES `subcategories` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_products_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_products_prices` CHECK (`purchase_price` >= 0 AND `selling_price` >= 0 AND `wholesale_price` >= 0 AND `weighted_avg_cost` >= 0 AND `minimum_stock` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. BRANCH STOCKS (Location-specific stock matrix)
DROP TABLE IF EXISTS `branch_stocks`;
CREATE TABLE `branch_stocks` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `branch_id` INT NOT NULL,
  `product_id` INT NOT NULL,
  `current_stock` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `minimum_stock` DECIMAL(12,2) NOT NULL DEFAULT 5.00,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `uq_branch_product` (`branch_id`, `product_id`),
  INDEX `idx_branch_stocks_branch` (`branch_id`),
  INDEX `idx_branch_stocks_product` (`product_id`),
  CONSTRAINT `fk_branch_stocks_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_branch_stocks_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. STOCK TRANSFERS
DROP TABLE IF EXISTS `stock_transfers`;
CREATE TABLE `stock_transfers` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `transfer_number` VARCHAR(100) NOT NULL UNIQUE,
  `from_branch_id` INT NOT NULL,
  `to_branch_id` INT NOT NULL,
  `transfer_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `status` ENUM('COMPLETED', 'PENDING', 'CANCELLED', 'REVERSED') NOT NULL DEFAULT 'COMPLETED',
  -- Migration 041: transfer reversal. A reversal row points at the
  -- original via reversal_of_id (UNIQUE: one reversal per transfer);
  -- the original is marked REVERSED with reversed_at/reversed_by.
  `reversal_of_id` INT DEFAULT NULL,
  `reversed_at` DATETIME DEFAULT NULL,
  `reversed_by` INT DEFAULT NULL,
  `notes` TEXT DEFAULT NULL,
  `created_by` INT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_transfers_from` (`from_branch_id`),
  INDEX `idx_transfers_to` (`to_branch_id`),
  UNIQUE INDEX `uq_transfers_reversal_of` (`reversal_of_id`),
  INDEX `idx_transfers_reversed_by` (`reversed_by`),
  CONSTRAINT `fk_transfers_from` FOREIGN KEY (`from_branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_transfers_to` FOREIGN KEY (`to_branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_transfers_reversal_of` FOREIGN KEY (`reversal_of_id`) REFERENCES `stock_transfers` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_transfers_reversed_by` FOREIGN KEY (`reversed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_transfers_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11. STOCK TRANSFER ITEMS
DROP TABLE IF EXISTS `stock_transfer_items`;
CREATE TABLE `stock_transfer_items` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `transfer_id` INT NOT NULL,
  `product_id` INT NOT NULL,
  `quantity` DECIMAL(12,2) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_transfer_items_transfer` (`transfer_id`),
  INDEX `idx_transfer_items_product` (`product_id`),
  CONSTRAINT `fk_transfer_items_transfer` FOREIGN KEY (`transfer_id`) REFERENCES `stock_transfers` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_transfer_items_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
  CONSTRAINT `chk_transfer_items_qty` CHECK (`quantity` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12. CASH DRAWER SHIFTS
DROP TABLE IF EXISTS `cash_drawer_shifts`;
CREATE TABLE `cash_drawer_shifts` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `shift_code` VARCHAR(100) NOT NULL UNIQUE,
  `branch_id` INT NOT NULL,
  `cashier_id` INT NOT NULL,
  `cashier_name` VARCHAR(100) NOT NULL,
  `opened_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `closed_at` DATETIME DEFAULT NULL,
  `status` ENUM('OPEN', 'CLOSED') NOT NULL DEFAULT 'OPEN',
  -- Migration 023: one OPEN shift per cashier, DB-enforced.
  `open_cashier_id` INT GENERATED ALWAYS AS (IF(`status` = 'OPEN', `cashier_id`, NULL)) STORED,
  `opening_balance` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `opening_notes` TEXT DEFAULT NULL,
  `cash_sales_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `other_sales_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `total_sales_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `cash_refunds_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `drawer_expenses_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `expected_closing_cash` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `actual_closing_cash` DECIMAL(14,2) DEFAULT NULL,
  `cash_difference` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `closing_notes` TEXT DEFAULT NULL,
  -- Migration 052: full DrawerCashHelper metrics JSON stored at
  -- close; closed-shift detail reads it verbatim so the Z slip
  -- always foots to the stored expected cash. NULL while open
  -- (and on legacy closed shifts, flagged incomplete by code).
  `z_metrics_snapshot` JSON DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_shifts_branch` (`branch_id`),
  INDEX `idx_shifts_cashier` (`cashier_id`),
  INDEX `idx_shifts_status` (`status`),
  CONSTRAINT `fk_shifts_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  UNIQUE INDEX `uq_shifts_one_open_per_cashier` (`open_cashier_id`),
  CONSTRAINT `fk_shifts_cashier` FOREIGN KEY (`cashier_id`) REFERENCES `users` (`id`),
  CONSTRAINT `chk_shifts_opening` CHECK (`opening_balance` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 13. DRAWER EXPENSES (Petty cash out of register)
DROP TABLE IF EXISTS `drawer_expenses`;
CREATE TABLE `drawer_expenses` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `shift_id` INT NOT NULL,
  `branch_id` INT NOT NULL,
  `cashier_id` INT NOT NULL,
  `cashier_name` VARCHAR(100) NOT NULL,
  `category` VARCHAR(100) NOT NULL,
  `amount` DECIMAL(14,2) NOT NULL,
  `note` TEXT NOT NULL,
  `paid_to` VARCHAR(150) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_drawer_expenses_shift` (`shift_id`),
  INDEX `idx_drawer_expenses_branch` (`branch_id`),
  CONSTRAINT `fk_drawer_exp_shift` FOREIGN KEY (`shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_drawer_exp_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_drawer_exp_cashier` FOREIGN KEY (`cashier_id`) REFERENCES `users` (`id`),
  CONSTRAINT `chk_drawer_expenses_amount` CHECK (`amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 14. CUSTOMERS (Khata Ledger Accounts)
DROP TABLE IF EXISTS `customers`;
CREATE TABLE `customers` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `name` VARCHAR(150) NOT NULL,
  `phone` VARCHAR(50) DEFAULT NULL,
  `email` VARCHAR(100) DEFAULT NULL,
  `address` TEXT DEFAULT NULL,
  `credit_limit` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `total_purchases` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `total_paid` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `outstanding_balance` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `is_walk_in` TINYINT(1) NOT NULL DEFAULT 0,
  -- Migration 017: canonical 03xxxxxxxxx mobile (NULL for walk-in,
  -- empty and non-mobile numbers), unique-enforced below.
  -- Defined after is_walk_in, which its expression references.
  `phone_canonical` VARCHAR(11) GENERATED ALWAYS AS (
    CASE
      WHEN `is_walk_in` = 1 THEN NULL
      WHEN LENGTH(TRIM(LEADING '+' FROM REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`phone`, ''), ' ', ''), '-', ''), '.', ''), '(', ''), ')', ''))) = 11
       AND LEFT(TRIM(LEADING '+' FROM REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`phone`, ''), ' ', ''), '-', ''), '.', ''), '(', ''), ')', '')), 2) = '03'
        THEN TRIM(LEADING '+' FROM REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`phone`, ''), ' ', ''), '-', ''), '.', ''), '(', ''), ')', ''))
      WHEN LENGTH(TRIM(LEADING '+' FROM REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`phone`, ''), ' ', ''), '-', ''), '.', ''), '(', ''), ')', ''))) = 12
       AND LEFT(TRIM(LEADING '+' FROM REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`phone`, ''), ' ', ''), '-', ''), '.', ''), '(', ''), ')', '')), 3) = '923'
        THEN CONCAT('0', SUBSTRING(TRIM(LEADING '+' FROM REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`phone`, ''), ' ', ''), '-', ''), '.', ''), '(', ''), ')', '')), 3))
      WHEN LENGTH(TRIM(LEADING '+' FROM REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`phone`, ''), ' ', ''), '-', ''), '.', ''), '(', ''), ')', ''))) = 14
       AND LEFT(TRIM(LEADING '+' FROM REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`phone`, ''), ' ', ''), '-', ''), '.', ''), '(', ''), ')', '')), 5) = '00923'
        THEN CONCAT('0', SUBSTRING(TRIM(LEADING '+' FROM REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`phone`, ''), ' ', ''), '-', ''), '.', ''), '(', ''), ')', '')), 5))
      WHEN LENGTH(TRIM(LEADING '+' FROM REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`phone`, ''), ' ', ''), '-', ''), '.', ''), '(', ''), ')', ''))) = 10
       AND LEFT(TRIM(LEADING '+' FROM REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`phone`, ''), ' ', ''), '-', ''), '.', ''), '(', ''), ')', '')), 1) = '3'
        THEN CONCAT('0', TRIM(LEADING '+' FROM REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`phone`, ''), ' ', ''), '-', ''), '.', ''), '(', ''), ')', '')))
      ELSE NULL
    END
  ) STORED,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_customers_name` (`name`),
  INDEX `idx_customers_phone` (`phone`),
  UNIQUE KEY `uq_customers_phone_canonical` (`phone_canonical`),
  INDEX `idx_customers_balance` (`outstanding_balance`),
  CONSTRAINT `chk_customers_credit_limit` CHECK (`credit_limit` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 15. CUSTOMER PAYMENTS
DROP TABLE IF EXISTS `customer_payments`;
CREATE TABLE `customer_payments` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `customer_id` INT NOT NULL,
  `branch_id` INT NULL,
  `shift_id` INT NULL,
  `sale_id` INT DEFAULT NULL,
  `amount` DECIMAL(14,2) NOT NULL,
  `payment_method` VARCHAR(50) NOT NULL,
  `status` ENUM('COMPLETED', 'REVERSED') NOT NULL DEFAULT 'COMPLETED',
  `payment_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `reference_no` VARCHAR(100) DEFAULT NULL,
  `notes` TEXT DEFAULT NULL,
  `received_by` INT DEFAULT NULL,
  `idempotency_key` VARCHAR(128) NULL,
  `idempotency_request_hash` CHAR(64) NULL,
  `reversed_at` DATETIME NULL,
  `reversal_reason` VARCHAR(255) NULL,
  `reversed_by` INT NULL,
  `reversal_shift_id` INT NULL,
  UNIQUE KEY `uq_cust_payments_idempotency` (`idempotency_key`),
  INDEX `idx_cust_payments_customer` (`customer_id`),
  INDEX `idx_cust_payments_sale` (`sale_id`),
  INDEX `idx_cust_payments_branch_date` (`branch_id`, `payment_date`, `id`),
  INDEX `idx_cust_payments_shift` (`shift_id`),
  INDEX `idx_cust_payments_reversal_shift` (`reversal_shift_id`),
  INDEX `idx_cust_payments_status` (`status`),
  CONSTRAINT `fk_cust_payments_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`),
  CONSTRAINT `fk_cust_payments_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_cust_payments_shift` FOREIGN KEY (`shift_id`) REFERENCES `cash_drawer_shifts` (`id`),
  CONSTRAINT `fk_cust_payments_reversed_by` FOREIGN KEY (`reversed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_cust_payments_reversal_shift` FOREIGN KEY (`reversal_shift_id`) REFERENCES `cash_drawer_shifts` (`id`),
  CONSTRAINT `fk_cust_payments_user` FOREIGN KEY (`received_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_cust_payments_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_cust_payments_amount` CHECK (`amount` > 0),
  CONSTRAINT `chk_cust_payments_idempotency_hash` CHECK (`idempotency_request_hash` IS NULL OR CHAR_LENGTH(`idempotency_request_hash`) = 64),
  CONSTRAINT `chk_cust_payments_reversal` CHECK (
    (`status` = 'COMPLETED' AND `reversed_at` IS NULL AND `reversal_reason` IS NULL)
    OR (`status` = 'REVERSED' AND `reversed_at` IS NOT NULL AND `reversal_reason` IS NOT NULL AND TRIM(`reversal_reason`) <> '')
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 16. PURCHASES (Stock Inwards)
DROP TABLE IF EXISTS `purchases`;
CREATE TABLE `purchases` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `purchase_number` VARCHAR(100) NOT NULL UNIQUE,
  `supplier_id` INT NOT NULL,
  `branch_id` INT NULL,
  `purchase_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `subtotal` DECIMAL(14,2) NOT NULL,
  `tax_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `discount_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `grand_total` DECIMAL(14,2) NOT NULL,
  `paid_amount` DECIMAL(14,2) NOT NULL,
  `due_amount` DECIMAL(14,2) NOT NULL,
  `returned_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `payment_status` ENUM('PAID', 'PARTIAL', 'DUE') NOT NULL,
  `notes` TEXT DEFAULT NULL,
  `created_by` INT DEFAULT NULL,
  `idempotency_key` VARCHAR(128) NULL,
  `idempotency_request_hash` CHAR(64) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE INDEX `uq_purchases_idempotency` (`idempotency_key`),
  INDEX `idx_purchases_supplier` (`supplier_id`),
  INDEX `idx_purchases_date` (`purchase_date`),
  INDEX `idx_purchases_branch_date` (`branch_id`, `purchase_date`, `id`),
  CONSTRAINT `fk_purchases_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`),
  CONSTRAINT `fk_purchases_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_purchases_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 17. PURCHASE ITEMS
DROP TABLE IF EXISTS `purchase_items`;
CREATE TABLE `purchase_items` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `purchase_id` INT NOT NULL,
  `product_id` INT NOT NULL,
  `quantity` DECIMAL(12,2) NOT NULL,
  `unit_cost` DECIMAL(14,4) NOT NULL,
  `line_total` DECIMAL(14,2) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_purchase_items_purchase` (`purchase_id`),
  INDEX `idx_purchase_items_product` (`product_id`),
  CONSTRAINT `fk_purchase_items_purchase` FOREIGN KEY (`purchase_id`) REFERENCES `purchases` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_purchase_items_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
  CONSTRAINT `chk_purchase_items_qty` CHECK (`quantity` > 0 AND `unit_cost` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 18. SUPPLIER PAYMENTS
DROP TABLE IF EXISTS `supplier_payments`;
CREATE TABLE `supplier_payments` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `supplier_id` INT NOT NULL,
  `branch_id` INT NULL,
  `shift_id` INT NULL,
  `purchase_id` INT DEFAULT NULL,
  `amount` DECIMAL(14,2) NOT NULL,
  `payment_method` VARCHAR(50) NOT NULL,
  `status` ENUM('COMPLETED', 'REVERSED') NOT NULL DEFAULT 'COMPLETED',
  `payment_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `reference_no` VARCHAR(100) DEFAULT NULL,
  `notes` TEXT DEFAULT NULL,
  `paid_by` INT DEFAULT NULL,
  `idempotency_key` VARCHAR(128) NULL,
  `idempotency_request_hash` CHAR(64) NULL,
  `reversed_at` DATETIME NULL,
  `reversal_reason` VARCHAR(255) NULL,
  `reversed_by` INT NULL,
  `reversal_shift_id` INT NULL,
  UNIQUE KEY `uq_sup_payments_idempotency` (`idempotency_key`),
  INDEX `idx_sup_payments_supplier` (`supplier_id`),
  INDEX `idx_sup_payments_purchase` (`purchase_id`),
  INDEX `idx_sup_payments_branch_date` (`branch_id`, `payment_date`, `id`),
  INDEX `idx_sup_payments_shift` (`shift_id`),
  INDEX `idx_sup_payments_reversal_shift` (`reversal_shift_id`),
  INDEX `idx_sup_payments_status` (`status`),
  CONSTRAINT `fk_sup_payments_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`),
  CONSTRAINT `fk_sup_payments_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_sup_payments_shift` FOREIGN KEY (`shift_id`) REFERENCES `cash_drawer_shifts` (`id`),
  CONSTRAINT `fk_sup_payments_reversed_by` FOREIGN KEY (`reversed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_sup_payments_reversal_shift` FOREIGN KEY (`reversal_shift_id`) REFERENCES `cash_drawer_shifts` (`id`),
  CONSTRAINT `fk_sup_payments_user` FOREIGN KEY (`paid_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_sup_payments_purchase` FOREIGN KEY (`purchase_id`) REFERENCES `purchases` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_sup_payments_amount` CHECK (`amount` > 0),
  CONSTRAINT `chk_sup_payments_idempotency_hash` CHECK (`idempotency_request_hash` IS NULL OR CHAR_LENGTH(`idempotency_request_hash`) = 64),
  CONSTRAINT `chk_sup_payments_reversal` CHECK (
    (`status` = 'COMPLETED' AND `reversed_at` IS NULL AND `reversal_reason` IS NULL)
    OR (`status` = 'REVERSED' AND `reversed_at` IS NOT NULL AND `reversal_reason` IS NOT NULL AND TRIM(`reversal_reason`) <> '')
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 19. SALES (Invoices)
DROP TABLE IF EXISTS `sales`;
CREATE TABLE `sales` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `invoice_number` VARCHAR(100) NOT NULL UNIQUE,
  `customer_id` INT NOT NULL,
  `sale_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `subtotal` DECIMAL(14,2) NOT NULL,
  `tax_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `discount_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `grand_total` DECIMAL(14,2) NOT NULL,
  `original_grand_total` DECIMAL(14,2) DEFAULT NULL,
  `net_total` DECIMAL(14,2) DEFAULT NULL,
  `returned_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `cogs_total` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `gross_profit` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `paid_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `tendered_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `change_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `due_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `payment_method` VARCHAR(50) NOT NULL,
  `payment_status` ENUM('PAID', 'PARTIAL', 'DUE') NOT NULL,
  `cashier_id` INT NOT NULL,
  `cashier_name` VARCHAR(100) DEFAULT NULL,
  `branch_id` INT NULL DEFAULT NULL,
  `shift_id` INT DEFAULT NULL,
  `delivery_status` VARCHAR(30) NOT NULL DEFAULT 'DELIVERED',
  `loading_fee` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  -- Sale void (migration 014): grand_total/paid_amount/cogs/gross_profit
  -- stay as the pre-void snapshot; status='VOID' excludes the sale from
  -- revenue/profit/due aggregations, due_amount/net_total are zeroed by
  -- the void, and void_* snapshots record the unwind (checkout refund,
  -- cash part of it, advance restored, due cancelled).
  `status` ENUM('COMPLETED', 'VOID') NOT NULL DEFAULT 'COMPLETED',
  `idempotency_key` VARCHAR(128) NULL,
  `idempotency_request_hash` CHAR(64) NULL,
  UNIQUE INDEX `uq_sales_idempotency` (`idempotency_key`),
  `voided_at` DATETIME NULL,
  `voided_by` INT NULL,
  `void_reason` VARCHAR(500) NULL,
  `void_shift_id` INT NULL,
  `void_checkout_refund` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `void_cash_refund` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `void_advance_restored` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `void_due_cancelled` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `void_refund_reference` VARCHAR(100) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_sales_invoice` (`invoice_number`),
  INDEX `idx_sales_void_status` (`status`),
  INDEX `idx_sales_customer` (`customer_id`),
  INDEX `idx_sales_cashier` (`cashier_id`),
  INDEX `idx_sales_branch` (`branch_id`),
  INDEX `idx_sales_branch_date` (`branch_id`, `sale_date`),
  INDEX `idx_sales_shift` (`shift_id`),
  INDEX `idx_sales_date` (`sale_date`),
  INDEX `idx_sales_status` (`payment_status`),
  CONSTRAINT `fk_sales_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`),
  CONSTRAINT `fk_sales_cashier` FOREIGN KEY (`cashier_id`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_sales_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_sales_shift` FOREIGN KEY (`shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_sales_voided_by` FOREIGN KEY (`voided_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_sales_void_shift` FOREIGN KEY (`void_shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_sales_void` CHECK (
    (`status` = 'COMPLETED' AND `voided_at` IS NULL AND `void_reason` IS NULL)
    OR (`status` = 'VOID' AND `voided_at` IS NOT NULL
        AND `void_reason` IS NOT NULL AND TRIM(`void_reason`) <> '')
  ),
  CONSTRAINT `chk_sales_void_amounts` CHECK (
    `void_checkout_refund` >= 0 AND `void_cash_refund` >= 0
    AND `void_cash_refund` <= `void_checkout_refund`
    AND `void_advance_restored` >= 0 AND `void_due_cancelled` >= 0
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 20. SALE ITEMS
DROP TABLE IF EXISTS `sale_items`;
CREATE TABLE `sale_items` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `sale_id` INT NOT NULL,
  `product_id` INT NOT NULL,
  `quantity` DECIMAL(12,2) NOT NULL,
  `unit_cost` DECIMAL(14,4) NOT NULL,
  `unit_price` DECIMAL(14,2) NOT NULL,
  `discount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `order_discount_allocated` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `line_total` DECIMAL(14,2) NOT NULL,
  `line_profit` DECIMAL(14,2) NOT NULL,
  `returned_quantity` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `remaining_quantity` DECIMAL(12,2) DEFAULT NULL,
  `delivered_quantity` DECIMAL(12,2) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_sale_items_sale` (`sale_id`),
  INDEX `idx_sale_items_product` (`product_id`),
  CONSTRAINT `fk_sale_items_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_sale_items_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
  CONSTRAINT `chk_sale_items_qty` CHECK (`quantity` > 0 AND `unit_price` >= 0 AND `discount` >= 0 AND `returned_quantity` >= 0 AND `returned_quantity` <= `quantity`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 21. SALE DELIVERY LOGS (Remaining pickup batches)
DROP TABLE IF EXISTS `sale_delivery_logs`;
CREATE TABLE `sale_delivery_logs` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `sale_id` INT NOT NULL,
  `sale_item_id` INT NOT NULL,
  `delivered_quantity` DECIMAL(12,2) NOT NULL,
  `total_delivered_after` DECIMAL(12,2) NOT NULL,
  `remaining_after` DECIMAL(12,2) NOT NULL,
  `notes` TEXT DEFAULT NULL,
  `recorded_by` INT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_delivery_sale` (`sale_id`),
  INDEX `idx_delivery_item` (`sale_item_id`),
  CONSTRAINT `fk_del_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_del_item` FOREIGN KEY (`sale_item_id`) REFERENCES `sale_items` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_del_recorded_by` FOREIGN KEY (`recorded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 22. SALES RETURNS
DROP TABLE IF EXISTS `sales_returns`;
CREATE TABLE `sales_returns` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `return_number` VARCHAR(100) NOT NULL UNIQUE,
  `sale_id` INT NOT NULL,
  `customer_id` INT NOT NULL,
  `branch_id` INT NULL,
  `shift_id` INT NULL,
  `total_refund_amount` DECIMAL(14,2) NOT NULL,
  `refund_type` ENUM('CASH_REFUND', 'LEDGER_ADJUSTMENT', 'MIXED', 'EXTERNAL_REFUND') NOT NULL,
  `cash_refund_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `external_refund_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `external_refund_reference` VARCHAR(100) NULL,
  `ledger_credit_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `excess_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `cogs_reversed_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `profit_reversed_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `reason` TEXT DEFAULT NULL,
  `processed_by` INT DEFAULT NULL,
  `idempotency_key` VARCHAR(128) NULL,
  `idempotency_request_hash` CHAR(64) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE INDEX `uq_sales_returns_idempotency` (`idempotency_key`),
  INDEX `idx_returns_sale` (`sale_id`),
  INDEX `idx_returns_customer` (`customer_id`),
  INDEX `idx_returns_branch` (`branch_id`),
  INDEX `idx_returns_shift` (`shift_id`),
  CONSTRAINT `fk_returns_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`id`),
  CONSTRAINT `fk_returns_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`),
  CONSTRAINT `fk_returns_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_returns_shift` FOREIGN KEY (`shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_returns_user` FOREIGN KEY (`processed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 23. SALES RETURN ITEMS
DROP TABLE IF EXISTS `sales_return_items`;
CREATE TABLE `sales_return_items` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `return_id` INT NOT NULL,
  `sale_item_id` INT NOT NULL,
  `product_id` INT NOT NULL,
  `returned_quantity` DECIMAL(12,2) NOT NULL,
  `unit_price` DECIMAL(14,2) NOT NULL,
  `refund_line_total` DECIMAL(14,2) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_ret_items_return` (`return_id`),
  INDEX `idx_ret_items_sale_item` (`sale_item_id`),
  INDEX `idx_ret_items_product` (`product_id`),
  CONSTRAINT `fk_ret_items_return` FOREIGN KEY (`return_id`) REFERENCES `sales_returns` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_ret_items_sale_item` FOREIGN KEY (`sale_item_id`) REFERENCES `sale_items` (`id`),
  CONSTRAINT `fk_ret_items_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 24. INVENTORY TRANSACTIONS (Stock Audit Ledger)
DROP TABLE IF EXISTS `inventory_transactions`;
CREATE TABLE `inventory_transactions` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `product_id` INT NOT NULL,
  `transaction_type` ENUM('PURCHASE', 'SALE', 'PURCHASE_RETURN', 'SALE_RETURN', 'SALE_VOID', 'ADJUSTMENT_IN', 'ADJUSTMENT_OUT') NOT NULL,
  `reference_type` VARCHAR(50) NOT NULL,
  `reference_id` INT DEFAULT NULL,
  `quantity` DECIMAL(12,2) NOT NULL,
  `unit_cost` DECIMAL(14,4) NOT NULL DEFAULT 0.0000,
  `stock_before` DECIMAL(12,2) NOT NULL,
  `stock_after` DECIMAL(12,2) NOT NULL,
  `notes` TEXT DEFAULT NULL,
  `created_by` INT DEFAULT NULL,
  `branch_id` INT NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_inv_tx_product` (`product_id`),
  INDEX `idx_inv_tx_type` (`transaction_type`),
  INDEX `idx_inv_tx_branch` (`branch_id`),
  INDEX `idx_inv_tx_date` (`created_at`),
  CONSTRAINT `fk_inv_tx_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
  CONSTRAINT `fk_inv_tx_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_inv_tx_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 25. INVENTORY BATCHES (Granular Cost Layers for FIFO & AVCO Costing)
DROP TABLE IF EXISTS `inventory_batches`;
CREATE TABLE `inventory_batches` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `product_id` INT NOT NULL,
  `branch_id` INT NOT NULL,
  `supplier_id` INT DEFAULT NULL,
  `purchase_id` INT DEFAULT NULL,
  `purchase_item_id` INT DEFAULT NULL,
  `batch_number` VARCHAR(100) NOT NULL,
  `unit_cost` DECIMAL(14,4) NOT NULL DEFAULT 0.0000,
  `retail_selling_price` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `wholesale_selling_price` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `initial_quantity` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `remaining_quantity` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `received_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `notes` TEXT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_batch_product_branch_rem` (`product_id`, `branch_id`, `remaining_quantity`),
  INDEX `idx_batch_purchase` (`purchase_id`),
  INDEX `idx_batch_purchase_item` (`purchase_item_id`),
  INDEX `idx_batch_number` (`batch_number`),
  CONSTRAINT `fk_batches_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
  CONSTRAINT `fk_batches_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_batches_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_batches_purchase` FOREIGN KEY (`purchase_id`) REFERENCES `purchases` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_batches_purchase_item` FOREIGN KEY (`purchase_item_id`) REFERENCES `purchase_items` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_batches_quantities` CHECK (`initial_quantity` >= 0 AND `remaining_quantity` >= 0 AND `unit_cost` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 25b. STOCK TRANSFER BATCH LAYERS (Migration 041: exact layer
-- traceability so a transfer reversal restores the same cost
-- layers; placed after inventory_batches for its batch FKs)
DROP TABLE IF EXISTS `stock_transfer_batch_layers`;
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

-- 26. INVENTORY BATCH TRANSACTIONS (Batch Depletion & Replenishment Audit)
DROP TABLE IF EXISTS `inventory_batch_transactions`;
CREATE TABLE `inventory_batch_transactions` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `batch_id` INT NOT NULL,
  `transaction_type` VARCHAR(50) NOT NULL,
  `reference_type` VARCHAR(50) NOT NULL,
  `reference_id` INT DEFAULT NULL,
  `sale_item_id` INT DEFAULT NULL,
  `quantity` DECIMAL(12,2) NOT NULL,
  `unit_cost` DECIMAL(14,4) NOT NULL,
  `cogs_unit_cost` DECIMAL(14,4) DEFAULT NULL,
  `unit_price` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `remaining_quantity_after` DECIMAL(12,2) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_batch_tx_batch` (`batch_id`),
  INDEX `idx_batch_tx_ref` (`reference_type`, `reference_id`),
  INDEX `idx_batch_tx_sale_item` (`sale_item_id`),
  CONSTRAINT `fk_batch_tx_batch` FOREIGN KEY (`batch_id`) REFERENCES `inventory_batches` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_batch_tx_sale_item` FOREIGN KEY (`sale_item_id`) REFERENCES `sale_items` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 27. PRODUCT PRICE HISTORY (Historical Cost & Selling Price Audit Trail)
DROP TABLE IF EXISTS `product_price_history`;
CREATE TABLE `product_price_history` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `product_id` INT NOT NULL,
  `branch_id` INT DEFAULT NULL,
  `old_cost` DECIMAL(14,4) NOT NULL DEFAULT 0.0000,
  `new_cost` DECIMAL(14,4) NOT NULL DEFAULT 0.00,
  `cost_change_percent` DECIMAL(8,2) NOT NULL DEFAULT 0.00,
  `old_selling_price` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `new_selling_price` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `price_change_percent` DECIMAL(8,2) NOT NULL DEFAULT 0.00,
  `pricing_mode` VARCHAR(50) NOT NULL DEFAULT 'FIXED',
  `reason` TEXT NOT NULL,
  `user_id` INT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_price_history_product` (`product_id`, `created_at`),
  CONSTRAINT `fk_price_hist_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_price_hist_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_price_hist_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 28. EXPENSES
DROP TABLE IF EXISTS `expenses`;
CREATE TABLE `expenses` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `title` VARCHAR(255) NOT NULL,
  `category` VARCHAR(100) NOT NULL,
  `amount` DECIMAL(14,2) NOT NULL,
  `expense_date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `payment_method` VARCHAR(50) NOT NULL DEFAULT 'Cash',
  `description` TEXT DEFAULT NULL,
  `recorded_by` INT DEFAULT NULL,
  `branch_id` INT NULL,
  `drawer_expense_id` INT DEFAULT NULL,
  `drawer_bypass_reason` VARCHAR(255) DEFAULT NULL,
  `status` ENUM('ACTIVE', 'VOID') NOT NULL DEFAULT 'ACTIVE',
  `voided_at` DATETIME DEFAULT NULL,
  `voided_by` INT DEFAULT NULL,
  `idempotency_key` VARCHAR(128) NULL,
  `idempotency_request_hash` CHAR(64) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE INDEX `uq_expenses_idempotency` (`idempotency_key`),
  INDEX `idx_expenses_drawer_expense` (`drawer_expense_id`),
  INDEX `idx_expenses_category` (`category`),
  INDEX `idx_expenses_date` (`expense_date`),
  INDEX `idx_expenses_branch_date` (`branch_id`, `expense_date`),
  INDEX `idx_expenses_status_voided` (`status`, `voided_at`),
  CONSTRAINT `fk_expenses_user` FOREIGN KEY (`recorded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_expenses_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_expenses_drawer_expense` FOREIGN KEY (`drawer_expense_id`) REFERENCES `drawer_expenses` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_expenses_voided_by` FOREIGN KEY (`voided_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_expenses_amount` CHECK (`amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 26. QUOTATIONS (Estimates / Bids)
DROP TABLE IF EXISTS `quotations`;
CREATE TABLE `quotations` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `quotation_number` VARCHAR(100) NOT NULL UNIQUE,
  `customer_id` INT DEFAULT NULL,
  `customer_name` VARCHAR(150) NOT NULL,
  `customer_phone` VARCHAR(50) DEFAULT NULL,
  `project_title` VARCHAR(200) DEFAULT NULL,
  `valid_until` DATE DEFAULT NULL,
  `subtotal` DECIMAL(14,2) NOT NULL,
  `discount_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `loading_fee` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `grand_total` DECIMAL(14,2) NOT NULL,
  `status` ENUM('DRAFT', 'SENT', 'ACCEPTED', 'CONVERTED', 'EXPIRED') NOT NULL DEFAULT 'SENT',
  `notes` TEXT DEFAULT NULL,
  `created_by` INT DEFAULT NULL,
  `branch_id` INT DEFAULT NULL,
  `source_ip` VARCHAR(45) NULL,
  `idempotency_key` VARCHAR(128) NULL,
  `idempotency_request_hash` CHAR(64) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE INDEX `uq_quotations_idempotency` (`idempotency_key`),
  INDEX `idx_quotations_status` (`status`),
  INDEX `idx_quotations_customer` (`customer_id`),
  INDEX `idx_quotations_branch` (`branch_id`),
  INDEX `idx_quotations_source_ip_time` (`source_ip`, `created_at`),
  INDEX `idx_quotations_phone_time` (`customer_phone`, `created_at`),
  CONSTRAINT `fk_quotations_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_quotations_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_quotations_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 27. QUOTATION ITEMS
DROP TABLE IF EXISTS `quotation_items`;
CREATE TABLE `quotation_items` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `quotation_id` INT NOT NULL,
  `product_id` INT NOT NULL,
  `quantity` DECIMAL(12,2) NOT NULL,
  `unit_price` DECIMAL(14,2) NOT NULL,
  `line_total` DECIMAL(14,2) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_quotation_items_q` (`quotation_id`),
  INDEX `idx_quotation_items_p` (`product_id`),
  CONSTRAINT `fk_q_items_quotation` FOREIGN KEY (`quotation_id`) REFERENCES `quotations` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_q_items_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
  CONSTRAINT `chk_quotation_items_qty` CHECK (`quantity` > 0 AND `unit_price` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 28. ZAKAT RECORDS (Annual Islamic Wealth Assessment)
DROP TABLE IF EXISTS `zakat_records`;
CREATE TABLE `zakat_records` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `fiscal_year` VARCHAR(50) NOT NULL,
  `cash_balance` DECIMAL(14,2) NOT NULL,
  `bank_balance` DECIMAL(14,2) NOT NULL,
  `inventory_value` DECIMAL(14,2) NOT NULL,
  `receivables_value` DECIMAL(14,2) NOT NULL,
  `liabilities_value` DECIMAL(14,2) NOT NULL,
  `net_zakatable_amount` DECIMAL(14,2) NOT NULL,
  `zakat_rate` DECIMAL(5,2) NOT NULL DEFAULT 2.50,
  `calculated_zakat` DECIMAL(14,2) NOT NULL,
  `notes` TEXT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT `chk_zakat_rate` CHECK (`zakat_rate` >= 0 AND `zakat_rate` <= 100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 29. SETTINGS (Store Configuration)
DROP TABLE IF EXISTS `settings`;
CREATE TABLE `settings` (
  `key` VARCHAR(100) NOT NULL PRIMARY KEY,
  `value` TEXT NOT NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 30. AUDIT LOGS
DROP TABLE IF EXISTS `audit_logs`;
CREATE TABLE `audit_logs` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT DEFAULT NULL,
  `action` VARCHAR(100) NOT NULL,
  `module` VARCHAR(50) NOT NULL,
  `record_id` INT DEFAULT NULL,
  `details` TEXT DEFAULT NULL,
  `ip_address` VARCHAR(45) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_audit_user` (`user_id`),
  INDEX `idx_audit_module` (`module`),
  INDEX `idx_audit_action` (`action`),
  INDEX `idx_audit_date` (`created_at`),
  CONSTRAINT `fk_audit_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 31. CUSTOMER OPENING RECEIVABLES (Pre-system / manually entered khata debt)
-- NOTE: No opening balances are seeded or backfilled. original_debt_date
-- stays NULL when the real date is unknown. ordering_date is only the FIFO
-- ordering or cutoff date and must never be shown as the original date.
DROP TABLE IF EXISTS `customer_opening_receivables`;
CREATE TABLE `customer_opening_receivables` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `customer_id` INT NOT NULL,
  `branch_id` INT NOT NULL,
  `amount` DECIMAL(14,2) NOT NULL,
  `settled_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `remaining_amount` DECIMAL(14,2) GENERATED ALWAYS AS (CASE WHEN `status` = 'VOID' THEN 0.00 ELSE `amount` - `settled_amount` END) STORED,
  `status` ENUM('OPEN', 'PARTIAL', 'SETTLED', 'VOID') NOT NULL DEFAULT 'OPEN',
  `original_debt_date` DATE NULL,
  `ordering_date` DATE NOT NULL,
  `source_reference` VARCHAR(255) NULL,
  `notes` TEXT NULL,
  `created_by` INT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_opening_recv_customer_status` (`customer_id`, `status`, `ordering_date`, `id`),
  INDEX `idx_opening_recv_branch_status` (`branch_id`, `status`, `ordering_date`, `id`),
  INDEX `idx_opening_recv_ordering_date` (`ordering_date`),
  CONSTRAINT `fk_opening_recv_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`),
  CONSTRAINT `fk_opening_recv_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_opening_recv_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_opening_recv_amount` CHECK (`amount` > 0),
  CONSTRAINT `chk_opening_recv_settled` CHECK (`settled_amount` >= 0 AND `settled_amount` <= `amount`),
  CONSTRAINT `chk_opening_recv_status` CHECK (
    (`status` = 'OPEN' AND `settled_amount` = 0)
    OR (`status` = 'PARTIAL' AND `settled_amount` > 0 AND `settled_amount` < `amount`)
    OR (`status` = 'SETTLED' AND `settled_amount` = `amount`)
    OR (`status` = 'VOID' AND `settled_amount` = 0)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 32. CUSTOMER PAYMENT ALLOCATIONS (Immutable settlement records)
-- Each row targets exactly one sale invoice or one opening receivable.
-- Corrections are REVERSAL rows; several may point at one allocation
-- (partial reversals, migration 019), so net allocated is the ALLOCATION
-- amount minus the SUM of its REVERSAL amounts. Advance is calculated as
-- payment amount minus net allocations, so there is no advances table.
DROP TABLE IF EXISTS `customer_payment_allocations`;
CREATE TABLE `customer_payment_allocations` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `payment_id` INT NOT NULL,
  `customer_id` INT NOT NULL,
  `branch_id` INT NOT NULL,
  `sale_id` INT NULL,
  `opening_receivable_id` INT NULL,
  `entry_type` ENUM('ALLOCATION', 'REVERSAL') NOT NULL DEFAULT 'ALLOCATION',
  `amount` DECIMAL(14,2) NOT NULL,
  `reversal_of_allocation_id` INT NULL,
  `reversal_reason` VARCHAR(255) NULL,
  `created_by` INT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_payment_alloc_reversal_of` (`reversal_of_allocation_id`),
  INDEX `idx_payment_alloc_payment` (`payment_id`),
  INDEX `idx_payment_alloc_customer` (`customer_id`, `branch_id`, `created_at`, `id`),
  INDEX `idx_payment_alloc_branch` (`branch_id`, `created_at`, `id`),
  INDEX `idx_payment_alloc_sale` (`sale_id`),
  INDEX `idx_payment_alloc_opening` (`opening_receivable_id`),
  CONSTRAINT `fk_payment_alloc_payment` FOREIGN KEY (`payment_id`) REFERENCES `customer_payments` (`id`),
  CONSTRAINT `fk_payment_alloc_customer` FOREIGN KEY (`customer_id`) REFERENCES `customers` (`id`),
  CONSTRAINT `fk_payment_alloc_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_payment_alloc_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`id`),
  CONSTRAINT `fk_payment_alloc_opening` FOREIGN KEY (`opening_receivable_id`) REFERENCES `customer_opening_receivables` (`id`),
  CONSTRAINT `fk_payment_alloc_reversal_of` FOREIGN KEY (`reversal_of_allocation_id`) REFERENCES `customer_payment_allocations` (`id`),
  CONSTRAINT `fk_payment_alloc_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_payment_alloc_amount` CHECK (`amount` > 0),
  CONSTRAINT `chk_payment_alloc_target` CHECK ((`sale_id` IS NOT NULL) + (`opening_receivable_id` IS NOT NULL) = 1),
  CONSTRAINT `chk_payment_alloc_entry` CHECK (
    (`entry_type` = 'ALLOCATION' AND `reversal_of_allocation_id` IS NULL AND `reversal_reason` IS NULL)
    OR (`entry_type` = 'REVERSAL' AND `reversal_of_allocation_id` IS NOT NULL AND `reversal_reason` IS NOT NULL AND TRIM(`reversal_reason`) <> '')
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TRIGGER IF EXISTS `trg_payment_alloc_no_update`;
CREATE TRIGGER `trg_payment_alloc_no_update`
BEFORE UPDATE ON `customer_payment_allocations`
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer payment allocations are immutable';

DROP TRIGGER IF EXISTS `trg_payment_alloc_no_delete`;
CREATE TRIGGER `trg_payment_alloc_no_delete`
BEFORE DELETE ON `customer_payment_allocations`
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Customer payment allocations are immutable';

-- SUPPLIER OPENING PAYABLES / PURCHASE RETURNS / ALLOCATIONS (Stage D, migration 009)
-- No opening balances are seeded or backfilled; original_debt_date stays
-- NULL when unknown and ordering_date is never shown as the original date.
DROP TABLE IF EXISTS `supplier_opening_payables`;
CREATE TABLE `supplier_opening_payables` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `supplier_id` INT NOT NULL,
  `branch_id` INT NOT NULL,
  `amount` DECIMAL(14,2) NOT NULL,
  `settled_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `remaining_amount` DECIMAL(14,2) GENERATED ALWAYS AS (CASE WHEN `status` = 'VOID' THEN 0.00 ELSE `amount` - `settled_amount` END) STORED,
  `status` ENUM('OPEN', 'PARTIAL', 'SETTLED', 'VOID') NOT NULL DEFAULT 'OPEN',
  `original_debt_date` DATE NULL,
  `ordering_date` DATE NOT NULL,
  `source_reference` VARCHAR(255) NULL,
  `notes` TEXT NULL,
  `created_by` INT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_opening_pay_supplier_status` (`supplier_id`, `status`, `ordering_date`, `id`),
  INDEX `idx_opening_pay_branch_status` (`branch_id`, `status`, `ordering_date`, `id`),
  INDEX `idx_opening_pay_ordering_date` (`ordering_date`),
  CONSTRAINT `fk_opening_pay_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`),
  CONSTRAINT `fk_opening_pay_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_opening_pay_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_opening_pay_amount` CHECK (`amount` > 0),
  CONSTRAINT `chk_opening_pay_settled` CHECK (`settled_amount` >= 0 AND `settled_amount` <= `amount`),
  CONSTRAINT `chk_opening_pay_status` CHECK (
    (`status` = 'OPEN' AND `settled_amount` = 0)
    OR (`status` = 'PARTIAL' AND `settled_amount` > 0 AND `settled_amount` < `amount`)
    OR (`status` = 'SETTLED' AND `settled_amount` = `amount`)
    OR (`status` = 'VOID' AND `settled_amount` = 0)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `purchase_returns`;
CREATE TABLE `purchase_returns` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `return_number` VARCHAR(100) NOT NULL UNIQUE,
  `purchase_id` INT NOT NULL,
  `supplier_id` INT NOT NULL,
  `branch_id` INT NOT NULL,
  `total_amount` DECIMAL(14,2) NOT NULL,
  `credit_applied_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `advance_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `reason` VARCHAR(1000) NOT NULL,
  `status` ENUM('COMPLETED') NOT NULL DEFAULT 'COMPLETED',
  `created_by` INT NULL,
  `idempotency_key` VARCHAR(128) NULL,
  `idempotency_request_hash` CHAR(64) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE INDEX `uq_purchase_returns_idempotency` (`idempotency_key`),
  INDEX `idx_purchase_returns_purchase` (`purchase_id`),
  INDEX `idx_purchase_returns_supplier_branch` (`supplier_id`, `branch_id`, `created_at`, `id`),
  CONSTRAINT `fk_purchase_returns_purchase` FOREIGN KEY (`purchase_id`) REFERENCES `purchases` (`id`),
  CONSTRAINT `fk_purchase_returns_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`),
  CONSTRAINT `fk_purchase_returns_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_purchase_returns_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_purchase_returns_amounts` CHECK (`total_amount` >= 0 AND `credit_applied_amount` >= 0 AND `advance_amount` >= 0 AND `credit_applied_amount` + `advance_amount` = `total_amount`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `purchase_return_items`;
CREATE TABLE `purchase_return_items` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `return_id` INT NOT NULL,
  `purchase_item_id` INT NOT NULL,
  `batch_id` INT DEFAULT NULL,
  `product_id` INT NOT NULL,
  `quantity` DECIMAL(12,2) NOT NULL,
  `unit_cost` DECIMAL(14,4) NOT NULL,
  `line_total` DECIMAL(14,2) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_purchase_return_items_return` (`return_id`),
  INDEX `idx_purchase_return_items_batch` (`batch_id`),
  INDEX `idx_purchase_return_items_purchase_item` (`purchase_item_id`),
  INDEX `idx_purchase_return_items_product` (`product_id`),
  CONSTRAINT `fk_purchase_return_items_return` FOREIGN KEY (`return_id`) REFERENCES `purchase_returns` (`id`),
  CONSTRAINT `fk_purchase_return_items_purchase_item` FOREIGN KEY (`purchase_item_id`) REFERENCES `purchase_items` (`id`),
  CONSTRAINT `fk_purchase_return_items_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
  CONSTRAINT `fk_purchase_return_items_batch` FOREIGN KEY (`batch_id`) REFERENCES `inventory_batches` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_purchase_return_items_qty` CHECK (`quantity` > 0 AND `unit_cost` >= 0 AND `line_total` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `supplier_payment_allocations`;
CREATE TABLE `supplier_payment_allocations` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `payment_id` INT NULL,
  `purchase_return_id` INT NULL,
  `supplier_id` INT NOT NULL,
  `branch_id` INT NOT NULL,
  `purchase_id` INT NULL,
  `opening_payable_id` INT NULL,
  `entry_type` ENUM('ALLOCATION', 'REVERSAL') NOT NULL DEFAULT 'ALLOCATION',
  `amount` DECIMAL(14,2) NOT NULL,
  `reversal_of_allocation_id` INT NULL,
  `reversal_reason` VARCHAR(255) NULL,
  `created_by` INT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_sup_alloc_reversal_of` (`reversal_of_allocation_id`),
  INDEX `idx_sup_alloc_payment` (`payment_id`),
  INDEX `idx_sup_alloc_return` (`purchase_return_id`),
  INDEX `idx_sup_alloc_supplier` (`supplier_id`, `branch_id`, `created_at`, `id`),
  INDEX `idx_sup_alloc_branch` (`branch_id`, `created_at`, `id`),
  INDEX `idx_sup_alloc_purchase` (`purchase_id`),
  INDEX `idx_sup_alloc_opening` (`opening_payable_id`),
  CONSTRAINT `fk_sup_alloc_payment` FOREIGN KEY (`payment_id`) REFERENCES `supplier_payments` (`id`),
  CONSTRAINT `fk_sup_alloc_return` FOREIGN KEY (`purchase_return_id`) REFERENCES `purchase_returns` (`id`),
  CONSTRAINT `fk_sup_alloc_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`),
  CONSTRAINT `fk_sup_alloc_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_sup_alloc_purchase` FOREIGN KEY (`purchase_id`) REFERENCES `purchases` (`id`),
  CONSTRAINT `fk_sup_alloc_opening` FOREIGN KEY (`opening_payable_id`) REFERENCES `supplier_opening_payables` (`id`),
  CONSTRAINT `fk_sup_alloc_reversal_of` FOREIGN KEY (`reversal_of_allocation_id`) REFERENCES `supplier_payment_allocations` (`id`),
  CONSTRAINT `fk_sup_alloc_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_sup_alloc_amount` CHECK (`amount` > 0),
  CONSTRAINT `chk_sup_alloc_source` CHECK ((`payment_id` IS NOT NULL) + (`purchase_return_id` IS NOT NULL) = 1),
  CONSTRAINT `chk_sup_alloc_target` CHECK ((`purchase_id` IS NOT NULL) + (`opening_payable_id` IS NOT NULL) = 1),
  CONSTRAINT `chk_sup_alloc_entry` CHECK (
    (`entry_type` = 'ALLOCATION' AND `reversal_of_allocation_id` IS NULL AND `reversal_reason` IS NULL)
    OR (`entry_type` = 'REVERSAL' AND `reversal_of_allocation_id` IS NOT NULL AND `reversal_reason` IS NOT NULL AND TRIM(`reversal_reason`) <> '')
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TRIGGER IF EXISTS `trg_sup_alloc_no_update`;

CREATE TRIGGER `trg_sup_alloc_no_update`
BEFORE UPDATE ON `supplier_payment_allocations`
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Supplier payment allocations are immutable';

DROP TRIGGER IF EXISTS `trg_sup_alloc_no_delete`;

CREATE TRIGGER `trg_sup_alloc_no_delete`
BEFORE DELETE ON `supplier_payment_allocations`
FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Supplier payment allocations are immutable';

-- LOGIN ATTEMPTS (login rate limiting; migration 007)
DROP TABLE IF EXISTS `login_attempts`;
CREATE TABLE `login_attempts` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `username` VARCHAR(191) NOT NULL,
  `ip_address` VARCHAR(45) NOT NULL,
  `success` TINYINT(1) NOT NULL DEFAULT 0,
  `attempted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_login_attempts_user_ip_time` (`username`, `ip_address`, `attempted_at`),
  INDEX `idx_login_attempts_user_time` (`username`, `attempted_at`),
  INDEX `idx_login_attempts_time` (`attempted_at`),
  INDEX `idx_login_attempts_ip_time` (`ip_address`, `attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- OPENING BALANCES (Stage F; migration 011)
DROP TABLE IF EXISTS `opening_balances`;
CREATE TABLE `opening_balances` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `branch_id` INT NOT NULL,
  `account_type` ENUM('CASH','BANK') NOT NULL DEFAULT 'CASH',
  `amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `balance_date` DATE NOT NULL,
  `notes` VARCHAR(500) DEFAULT NULL,
  `created_by` INT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `uq_opening_branch_type` (`branch_id`, `account_type`),
  INDEX `idx_opening_branch` (`branch_id`),
  CONSTRAINT `fk_opening_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches`(`id`),
  CONSTRAINT `fk_opening_user` FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- IDEMPOTENCY RECORDS (migration 020: drawer expense / transfer /
-- inventory adjustment / sale delivery keys with request hashes)
DROP TABLE IF EXISTS `idempotency_records`;
CREATE TABLE `idempotency_records` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `scope` VARCHAR(50) NOT NULL,
  `idempotency_key` VARCHAR(128) NOT NULL,
  `request_hash` CHAR(64) NOT NULL,
  `user_id` INT DEFAULT NULL,
  `resource_type` VARCHAR(50) DEFAULT NULL,
  `resource_id` INT DEFAULT NULL,
  `response_json` TEXT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uq_idempotency_scope_key` (`scope`, `idempotency_key`),
  INDEX `idx_idempotency_created` (`created_at`),
  CONSTRAINT `fk_idempotency_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 32b. SALE LOADING FEE ADJUSTMENTS (migration 024, F-08)
DROP TABLE IF EXISTS `sale_loading_fee_adjustments`;
CREATE TABLE `sale_loading_fee_adjustments` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `sale_id` INT NOT NULL,
  `branch_id` INT DEFAULT NULL,
  `old_fee` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `new_fee` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `amount_diff` DECIMAL(14,2) NOT NULL,
  `created_by` INT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_loading_adj_sale` (`sale_id`),
  INDEX `idx_loading_adj_branch_created` (`branch_id`, `created_at`),
  INDEX `idx_loading_adj_created` (`created_at`),
  CONSTRAINT `fk_loading_adj_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`id`),
  CONSTRAINT `fk_loading_adj_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_loading_adj_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_loading_adj_fees` CHECK (`old_fee` >= 0 AND `new_fee` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 32c. PAINT CARD CLAIMS (migration 025)
DROP TABLE IF EXISTS `paint_card_returns`;
CREATE TABLE `paint_card_returns` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `supplier_id` INT NOT NULL,
  `branch_id` INT NOT NULL,
  `shift_id` INT DEFAULT NULL,
  `card_amount` DECIMAL(14,2) NOT NULL,
  `card_number` VARCHAR(100) DEFAULT NULL,
  `paid_to_name` VARCHAR(150) NOT NULL,
  `paid_to_mobile` VARCHAR(20) NOT NULL,
  `return_date` DATE NOT NULL,
  `status` ENUM('ACTIVE', 'VOID') NOT NULL DEFAULT 'ACTIVE',
  `active_card_number` VARCHAR(100) GENERATED ALWAYS AS (IF(`status` = 'ACTIVE', `card_number`, NULL)) STORED,
  `void_reason` VARCHAR(255) DEFAULT NULL,
  `voided_by` INT DEFAULT NULL,
  `voided_at` DATETIME DEFAULT NULL,
  -- Migration 052: shift whose drawer takes the correcting
  -- cash when this entry is voided after its own shift closed
  -- (original shift when voided while still open; NULL legacy).
  `void_shift_id` INT DEFAULT NULL,
  `created_by` INT NOT NULL,
  `idempotency_key` VARCHAR(128) DEFAULT NULL,
  `idempotency_request_hash` CHAR(64) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_paint_returns_supplier` (`supplier_id`, `status`),
  INDEX `idx_paint_returns_branch_date` (`branch_id`, `return_date`),
  INDEX `idx_paint_returns_shift` (`shift_id`),
  INDEX `idx_paint_returns_void_shift` (`void_shift_id`),
  UNIQUE INDEX `uq_paint_returns_supplier_card` (`supplier_id`, `active_card_number`),
  UNIQUE INDEX `uq_paint_returns_idempotency` (`idempotency_key`),
  CONSTRAINT `fk_paint_returns_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`),
  CONSTRAINT `fk_paint_returns_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_paint_returns_shift` FOREIGN KEY (`shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_paint_returns_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_paint_returns_voider` FOREIGN KEY (`voided_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_paint_returns_void_shift` FOREIGN KEY (`void_shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_paint_returns_amount` CHECK (`card_amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `paint_card_claim_settlements`;
CREATE TABLE `paint_card_claim_settlements` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `supplier_id` INT NOT NULL,
  `branch_id` INT NOT NULL,
  `shift_id` INT DEFAULT NULL,
  `amount` DECIMAL(14,2) NOT NULL,
  `method` ENUM('Cash', 'Bank', 'Adjusted in Purchase Bill') NOT NULL DEFAULT 'Cash',
  `status` ENUM('ACTIVE', 'REVERSED') NOT NULL DEFAULT 'ACTIVE',
  `settlement_date` DATE NOT NULL,
  `note` VARCHAR(255) DEFAULT NULL,
  `created_by` INT NOT NULL,
  `idempotency_key` VARCHAR(128) DEFAULT NULL,
  `idempotency_request_hash` CHAR(64) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `reversal_reason` VARCHAR(255) DEFAULT NULL,
  `reversed_by` INT DEFAULT NULL,
  `reversed_at` DATETIME DEFAULT NULL,
  `reversal_shift_id` INT DEFAULT NULL,
  INDEX `idx_paint_settlements_supplier` (`supplier_id`, `settlement_date`),
  INDEX `idx_paint_settlements_branch_date` (`branch_id`, `settlement_date`),
  INDEX `idx_paint_settlements_shift` (`shift_id`),
  INDEX `idx_paint_settlements_status` (`status`),
  UNIQUE INDEX `uq_paint_settlements_idempotency` (`idempotency_key`),
  CONSTRAINT `fk_paint_settlements_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`),
  CONSTRAINT `fk_paint_settlements_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_paint_settlements_shift` FOREIGN KEY (`shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_paint_settlements_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_paint_settlements_reverser` FOREIGN KEY (`reversed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_paint_settlements_reversal_shift` FOREIGN KEY (`reversal_shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_paint_settlements_amount` CHECK (`amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- 32d. HAWALA HUNDI (migrations 027, 030, 031)
-- receiver_cnic holds AES-256-GCM ciphertext when CNIC_ENCRYPTION_KEY
-- is set (SEC-03, migration 031), hence VARCHAR(255); receiver_cnic_hash
-- is the keyed HMAC lookup value. Plaintext rows remain readable.
DROP TABLE IF EXISTS `hawala_payments`;
CREATE TABLE `hawala_payments` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `branch_id` INT NOT NULL,
  `shift_id` INT DEFAULT NULL,
  `sender_name` VARCHAR(150) NOT NULL,
  `receiver_name` VARCHAR(150) NOT NULL,
  `receiver_mobile` VARCHAR(20) NOT NULL,
  `receiver_cnic` VARCHAR(255) DEFAULT NULL,
  `receiver_cnic_hash` CHAR(64) DEFAULT NULL,
  `amount` DECIMAL(14,2) NOT NULL,
  `payment_date` DATE NOT NULL,
  `status` ENUM('ACTIVE', 'VOID') NOT NULL DEFAULT 'ACTIVE',
  `void_reason` VARCHAR(255) DEFAULT NULL,
  `voided_by` INT DEFAULT NULL,
  `voided_at` DATETIME DEFAULT NULL,
  -- Migration 052: shift whose drawer takes the correcting
  -- cash when this entry is voided after its own shift closed
  -- (original shift when voided while still open; NULL legacy).
  `void_shift_id` INT DEFAULT NULL,
  `note` VARCHAR(255) DEFAULT NULL,
  `created_by` INT NOT NULL,
  `idempotency_key` VARCHAR(128) DEFAULT NULL,
  `idempotency_request_hash` CHAR(64) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_hawala_payments_branch_date` (`branch_id`, `payment_date`),
  INDEX `idx_hawala_payments_status` (`status`),
  INDEX `idx_hawala_payments_shift` (`shift_id`),
  INDEX `idx_hawala_payments_void_shift` (`void_shift_id`),
  INDEX `idx_hawala_payments_cnic_hash` (`receiver_cnic_hash`),
  UNIQUE INDEX `uq_hawala_payments_idempotency` (`idempotency_key`),
  CONSTRAINT `fk_hawala_payments_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_hawala_payments_shift` FOREIGN KEY (`shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_hawala_payments_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_hawala_payments_voider` FOREIGN KEY (`voided_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_hawala_payments_void_shift` FOREIGN KEY (`void_shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_hawala_payments_amount` CHECK (`amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `hawala_client_funds`;
CREATE TABLE `hawala_client_funds` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `branch_id` INT NOT NULL,
  `shift_id` INT DEFAULT NULL,
  `type` ENUM('ADVANCE', 'SETTLEMENT') NOT NULL,
  `amount` DECIMAL(14,2) NOT NULL,
  `method` ENUM('Cash', 'Bank') NOT NULL DEFAULT 'Cash',
  `status` ENUM('ACTIVE', 'REVERSED') NOT NULL DEFAULT 'ACTIVE',
  `fund_date` DATE NOT NULL,
  `note` VARCHAR(255) DEFAULT NULL,
  `created_by` INT NOT NULL,
  `idempotency_key` VARCHAR(128) DEFAULT NULL,
  `idempotency_request_hash` CHAR(64) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `reversal_reason` VARCHAR(255) DEFAULT NULL,
  `reversed_by` INT DEFAULT NULL,
  `reversed_at` DATETIME DEFAULT NULL,
  `reversal_shift_id` INT DEFAULT NULL,
  INDEX `idx_hawala_funds_branch_date` (`branch_id`, `fund_date`),
  INDEX `idx_hawala_funds_type` (`type`),
  INDEX `idx_hawala_funds_shift` (`shift_id`),
  INDEX `idx_hawala_funds_status` (`status`),
  UNIQUE INDEX `uq_hawala_funds_idempotency` (`idempotency_key`),
  CONSTRAINT `fk_hawala_funds_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_hawala_funds_shift` FOREIGN KEY (`shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_hawala_funds_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_hawala_funds_reverser` FOREIGN KEY (`reversed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_hawala_funds_reversal_shift` FOREIGN KEY (`reversal_shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_hawala_funds_amount` CHECK (`amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- 32e. HAWALA ORDERS + RECEIVER CHECKLIST (migrations 028-029, 031)
DROP TABLE IF EXISTS `hawala_orders`;
CREATE TABLE `hawala_orders` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `branch_id` INT NOT NULL,
  `sender_name` VARCHAR(150) NOT NULL,
  `sender_mobile` VARCHAR(20) DEFAULT NULL,
  -- Migration 046: payment method copied from the approved form
  -- request; manual/pre-046 orders are Cash with no number.
  `payment_method` ENUM('CASH','BANK','JAZZCASH','EASYPAISA') NOT NULL DEFAULT 'CASH',
  `payment_account_number` VARCHAR(64) DEFAULT NULL,
  -- Migration 047: optional proof picture copied from the
  -- approved form request; file in uploads/proofs/ (deny-all),
  -- served only via the ADMIN-only proof endpoint.
  `proof_filename` VARCHAR(128) DEFAULT NULL,
  `proof_mime` VARCHAR(32) DEFAULT NULL,
  `total_amount` DECIMAL(14,2) NOT NULL,
  `order_date` DATE NOT NULL,
  `note` VARCHAR(255) DEFAULT NULL,
  `status` ENUM('ACTIVE', 'VOID') NOT NULL DEFAULT 'ACTIVE',
  `void_reason` VARCHAR(255) DEFAULT NULL,
  `voided_by` INT DEFAULT NULL,
  `voided_at` DATETIME DEFAULT NULL,
  `created_by` INT NOT NULL,
  `idempotency_key` VARCHAR(128) DEFAULT NULL,
  `idempotency_request_hash` CHAR(64) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_hawala_orders_branch_date` (`branch_id`, `order_date`),
  INDEX `idx_hawala_orders_status` (`status`),
  UNIQUE INDEX `uq_hawala_orders_idempotency` (`idempotency_key`),
  CONSTRAINT `fk_hawala_orders_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_hawala_orders_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_hawala_orders_voider` FOREIGN KEY (`voided_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_hawala_orders_total` CHECK (`total_amount` > 0),
  CONSTRAINT `chk_hawala_orders_payment_account` CHECK (
    (`payment_method` = 'CASH' AND `payment_account_number` IS NULL)
    OR (`payment_method` <> 'CASH' AND `payment_account_number` IS NOT NULL AND `payment_account_number` <> '')
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `hawala_order_receivers`;
CREATE TABLE `hawala_order_receivers` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `order_id` INT NOT NULL,
  `branch_id` INT NOT NULL,
  `shift_id` INT DEFAULT NULL,
  `receiver_name` VARCHAR(150) NOT NULL,
  `receiver_mobile` VARCHAR(20) NOT NULL,
  `receiver_cnic` VARCHAR(255) DEFAULT NULL,
  `receiver_cnic_hash` CHAR(64) DEFAULT NULL,
  `receiver_address` VARCHAR(255) DEFAULT NULL,
  `amount` DECIMAL(14,2) NOT NULL,
  `status` ENUM('PENDING', 'PAID', 'VOID') NOT NULL DEFAULT 'PENDING',
  `paid_at` DATETIME DEFAULT NULL,
  `paid_by` INT DEFAULT NULL,
  `created_by` INT NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_hawala_receivers_order` (`order_id`),
  INDEX `idx_hawala_receivers_branch_status` (`branch_id`, `status`),
  INDEX `idx_hawala_receivers_shift` (`shift_id`),
  INDEX `idx_hawala_receivers_cnic_hash` (`receiver_cnic_hash`),
  CONSTRAINT `fk_hawala_receivers_order` FOREIGN KEY (`order_id`) REFERENCES `hawala_orders` (`id`),
  CONSTRAINT `fk_hawala_receivers_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_hawala_receivers_shift` FOREIGN KEY (`shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_hawala_receivers_payer` FOREIGN KEY (`paid_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_hawala_receivers_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  CONSTRAINT `chk_hawala_receivers_amount` CHECK (`amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- 32e1. HAWALA RECEIVER UNPAY EVENTS (migration 052, R-05)
-- Dated record of every receiver untick: original_paid_at keeps
-- the payout in its original period, unpaid_at carries the
-- negative leg in the untick period, correction_shift_id is the
-- drawer shift that took the cash back (original shift when
-- still open, else the ADMIN's current open shift; NULL for
-- non-cash payouts).
DROP TABLE IF EXISTS `hawala_receiver_unpay_events`;
CREATE TABLE `hawala_receiver_unpay_events` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `receiver_id` INT NOT NULL,
  `order_id` INT NOT NULL,
  `branch_id` INT NOT NULL,
  `amount` DECIMAL(14,2) NOT NULL,
  `payment_method` VARCHAR(20) NOT NULL DEFAULT 'CASH',
  `original_paid_at` DATETIME DEFAULT NULL,
  `original_shift_id` INT DEFAULT NULL,
  `correction_shift_id` INT DEFAULT NULL,
  `unpaid_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `unpaid_by` INT DEFAULT NULL,
  `reason` VARCHAR(255) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_unpay_receiver` (`receiver_id`),
  INDEX `idx_unpay_branch_original` (`branch_id`, `original_paid_at`),
  INDEX `idx_unpay_branch_unpaid` (`branch_id`, `unpaid_at`),
  INDEX `idx_unpay_original_shift` (`original_shift_id`),
  INDEX `idx_unpay_correction_shift` (`correction_shift_id`),
  CONSTRAINT `fk_unpay_receiver` FOREIGN KEY (`receiver_id`) REFERENCES `hawala_order_receivers` (`id`),
  CONSTRAINT `fk_unpay_order` FOREIGN KEY (`order_id`) REFERENCES `hawala_orders` (`id`),
  CONSTRAINT `fk_unpay_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_unpay_original_shift` FOREIGN KEY (`original_shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_unpay_correction_shift` FOREIGN KEY (`correction_shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_unpay_user` FOREIGN KEY (`unpaid_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_unpay_amount` CHECK (`amount` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 32e. LOADING / UNLOADING MAZDOOR FEE PAYMENTS (migration 036)
DROP TABLE IF EXISTS `loading_fee_payments`;
CREATE TABLE `loading_fee_payments` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `branch_id` INT NOT NULL,
  `mazdoor_name` VARCHAR(150) NOT NULL,
  `amount` DECIMAL(14,2) NOT NULL,
  `payment_date` DATE NOT NULL,
  `shift_id` INT DEFAULT NULL,
  `paid_by` INT NOT NULL,
  `notes` VARCHAR(255) DEFAULT NULL,
  `status` ENUM('ACTIVE', 'VOID') NOT NULL DEFAULT 'ACTIVE',
  `void_reason` VARCHAR(255) DEFAULT NULL,
  `voided_by` INT DEFAULT NULL,
  `voided_at` DATETIME DEFAULT NULL,
  -- Migration 052: shift whose drawer takes the correcting
  -- cash when this entry is voided after its own shift closed
  -- (original shift when voided while still open; NULL legacy).
  `void_shift_id` INT DEFAULT NULL,
  `idempotency_key` VARCHAR(128) DEFAULT NULL,
  `idempotency_request_hash` CHAR(64) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_loading_payments_branch_date` (`branch_id`, `payment_date`),
  INDEX `idx_loading_payments_branch_status` (`branch_id`, `status`),
  INDEX `idx_loading_payments_void_shift` (`void_shift_id`),
  INDEX `idx_loading_payments_shift` (`shift_id`),
  UNIQUE INDEX `uq_loading_payments_idempotency` (`idempotency_key`),
  CONSTRAINT `fk_loading_payments_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_loading_payments_shift` FOREIGN KEY (`shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_loading_payments_payer` FOREIGN KEY (`paid_by`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_loading_payments_voider` FOREIGN KEY (`voided_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_loading_payments_void_shift` FOREIGN KEY (`void_shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_loading_payments_amount` CHECK (`amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- 32e2. HAWALA PUBLIC FORM (migration 037)
DROP TABLE IF EXISTS `hawala_request_receivers`;
DROP TABLE IF EXISTS `hawala_requests`;
DROP TABLE IF EXISTS `hawala_form_links`;
CREATE TABLE `hawala_form_links` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `branch_id` INT NOT NULL,
  `label` VARCHAR(150) NOT NULL,
  `token_hash` CHAR(64) NOT NULL,
  `pin_hash` VARCHAR(255) NOT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_by` INT NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE INDEX `uq_hawala_form_token` (`token_hash`),
  INDEX `idx_hawala_form_branch` (`branch_id`, `is_active`),
  CONSTRAINT `fk_hawala_form_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_hawala_form_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `hawala_requests` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `link_id` INT NOT NULL,
  `branch_id` INT NOT NULL,
  `sender_name` VARCHAR(150) NOT NULL,
  -- Migration 042: sender mobile optional on the public form.
  `sender_mobile` VARCHAR(20) DEFAULT NULL,
  `total_amount` DECIMAL(12,2) NOT NULL,
  -- Migration 042: Riyal rate (Rs. per Riyal) the assistant
  -- collected at, as proof; NULL for pre-042 requests.
  `riyal_rate` DECIMAL(10,4) DEFAULT NULL,
  -- Migration 044: total Riyal entered on the Riyal-first form.
  `riyal_total` DECIMAL(14,2) DEFAULT NULL,
  -- Migration 046: one payment method for the whole request;
  -- Cash stores no number, others require one (server-validated).
  `payment_method` ENUM('CASH','BANK','JAZZCASH','EASYPAISA') NOT NULL DEFAULT 'CASH',
  `payment_account_number` VARCHAR(64) DEFAULT NULL,
  -- Migration 047: OPTIONAL proof picture (screenshot) attached
  -- by the assistant; NULL when none was sent. File lives in
  -- uploads/proofs/ (deny-all), ADMIN-only endpoint serves it.
  `proof_filename` VARCHAR(128) DEFAULT NULL,
  `proof_mime` VARCHAR(32) DEFAULT NULL,
  `note` VARCHAR(255) DEFAULT NULL,
  -- Migration 040: public-form submit idempotency (per link).
  `idempotency_key` VARCHAR(64) DEFAULT NULL,
  -- B-05: SHA-256 of the canonical validated payload (PIN never
  -- included) bound to the key: same key + different payload is
  -- a 409, not a silent replay of the first request. Existing
  -- databases get this column via migration 051; until then the
  -- controller compares the stored request/receivers instead.
  `idempotency_payload_hash` CHAR(64) DEFAULT NULL,
  `status` ENUM('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING',
  `reviewed_by` INT DEFAULT NULL,
  `reviewed_at` DATETIME DEFAULT NULL,
  `reject_reason` VARCHAR(255) DEFAULT NULL,
  `approved_order_id` INT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_hawala_req_branch_status` (`branch_id`, `status`),
  INDEX `idx_hawala_req_link_date` (`link_id`, `created_at`),
  UNIQUE INDEX `uq_hawala_req_link_idempotency` (`link_id`, `idempotency_key`),
  CONSTRAINT `fk_hawala_req_link` FOREIGN KEY (`link_id`) REFERENCES `hawala_form_links` (`id`),
  CONSTRAINT `fk_hawala_req_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_hawala_req_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_hawala_req_order` FOREIGN KEY (`approved_order_id`) REFERENCES `hawala_orders` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_hawala_req_total` CHECK (`total_amount` > 0),
  CONSTRAINT `chk_hawala_req_idempotency_hash` CHECK (`idempotency_payload_hash` IS NULL OR CHAR_LENGTH(`idempotency_payload_hash`) = 64),
  CONSTRAINT `chk_hawala_req_riyal_rate` CHECK (`riyal_rate` IS NULL OR (`riyal_rate` > 0 AND `riyal_rate` <= 1000)),
  CONSTRAINT `chk_hawala_req_riyal_total` CHECK (`riyal_total` IS NULL OR `riyal_total` > 0),
  CONSTRAINT `chk_hawala_req_payment_account` CHECK (
    (`payment_method` = 'CASH' AND `payment_account_number` IS NULL)
    OR (`payment_method` <> 'CASH' AND `payment_account_number` IS NOT NULL AND `payment_account_number` <> '')
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `hawala_request_receivers` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `request_id` INT NOT NULL,
  `receiver_name` VARCHAR(150) NOT NULL,
  `mobile` VARCHAR(20) NOT NULL,
  `address` VARCHAR(255) DEFAULT NULL,
  `amount` DECIMAL(12,2) NOT NULL,
  -- Migration 044: Riyal entered for this receiver (proof);
  -- amount above is the server-converted Rs. (Riyal x rate).
  `riyal_amount` DECIMAL(12,2) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_hawala_req_recv` (`request_id`),
  CONSTRAINT `fk_hawala_req_recv_req` FOREIGN KEY (`request_id`) REFERENCES `hawala_requests` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_hawala_req_recv_amount` CHECK (`amount` > 0),
  CONSTRAINT `chk_hawala_req_recv_riyal` CHECK (`riyal_amount` IS NULL OR `riyal_amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 32e3. GENERAL UDHAAR (migration 038)
DROP TABLE IF EXISTS `general_loan_repayments`;
DROP TABLE IF EXISTS `general_loans`;
CREATE TABLE `general_loans` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `branch_id` INT NOT NULL,
  `borrower_name` VARCHAR(150) NOT NULL,
  `mobile` VARCHAR(20) DEFAULT NULL,
  `amount` DECIMAL(14,2) NOT NULL,
  `loan_date` DATE NOT NULL,
  `note` VARCHAR(255) DEFAULT NULL,
  `status` ENUM('ACTIVE', 'CLEARED', 'VOID') NOT NULL DEFAULT 'ACTIVE',
  `shift_id` INT DEFAULT NULL,
  `created_by` INT NOT NULL,
  `void_reason` VARCHAR(255) DEFAULT NULL,
  `voided_by` INT DEFAULT NULL,
  `voided_at` DATETIME DEFAULT NULL,
  -- Migration 052: shift whose drawer takes the correcting
  -- cash when this entry is voided after its own shift closed
  -- (original shift when voided while still open; NULL legacy).
  `void_shift_id` INT DEFAULT NULL,
  `idempotency_key` VARCHAR(128) DEFAULT NULL,
  `idempotency_request_hash` CHAR(64) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_general_loans_branch_date` (`branch_id`, `loan_date`),
  INDEX `idx_general_loans_branch_status` (`branch_id`, `status`),
  INDEX `idx_general_loans_shift` (`shift_id`),
  INDEX `idx_general_loans_void_shift` (`void_shift_id`),
  UNIQUE INDEX `uq_general_loans_idempotency` (`idempotency_key`),
  CONSTRAINT `fk_general_loans_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_general_loans_shift` FOREIGN KEY (`shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_general_loans_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_general_loans_voider` FOREIGN KEY (`voided_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_general_loans_void_shift` FOREIGN KEY (`void_shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_general_loans_amount` CHECK (`amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `general_loan_repayments` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `loan_id` INT NOT NULL,
  `branch_id` INT NOT NULL,
  `amount` DECIMAL(14,2) NOT NULL,
  `repay_date` DATE NOT NULL,
  `shift_id` INT DEFAULT NULL,
  `received_by` INT NOT NULL,
  `note` VARCHAR(255) DEFAULT NULL,
  `status` ENUM('ACTIVE', 'VOID') NOT NULL DEFAULT 'ACTIVE',
  `void_reason` VARCHAR(255) DEFAULT NULL,
  `voided_by` INT DEFAULT NULL,
  `voided_at` DATETIME DEFAULT NULL,
  -- Migration 052: shift whose drawer takes the correcting
  -- cash when this entry is voided after its own shift closed
  -- (original shift when voided while still open; NULL legacy).
  `void_shift_id` INT DEFAULT NULL,
  `idempotency_key` VARCHAR(128) DEFAULT NULL,
  `idempotency_request_hash` CHAR(64) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_general_repayments_loan` (`loan_id`, `status`),
  INDEX `idx_general_repayments_branch_date` (`branch_id`, `repay_date`),
  INDEX `idx_general_repayments_shift` (`shift_id`),
  INDEX `idx_general_repayments_void_shift` (`void_shift_id`),
  UNIQUE INDEX `uq_general_repayments_idempotency` (`idempotency_key`),
  CONSTRAINT `fk_general_repayments_loan` FOREIGN KEY (`loan_id`) REFERENCES `general_loans` (`id`),
  CONSTRAINT `fk_general_repayments_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_general_repayments_shift` FOREIGN KEY (`shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_general_repayments_receiver` FOREIGN KEY (`received_by`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_general_repayments_voider` FOREIGN KEY (`voided_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_general_repayments_void_shift` FOREIGN KEY (`void_shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_general_repayments_amount` CHECK (`amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 32g. RIYAL TRANSACTIONS (migrations 043 + 045 auto form-request link
-- + 049 sale cost/profit snapshot, R-03: SOLD rows lock pool
-- moving-average cost/profit at sale time; RECEIVED rows NULL)
DROP TABLE IF EXISTS `riyal_transactions`;
CREATE TABLE `riyal_transactions` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `branch_id` INT NOT NULL,
  `type` ENUM('RECEIVED', 'SOLD') NOT NULL,
  `riyal_amount` DECIMAL(14,2) NOT NULL,
  `rate` DECIMAL(10,4) NOT NULL,
  `rs_amount` DECIMAL(14,2) NOT NULL,
  `avg_cost_rate_snapshot` DECIMAL(10,4) DEFAULT NULL,
  `cost_rs_snapshot` DECIMAL(14,2) DEFAULT NULL,
  `profit_rs_snapshot` DECIMAL(14,2) DEFAULT NULL,
  `txn_date` DATE NOT NULL,
  `note` VARCHAR(255) DEFAULT NULL,
  `source_request_id` INT DEFAULT NULL,
  `source_order_id` INT DEFAULT NULL,
  `status` ENUM('ACTIVE', 'VOID') NOT NULL DEFAULT 'ACTIVE',
  `created_by` INT NOT NULL,
  `void_reason` VARCHAR(255) DEFAULT NULL,
  `voided_by` INT DEFAULT NULL,
  `voided_at` DATETIME DEFAULT NULL,
  `idempotency_key` VARCHAR(128) DEFAULT NULL,
  `idempotency_request_hash` CHAR(64) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_riyal_branch_date` (`branch_id`, `txn_date`),
  INDEX `idx_riyal_branch_type_status` (`branch_id`, `type`, `status`),
  UNIQUE INDEX `uq_riyal_idempotency` (`idempotency_key`),
  UNIQUE INDEX `uq_riyal_source_request` (`source_request_id`),
  INDEX `idx_riyal_source_order` (`source_order_id`),
  CONSTRAINT `fk_riyal_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_riyal_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_riyal_voider` FOREIGN KEY (`voided_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_riyal_source_request` FOREIGN KEY (`source_request_id`) REFERENCES `hawala_requests` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_riyal_source_order` FOREIGN KEY (`source_order_id`) REFERENCES `hawala_orders` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_riyal_amount` CHECK (`riyal_amount` > 0),
  CONSTRAINT `chk_riyal_rate` CHECK (`rate` > 0 AND `rate` <= 1000),
  CONSTRAINT `chk_riyal_rs` CHECK (`rs_amount` > 0),
  CONSTRAINT `chk_riyal_snapshot_shape` CHECK (
    (`type` = 'RECEIVED'
      AND `avg_cost_rate_snapshot` IS NULL
      AND `cost_rs_snapshot` IS NULL
      AND `profit_rs_snapshot` IS NULL)
    OR (`type` = 'SOLD'
      AND ((`avg_cost_rate_snapshot` IS NULL
            AND `cost_rs_snapshot` IS NULL
            AND `profit_rs_snapshot` IS NULL)
        OR (`avg_cost_rate_snapshot` > 0 AND `avg_cost_rate_snapshot` <= 1000
            AND `cost_rs_snapshot` >= 0
            AND `profit_rs_snapshot` IS NOT NULL)))
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- 32f. RATE LIMIT BUCKETS (migration 034, SEC-10)
-- DB-backed fixed-window throttle counters; bucket_key is a SHA-256
-- hash, never a raw IP/user id. Rows are pruned opportunistically.
DROP TABLE IF EXISTS `rate_limit_buckets`;
CREATE TABLE `rate_limit_buckets` (
  `bucket_key` CHAR(64) NOT NULL,
  `window_start` INT UNSIGNED NOT NULL,
  `hit_count` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`bucket_key`),
  INDEX `idx_rate_limit_buckets_window` (`window_start`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 33. SCHEMA MIGRATIONS (Migration tracking)
-- NOTE: Migrations 001-052 are pre-applied in fresh installs: their schema changes
-- are already reflected in the table definitions above and their data changes in
-- seed.sql, so they are recorded here as applied to keep the migrator in sync.
-- DB-03 parity: migration 003's opening-batch INSERT only converts stock that
-- already existed before batch costing (incremental upgrades); a fresh install
-- has no branch_stocks rows at import time, so there is nothing to convert here
-- and no BATCH-INIT rows are created by this file. On incremental databases the
-- INSERT is NOT EXISTS-guarded, so a crash-replay cannot double opening layers.
CREATE TABLE IF NOT EXISTS `schema_migrations` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `migration` VARCHAR(255) NOT NULL UNIQUE,
  `applied_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-statement tracking for the failure-safe migrator (migration 020).
CREATE TABLE IF NOT EXISTS `schema_migration_statements` (
  `migration` VARCHAR(255) NOT NULL,
  `statement_index` INT NOT NULL,
  `statement_hash` CHAR(64) NOT NULL,
  `applied_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`migration`, `statement_index`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `schema_migrations` (`migration`) VALUES
  ('001_create_schema_migrations.sql'),
  ('002_add_allow_negative_stock_setting.sql'),
  ('003_dynamic_costing_and_price_history.sql'),
  ('004_add_batch_selling_prices.sql'),
  ('005_customer_opening_debt_settlement.sql'),
  ('006_payment_reversal.sql'),
  ('007_security_hardening.sql'),
  ('008_checkout_tendered_change.sql'),
  ('009_supplier_ledger_purchase_returns.sql'),
  ('010_expenses_branch.sql'),
  ('011_opening_balances.sql'),
  ('012_batch_sale_allocations.sql'),
  ('013_quotations_branch.sql'),
  ('014_sale_void.sql'),
  ('015_purchase_return_batch.sql'),
  ('016_batch1_critical_fixes.sql'),
  ('017_customer_mobile_unique.sql'),
  ('018_cash_drawer_opening_notes.sql'),
  ('019_partial_allocation_reversals.sql'),
  ('020_major_backend_fixes.sql'),
  ('021_sales_return_profit_reversal.sql'),
  ('022_effective_cogs_cost.sql'),
  ('023_medium_db_hardening.sql'),
  ('024_loading_fee_adjustments_drawer_link.sql'),
  ('025_paint_card_claims.sql'),
  ('026_product_storefront_visibility.sql'),
  ('027_hawala_hundi.sql'),
  ('028_hawala_orders.sql'),
  ('029_hawala_receiver_cnic.sql'),
  ('030_hawala_payment_cnic.sql'),
  ('031_cnic_encryption.sql'),
  ('032_medium_business_money_fixes.sql'),
  ('033_low_backend.sql'),
  ('034_low_security.sql'),
  ('035_low_business.sql'),
  ('036_loading_fee_payments.sql'),
  ('037_hawala_public_form.sql'),
  ('038_general_udhaar.sql'),
  ('039_expense_reversal.sql'),
  ('040_hawala_request_idempotency.sql'),
  ('041_transfer_reversal.sql'),
  ('042_hawala_riyal_rate.sql'),
  ('043_riyal_transactions.sql'),
  ('044_hawala_form_riyal_amount.sql'),
  ('045_riyal_auto_form_request.sql'),
  ('046_hawala_payment_method.sql'),
  ('047_hawala_proof_picture.sql'),
  ('048_admin_passkey_login.sql'),
  ('049_riyal_sale_cost_snapshot.sql'),
  ('050_product_variants.sql'),
  ('051_passkey_revoke_triggers_idempotency_hash.sql'),
  ('052_closed_shift_corrections_z_snapshot.sql')
ON DUPLICATE KEY UPDATE `migration` = `migration`;

SET FOREIGN_KEY_CHECKS = 1;
