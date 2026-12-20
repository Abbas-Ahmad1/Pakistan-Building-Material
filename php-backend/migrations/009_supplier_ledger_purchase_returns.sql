-- Migration 009: Stage D supplier ledger + purchase returns.
-- Mirrors the customer khata architecture (005/006): opening payables,
-- immutable payment/return allocations, advance = payments + return
-- credits minus net allocations. Legacy purchases/payments keep
-- branch_id NULL; no branch or balance is fabricated or backfilled.

ALTER TABLE `purchases`
  ADD COLUMN `branch_id` INT NULL AFTER `supplier_id`,
  ADD COLUMN `returned_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `due_amount`,
  ADD INDEX `idx_purchases_branch_date` (`branch_id`, `purchase_date`, `id`),
  ADD CONSTRAINT `fk_purchases_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`);

ALTER TABLE `supplier_payments`
  ADD COLUMN `branch_id` INT NULL AFTER `supplier_id`,
  ADD COLUMN `shift_id` INT NULL AFTER `branch_id`,
  ADD COLUMN `status` ENUM('COMPLETED', 'REVERSED') NOT NULL DEFAULT 'COMPLETED' AFTER `payment_method`,
  ADD COLUMN `idempotency_key` VARCHAR(128) NULL,
  ADD COLUMN `idempotency_request_hash` CHAR(64) NULL,
  ADD COLUMN `reversed_at` DATETIME NULL,
  ADD COLUMN `reversal_reason` VARCHAR(255) NULL,
  ADD COLUMN `reversed_by` INT NULL,
  ADD COLUMN `reversal_shift_id` INT NULL,
  ADD UNIQUE KEY `uq_sup_payments_idempotency` (`idempotency_key`),
  ADD INDEX `idx_sup_payments_branch_date` (`branch_id`, `payment_date`, `id`),
  ADD INDEX `idx_sup_payments_shift` (`shift_id`),
  ADD INDEX `idx_sup_payments_reversal_shift` (`reversal_shift_id`),
  ADD INDEX `idx_sup_payments_status` (`status`),
  ADD CONSTRAINT `fk_sup_payments_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  ADD CONSTRAINT `fk_sup_payments_shift` FOREIGN KEY (`shift_id`) REFERENCES `cash_drawer_shifts` (`id`),
  ADD CONSTRAINT `fk_sup_payments_reversed_by` FOREIGN KEY (`reversed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_sup_payments_reversal_shift` FOREIGN KEY (`reversal_shift_id`) REFERENCES `cash_drawer_shifts` (`id`),
  ADD CONSTRAINT `chk_sup_payments_idempotency_hash` CHECK (`idempotency_request_hash` IS NULL OR CHAR_LENGTH(`idempotency_request_hash`) = 64),
  ADD CONSTRAINT `chk_sup_payments_reversal` CHECK (
    (`status` = 'COMPLETED' AND `reversed_at` IS NULL AND `reversal_reason` IS NULL)
    OR (`status` = 'REVERSED' AND `reversed_at` IS NOT NULL AND `reversal_reason` IS NOT NULL AND TRIM(`reversal_reason`) <> '')
  );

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
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_purchase_returns_purchase` (`purchase_id`),
  INDEX `idx_purchase_returns_supplier_branch` (`supplier_id`, `branch_id`, `created_at`, `id`),
  CONSTRAINT `fk_purchase_returns_purchase` FOREIGN KEY (`purchase_id`) REFERENCES `purchases` (`id`),
  CONSTRAINT `fk_purchase_returns_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`),
  CONSTRAINT `fk_purchase_returns_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_purchase_returns_created_by` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_purchase_returns_amounts` CHECK (`total_amount` >= 0 AND `credit_applied_amount` >= 0 AND `advance_amount` >= 0 AND `credit_applied_amount` + `advance_amount` = `total_amount`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `purchase_return_items` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `return_id` INT NOT NULL,
  `purchase_item_id` INT NOT NULL,
  `product_id` INT NOT NULL,
  `quantity` DECIMAL(12,2) NOT NULL,
  `unit_cost` DECIMAL(12,2) NOT NULL,
  `line_total` DECIMAL(14,2) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_purchase_return_items_return` (`return_id`),
  INDEX `idx_purchase_return_items_purchase_item` (`purchase_item_id`),
  INDEX `idx_purchase_return_items_product` (`product_id`),
  CONSTRAINT `fk_purchase_return_items_return` FOREIGN KEY (`return_id`) REFERENCES `purchase_returns` (`id`),
  CONSTRAINT `fk_purchase_return_items_purchase_item` FOREIGN KEY (`purchase_item_id`) REFERENCES `purchase_items` (`id`),
  CONSTRAINT `fk_purchase_return_items_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
  CONSTRAINT `chk_purchase_return_items_qty` CHECK (`quantity` > 0 AND `unit_cost` >= 0 AND `line_total` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
  UNIQUE KEY `uq_sup_alloc_reversal_of` (`reversal_of_allocation_id`),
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
