-- Migration 036: Loading / Unloading (mazdoor fee) payments.
--
-- The loading fee on a bill (sales.loading_fee) is paid by the
-- customer but belongs to the mazdoor (labourer): it is an amanat
-- the shop holds, NOT shop income. Collected fees are read from
-- sales.loading_fee (non-void sales); this table records cash paid
-- out to the mazdoor from the signed-in user's OPEN drawer shift,
-- so DrawerCashHelper counts ACTIVE rows as drawer cash-out.
-- Voiding (ADMIN only, shift still OPEN) flips status to VOID and
-- the drawer term drops out; a closed shift is never rewritten.
--
-- Balance payable = collected fees - ACTIVE mazdoor payments,
-- computed on read per branch; the controller locks the branch
-- row so two payments cannot overpay the balance concurrently.
--
-- Profit note: sales.gross_profit still stores grand_total - cogs
-- (fee included) for reconciliation; every profit READ subtracts
-- loading_fee so the fee never counts as shop profit. No data
-- rewrite here, so re-running this migration is harmless.

CREATE TABLE IF NOT EXISTS `loading_fee_payments` (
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
  `idempotency_key` VARCHAR(128) DEFAULT NULL,
  `idempotency_request_hash` CHAR(64) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_loading_payments_branch_date` (`branch_id`, `payment_date`),
  INDEX `idx_loading_payments_branch_status` (`branch_id`, `status`),
  INDEX `idx_loading_payments_shift` (`shift_id`),
  UNIQUE INDEX `uq_loading_payments_idempotency` (`idempotency_key`),
  CONSTRAINT `fk_loading_payments_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_loading_payments_shift` FOREIGN KEY (`shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_loading_payments_payer` FOREIGN KEY (`paid_by`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_loading_payments_voider` FOREIGN KEY (`voided_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_loading_payments_amount` CHECK (`amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
