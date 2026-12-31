-- Migration 043: Riyal received / sold + profit (Abbas, 2026-12-31).
--
-- The shop receives Saudi Riyal (collected by the assistant) and
-- later sells it here. Example: Riyal taken at Rs. 73, sold at
-- Rs. 74 — the Rs. 1 difference is the shop's Riyal profit, which
-- was recorded nowhere before. Each entry is RECEIVED or SOLD with
-- the Riyal amount and the Rs. per Riyal rate; rs_amount is
-- computed server-side (riyal_amount x rate).
--
-- Profit method (RiyalController): weighted average cost of all
-- ACTIVE received Riyal. Sold profit = sold Rs. - sold Riyal x
-- average cost rate. Selling more Riyal than the ACTIVE balance
-- is blocked. ADMIN only. This table does NOT touch the cash
-- drawer: how Riyal sale cash enters the drawer is an owner
-- decision not yet made, so no shift link is recorded.

CREATE TABLE IF NOT EXISTS `riyal_transactions` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `branch_id` INT NOT NULL,
  `type` ENUM('RECEIVED', 'SOLD') NOT NULL,
  `riyal_amount` DECIMAL(14,2) NOT NULL,
  `rate` DECIMAL(10,4) NOT NULL,
  `rs_amount` DECIMAL(14,2) NOT NULL,
  `txn_date` DATE NOT NULL,
  `note` VARCHAR(255) DEFAULT NULL,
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
  CONSTRAINT `fk_riyal_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_riyal_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_riyal_voider` FOREIGN KEY (`voided_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_riyal_amount` CHECK (`riyal_amount` > 0),
  CONSTRAINT `chk_riyal_rate` CHECK (`rate` > 0 AND `rate` <= 1000),
  CONSTRAINT `chk_riyal_rs` CHECK (`rs_amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
