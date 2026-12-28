-- Migration 028: Hawala Hundi orders with receiver checklist.
--
-- An order arrives, e.g. Rs. 200,000 for 4 people at Rs. 50,000
-- each. The admin adds the order with every receiver (name, mobile,
-- address, amount). Each receiver starts PENDING (unchecked). When
-- the shop hands that person the cash, the admin ticks the checkbox:
-- the receiver becomes PAID, keyed to the signed-in user's OPEN
-- drawer shift, so the Z-report expected cash drops by the amount
-- (CashDrawerController drawerCashMetrics counts PAID rows keyed to
-- the shift, like hawala_payments). Unticking (ADMIN only, shift
-- still OPEN) flips back to PENDING and reverses the drawer term.
--
-- total_amount is computed server-side as the sum of receiver
-- amounts. Summary total_paid_out = ACTIVE hawala_payments + PAID
-- order receivers, so the client balance/receivable stays correct.
-- Voiding an order (ADMIN only) is refused once any receiver is
-- PAID; its PENDING receivers become VOID with it.

CREATE TABLE IF NOT EXISTS `hawala_orders` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `branch_id` INT NOT NULL,
  `sender_name` VARCHAR(150) NOT NULL,
  `total_amount` DECIMAL(12,2) NOT NULL,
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
  CONSTRAINT `chk_hawala_orders_total` CHECK (`total_amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `hawala_order_receivers` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `order_id` INT NOT NULL,
  `branch_id` INT NOT NULL,
  `shift_id` INT DEFAULT NULL,
  `receiver_name` VARCHAR(150) NOT NULL,
  `receiver_mobile` VARCHAR(20) NOT NULL,
  `receiver_address` VARCHAR(255) DEFAULT NULL,
  `amount` DECIMAL(12,2) NOT NULL,
  `status` ENUM('PENDING', 'PAID', 'VOID') NOT NULL DEFAULT 'PENDING',
  `paid_at` DATETIME DEFAULT NULL,
  `paid_by` INT DEFAULT NULL,
  `created_by` INT NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_hawala_receivers_order` (`order_id`),
  INDEX `idx_hawala_receivers_branch_status` (`branch_id`, `status`),
  INDEX `idx_hawala_receivers_shift` (`shift_id`),
  CONSTRAINT `fk_hawala_receivers_order` FOREIGN KEY (`order_id`) REFERENCES `hawala_orders` (`id`),
  CONSTRAINT `fk_hawala_receivers_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_hawala_receivers_shift` FOREIGN KEY (`shift_id`) REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_hawala_receivers_payer` FOREIGN KEY (`paid_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_hawala_receivers_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`),
  CONSTRAINT `chk_hawala_receivers_amount` CHECK (`amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
