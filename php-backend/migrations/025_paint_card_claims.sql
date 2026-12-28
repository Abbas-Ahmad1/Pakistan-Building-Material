-- Migration 025: Paint Card Claims.
--
-- Paint companies put prize cards (Rs. 100/150/200) inside paint
-- cans. The painter/customer returns the card to the shop, the shop
-- pays cash out of the drawer, and later claims the money back from
-- the company/supplier. It is a receivable from the supplier, not a
-- shop expense, so it never goes through `expenses`.
--
-- paint_card_returns: one row per card paid out. Cash always comes
-- from the signed-in user's OPEN drawer shift (shift_id), so the
-- Z-report expected cash drops by the payout (CashDrawerController
-- drawerCashMetrics counts ACTIVE rows keyed to the shift). Voiding
-- (ADMIN only, shift still OPEN) flips status to VOID and the drawer
-- term drops out again; a closed shift is never rewritten.
-- card_number is optional; when given it must be unique per supplier
-- among ACTIVE rows. MySQL/MariaDB unique indexes treat NULLs as
-- distinct, and the generated column below turns VOID rows' numbers
-- back to NULL so a voided card can be re-entered. The controller
-- also checks first for a friendly 409 message.
--
-- paint_card_claim_settlements: money received back from the
-- supplier (Cash into the open shift / Bank / Adjusted in Purchase
-- Bill). Outstanding claim per supplier = ACTIVE returns total -
-- settlements total, computed on read; settlement insert locks the
-- supplier row so two settlements cannot over-claim concurrently.

CREATE TABLE IF NOT EXISTS `paint_card_returns` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `supplier_id` INT NOT NULL,
  `branch_id` INT NOT NULL,
  `shift_id` INT DEFAULT NULL,
  `card_amount` DECIMAL(12,2) NOT NULL,
  `card_number` VARCHAR(100) DEFAULT NULL,
  `paid_to_name` VARCHAR(150) NOT NULL,
  `paid_to_mobile` VARCHAR(20) NOT NULL,
  `return_date` DATE NOT NULL,
  `status` ENUM('ACTIVE', 'VOID') NOT NULL DEFAULT 'ACTIVE',
  `active_card_number` VARCHAR(100) GENERATED ALWAYS AS (IF(`status` = 'ACTIVE', `card_number`, NULL)) STORED,
  `void_reason` VARCHAR(255) DEFAULT NULL,
  `voided_by` INT DEFAULT NULL,
  `voided_at` DATETIME DEFAULT NULL,
  `created_by` INT NOT NULL,
  `idempotency_key` VARCHAR(128) DEFAULT NULL,
  `idempotency_request_hash` CHAR(64) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_paint_returns_supplier` (`supplier_id`, `status`),
  INDEX `idx_paint_returns_branch_date` (`branch_id`, `return_date`),
  INDEX `idx_paint_returns_shift` (`shift_id`),
  UNIQUE INDEX `uq_paint_returns_supplier_card` (`supplier_id`, `active_card_number`),
  UNIQUE INDEX `uq_paint_returns_idempotency` (`idempotency_key`),
  CONSTRAINT `fk_paint_returns_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`),
  CONSTRAINT `fk_paint_returns_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_paint_returns_shift` FOREIGN KEY (`shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_paint_returns_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_paint_returns_voider` FOREIGN KEY (`voided_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_paint_returns_amount` CHECK (`card_amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `paint_card_claim_settlements` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `supplier_id` INT NOT NULL,
  `branch_id` INT NOT NULL,
  `shift_id` INT DEFAULT NULL,
  `amount` DECIMAL(12,2) NOT NULL,
  `method` ENUM('Cash', 'Bank', 'Adjusted in Purchase Bill') NOT NULL DEFAULT 'Cash',
  `settlement_date` DATE NOT NULL,
  `note` VARCHAR(255) DEFAULT NULL,
  `created_by` INT NOT NULL,
  `idempotency_key` VARCHAR(128) DEFAULT NULL,
  `idempotency_request_hash` CHAR(64) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_paint_settlements_supplier` (`supplier_id`, `settlement_date`),
  INDEX `idx_paint_settlements_branch_date` (`branch_id`, `settlement_date`),
  INDEX `idx_paint_settlements_shift` (`shift_id`),
  UNIQUE INDEX `uq_paint_settlements_idempotency` (`idempotency_key`),
  CONSTRAINT `fk_paint_settlements_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`id`),
  CONSTRAINT `fk_paint_settlements_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_paint_settlements_shift` FOREIGN KEY (`shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_paint_settlements_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  CONSTRAINT `chk_paint_settlements_amount` CHECK (`amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
