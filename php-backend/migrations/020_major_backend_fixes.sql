-- Migration 020: re-audit major backend fixes (money/security 1-15).
-- One DDL action per statement so the failure-safe migrator can skip
-- an already-applied statement on rerun without losing the rest.
--
-- Idempotency request hashes: a reused key with a different request
-- is a 409 instead of silently replaying another operation. Existing
-- rows keep a NULL hash (nothing fabricated); key reuse against them
-- cannot be verified and is refused with 409.
ALTER TABLE `sales` ADD COLUMN `idempotency_request_hash` CHAR(64) NULL AFTER `idempotency_key`;
ALTER TABLE `sales_returns` ADD COLUMN `idempotency_request_hash` CHAR(64) NULL AFTER `idempotency_key`;
ALTER TABLE `purchases` ADD COLUMN `idempotency_request_hash` CHAR(64) NULL AFTER `idempotency_key`;
ALTER TABLE `purchase_returns` ADD COLUMN `idempotency_request_hash` CHAR(64) NULL AFTER `idempotency_key`;
ALTER TABLE `expenses` ADD COLUMN `idempotency_request_hash` CHAR(64) NULL AFTER `idempotency_key`;
ALTER TABLE `quotations` ADD COLUMN `idempotency_request_hash` CHAR(64) NULL AFTER `idempotency_key`;

-- Bank/card sale return excess is refunded externally (never drawer
-- cash) and must carry the external refund reference.
ALTER TABLE `sales_returns` ADD COLUMN `external_refund_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `cash_refund_amount`;
ALTER TABLE `sales_returns` ADD COLUMN `external_refund_reference` VARCHAR(100) NULL AFTER `external_refund_amount`;
ALTER TABLE `sales_returns` MODIFY COLUMN `refund_type` ENUM('CASH_REFUND', 'LEDGER_ADJUSTMENT', 'MIXED', 'EXTERNAL_REFUND') NOT NULL;

-- Public inquiry spam limits count by IP as well as phone; the IP of
-- a public inquiry is stored for that count (staff quotations keep
-- NULL). Legacy rows keep NULL and are never backfilled.
ALTER TABLE `quotations` ADD COLUMN `source_ip` VARCHAR(45) NULL AFTER `branch_id`;
ALTER TABLE `quotations` ADD INDEX `idx_quotations_source_ip_time` (`source_ip`, `created_at`);
ALTER TABLE `quotations` ADD INDEX `idx_quotations_phone_time` (`customer_phone`, `created_at`);

-- Generic idempotency records for drawer expense, branch transfer,
-- inventory adjustment and sale delivery (no single resource row to
-- carry the key). Claim + response payload commit with the operation.
CREATE TABLE IF NOT EXISTS `idempotency_records` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `scope` VARCHAR(50) NOT NULL,
  `idempotency_key` VARCHAR(128) NOT NULL,
  `request_hash` CHAR(64) NOT NULL,
  `user_id` INT DEFAULT NULL,
  `resource_type` VARCHAR(50) DEFAULT NULL,
  `resource_id` INT DEFAULT NULL,
  `response_json` TEXT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uq_idempotency_scope_key` (`scope`, `idempotency_key`),
  INDEX `idx_idempotency_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Per-statement migration tracking (failure-safe migrator): a rerun
-- after a mid-file failure skips statements already applied instead
-- of dying on the first duplicate column/index.
CREATE TABLE IF NOT EXISTS `schema_migration_statements` (
  `migration` VARCHAR(255) NOT NULL,
  `statement_index` INT NOT NULL,
  `statement_hash` CHAR(64) NOT NULL,
  `applied_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`migration`, `statement_index`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Global (all-IP) login failure counts per account.
ALTER TABLE `login_attempts` ADD INDEX `idx_login_attempts_user_time` (`username`, `attempted_at`);
