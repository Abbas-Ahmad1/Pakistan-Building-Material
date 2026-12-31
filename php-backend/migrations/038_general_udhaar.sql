-- Migration 038: General Udhaar (general cash loans).
--
-- A relative or acquaintance takes cash from the shop as a general
-- loan (NOT goods khata): the shop hands over cash from the ADMIN's
-- OPEN drawer shift and the money comes back later, in full or in
-- parts. It is neither a sale nor an expense nor profit: it is a
-- receivable. DrawerCashHelper counts ACTIVE/CLEARED loans as
-- drawer cash-out and ACTIVE repayments as drawer cash-in, keyed
-- to the shift that physically moved the cash.
--
-- ADMIN only (enforced in GeneralUdhaarController): this is the
-- owner's money going out on personal trust, not a cashier task.
-- Voiding a loan or a repayment is refused once its shift is
-- closed, mirroring Paint Cards / Hawala / Loading, so a closed
-- Z-report is never rewritten. A loan auto-clears (status CLEARED)
-- when ACTIVE repayments cover the full amount; voiding a
-- repayment on a cleared loan reopens it (status back to ACTIVE).

CREATE TABLE IF NOT EXISTS `general_loans` (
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
  `idempotency_key` VARCHAR(128) DEFAULT NULL,
  `idempotency_request_hash` CHAR(64) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_general_loans_branch_date` (`branch_id`, `loan_date`),
  INDEX `idx_general_loans_branch_status` (`branch_id`, `status`),
  INDEX `idx_general_loans_shift` (`shift_id`),
  UNIQUE INDEX `uq_general_loans_idempotency` (`idempotency_key`),
  CONSTRAINT `fk_general_loans_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_general_loans_shift` FOREIGN KEY (`shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_general_loans_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_general_loans_voider` FOREIGN KEY (`voided_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_general_loans_amount` CHECK (`amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `general_loan_repayments` (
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
  `idempotency_key` VARCHAR(128) DEFAULT NULL,
  `idempotency_request_hash` CHAR(64) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_general_repayments_loan` (`loan_id`, `status`),
  INDEX `idx_general_repayments_branch_date` (`branch_id`, `repay_date`),
  INDEX `idx_general_repayments_shift` (`shift_id`),
  UNIQUE INDEX `uq_general_repayments_idempotency` (`idempotency_key`),
  CONSTRAINT `fk_general_repayments_loan` FOREIGN KEY (`loan_id`) REFERENCES `general_loans` (`id`),
  CONSTRAINT `fk_general_repayments_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_general_repayments_shift` FOREIGN KEY (`shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_general_repayments_receiver` FOREIGN KEY (`received_by`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_general_repayments_voider` FOREIGN KEY (`voided_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_general_repayments_amount` CHECK (`amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
