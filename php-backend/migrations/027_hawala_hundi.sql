-- Migration 027: Hawala Hundi.
--
-- A person in Saudi Arabia sends money through the hawala operator
-- (the client); the shop pays that person's receiver/family here out
-- of shop cash. The client later settles with the shop, or keeps
-- advance money with the shop to pay people from.
--
-- hawala_payments: one row per payout to a receiver. Cash always
-- comes from the signed-in user's OPEN drawer shift (shift_id), so
-- the Z-report expected cash drops by the payout (CashDrawerController
-- drawerCashMetrics counts ACTIVE rows keyed to the shift). Voiding
-- (ADMIN only, shift still OPEN) flips status to VOID and the drawer
-- term drops out again; a closed shift is never rewritten.
--
-- hawala_client_funds: money received from the client. ADVANCE =
-- client money kept with the shop in advance; SETTLEMENT = client
-- sent money after payments were made. Cash goes into the open
-- shift; Bank never touches the drawer.
--
-- Client balance = advance + settlement - ACTIVE payments.
-- Positive = client money still with the shop.
-- Negative = shop receivable from the client.

CREATE TABLE IF NOT EXISTS `hawala_payments` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `branch_id` INT NOT NULL,
  `shift_id` INT DEFAULT NULL,
  `sender_name` VARCHAR(150) NOT NULL,
  `receiver_name` VARCHAR(150) NOT NULL,
  `receiver_mobile` VARCHAR(20) NOT NULL,
  `amount` DECIMAL(12,2) NOT NULL,
  `payment_date` DATE NOT NULL,
  `status` ENUM('ACTIVE', 'VOID') NOT NULL DEFAULT 'ACTIVE',
  `void_reason` VARCHAR(255) DEFAULT NULL,
  `voided_by` INT DEFAULT NULL,
  `voided_at` DATETIME DEFAULT NULL,
  `note` VARCHAR(255) DEFAULT NULL,
  `created_by` INT NOT NULL,
  `idempotency_key` VARCHAR(128) DEFAULT NULL,
  `idempotency_request_hash` CHAR(64) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_hawala_payments_branch_date` (`branch_id`, `payment_date`),
  INDEX `idx_hawala_payments_status` (`status`),
  INDEX `idx_hawala_payments_shift` (`shift_id`),
  UNIQUE INDEX `uq_hawala_payments_idempotency` (`idempotency_key`),
  CONSTRAINT `fk_hawala_payments_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_hawala_payments_shift` FOREIGN KEY (`shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_hawala_payments_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_hawala_payments_voider` FOREIGN KEY (`voided_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_hawala_payments_amount` CHECK (`amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `hawala_client_funds` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `branch_id` INT NOT NULL,
  `shift_id` INT DEFAULT NULL,
  `type` ENUM('ADVANCE', 'SETTLEMENT') NOT NULL,
  `amount` DECIMAL(12,2) NOT NULL,
  `method` ENUM('Cash', 'Bank') NOT NULL DEFAULT 'Cash',
  `fund_date` DATE NOT NULL,
  `note` VARCHAR(255) DEFAULT NULL,
  `created_by` INT NOT NULL,
  `idempotency_key` VARCHAR(128) DEFAULT NULL,
  `idempotency_request_hash` CHAR(64) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_hawala_funds_branch_date` (`branch_id`, `fund_date`),
  INDEX `idx_hawala_funds_type` (`type`),
  INDEX `idx_hawala_funds_shift` (`shift_id`),
  UNIQUE INDEX `uq_hawala_funds_idempotency` (`idempotency_key`),
  CONSTRAINT `fk_hawala_funds_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_hawala_funds_shift` FOREIGN KEY (`shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_hawala_funds_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  CONSTRAINT `chk_hawala_funds_amount` CHECK (`amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
