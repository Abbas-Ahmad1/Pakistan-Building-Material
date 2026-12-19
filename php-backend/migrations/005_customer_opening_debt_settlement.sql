-- =========================================================================
-- Migration 005: Customer Opening Debt Settlement Schema (Stage 2A)
-- =========================================================================
-- Schema only. No opening balances are backfilled, no existing customer
-- balances are changed, and no original debt date or source reference is
-- invented. Opening receivables are created later through the ADMIN-only
-- endpoint planned for Stage 2B.
--
-- NOTE: The migration runner strips comments and splits statements on
-- semicolons, so the immutable-allocation triggers below intentionally use
-- single-statement SIGNAL bodies with no compound trigger block.

-- 1. Opening receivables: pre-system or manually entered customer debt.
-- original_debt_date stays NULL when the real date is unknown.
-- ordering_date is only the FIFO ordering or cutoff date supplied by the
-- service. It must never be displayed as the original debt date.
CREATE TABLE IF NOT EXISTS `customer_opening_receivables` (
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

-- 2. Immutable payment allocations.
-- Each row targets exactly one sale invoice or one opening receivable.
-- A correction is a new REVERSAL row pointing at the original ALLOCATION
-- row. The unique key on reversal_of_allocation_id allows many NULL values
-- for normal allocations while allowing at most one reversal per original.
-- Advance is not stored in a separate table. It is calculated later as
-- payment amount minus net allocations.
CREATE TABLE IF NOT EXISTS `customer_payment_allocations` (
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
  UNIQUE KEY `uq_payment_alloc_reversal_of` (`reversal_of_allocation_id`),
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

-- 3. Extend customer payments for branch isolation, drawer reconciliation,
-- idempotent retries, and payment reversal state.
-- branch_id and shift_id stay NULL for existing payments. Their real values
-- are unknown, so no branch or shift is fabricated for historical rows.
-- Existing payments default to COMPLETED because the old schema had no
-- reversal marker. The unique idempotency key still allows many NULL rows.
ALTER TABLE `customer_payments`
  ADD COLUMN `branch_id` INT NULL AFTER `customer_id`,
  ADD COLUMN `shift_id` INT NULL AFTER `branch_id`,
  ADD COLUMN `status` ENUM('COMPLETED', 'REVERSED') NOT NULL DEFAULT 'COMPLETED' AFTER `payment_method`,
  ADD COLUMN `idempotency_key` VARCHAR(128) NULL AFTER `received_by`,
  ADD COLUMN `idempotency_request_hash` CHAR(64) NULL AFTER `idempotency_key`,
  ADD COLUMN `reversed_at` DATETIME NULL AFTER `idempotency_request_hash`,
  ADD COLUMN `reversal_reason` VARCHAR(255) NULL AFTER `reversed_at`,
  ADD UNIQUE KEY `uq_cust_payments_idempotency` (`idempotency_key`),
  ADD INDEX `idx_cust_payments_branch_date` (`branch_id`, `payment_date`, `id`),
  ADD INDEX `idx_cust_payments_shift` (`shift_id`),
  ADD INDEX `idx_cust_payments_status` (`status`),
  ADD CONSTRAINT `fk_cust_payments_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  ADD CONSTRAINT `fk_cust_payments_shift` FOREIGN KEY (`shift_id`) REFERENCES `cash_drawer_shifts` (`id`),
  ADD CONSTRAINT `chk_cust_payments_idempotency_hash` CHECK (`idempotency_request_hash` IS NULL OR CHAR_LENGTH(`idempotency_request_hash`) = 64),
  ADD CONSTRAINT `chk_cust_payments_reversal` CHECK (
    (`status` = 'COMPLETED' AND `reversed_at` IS NULL AND `reversal_reason` IS NULL)
    OR (`status` = 'REVERSED' AND `reversed_at` IS NOT NULL AND `reversal_reason` IS NOT NULL AND TRIM(`reversal_reason`) <> '')
  );

-- 4. Allocations are immutable at the database level.
-- Corrections must be inserted as REVERSAL rows, never edited in place.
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
