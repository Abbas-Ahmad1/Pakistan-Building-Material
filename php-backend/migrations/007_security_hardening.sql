-- Migration 007: Security hardening
-- 1. login_attempts table for login rate limiting (username + IP lockout).
-- 2. Existing sessions are revoked: session tokens are now stored as
--    SHA-256 hashes, so pre-existing plaintext-token sessions must not
--    remain valid. Users simply sign in again.

CREATE TABLE IF NOT EXISTS `login_attempts` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `username` VARCHAR(191) NOT NULL,
  `ip_address` VARCHAR(45) NOT NULL,
  `success` TINYINT(1) NOT NULL DEFAULT 0,
  `attempted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_login_attempts_user_ip_time` (`username`, `ip_address`, `attempted_at`),
  INDEX `idx_login_attempts_time` (`attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELETE FROM `user_sessions`;
