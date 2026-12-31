-- Migration 037: Hawala public form (private link + PIN).
-- Saudi client submits receivers; entry lands PENDING, ADMIN approves
-- into existing hawala_orders. Token/PIN stored as hashes only.
CREATE TABLE IF NOT EXISTS `hawala_form_links` (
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

CREATE TABLE IF NOT EXISTS `hawala_requests` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `link_id` INT NOT NULL,
  `branch_id` INT NOT NULL,
  `sender_name` VARCHAR(150) NOT NULL,
  `sender_mobile` VARCHAR(20) NOT NULL,
  `total_amount` DECIMAL(12,2) NOT NULL,
  `note` VARCHAR(255) DEFAULT NULL,
  `status` ENUM('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING',
  `reviewed_by` INT DEFAULT NULL,
  `reviewed_at` DATETIME DEFAULT NULL,
  `reject_reason` VARCHAR(255) DEFAULT NULL,
  `approved_order_id` INT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_hawala_req_branch_status` (`branch_id`, `status`),
  INDEX `idx_hawala_req_link_date` (`link_id`, `created_at`),
  CONSTRAINT `fk_hawala_req_link` FOREIGN KEY (`link_id`) REFERENCES `hawala_form_links` (`id`),
  CONSTRAINT `fk_hawala_req_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`),
  CONSTRAINT `fk_hawala_req_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_hawala_req_order` FOREIGN KEY (`approved_order_id`) REFERENCES `hawala_orders` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_hawala_req_total` CHECK (`total_amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `hawala_request_receivers` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `request_id` INT NOT NULL,
  `receiver_name` VARCHAR(150) NOT NULL,
  `mobile` VARCHAR(20) NOT NULL,
  `address` VARCHAR(255) DEFAULT NULL,
  `amount` DECIMAL(12,2) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_hawala_req_recv` (`request_id`),
  CONSTRAINT `fk_hawala_req_recv_req` FOREIGN KEY (`request_id`) REFERENCES `hawala_requests` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_hawala_req_recv_amount` CHECK (`amount` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Approved form requests copy the sender mobile onto the order.
-- Nullable: manually created orders have no sender mobile.
ALTER TABLE `hawala_orders` ADD COLUMN `sender_mobile` VARCHAR(20) DEFAULT NULL AFTER `sender_name`;
