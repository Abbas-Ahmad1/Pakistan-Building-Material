-- Migration 011: Stage F opening cash/bank balances per branch.
-- One auditable opening figure per branch + account type, recorded at
-- fresh start from the physical register. Informational in reports;
-- never part of daily net cash movement.

CREATE TABLE IF NOT EXISTS `opening_balances` (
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
  CONSTRAINT `fk_opening_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_opening_user` FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
