-- Migration 034: LOW security fixes (2026-12-29 audit, SEC-10).
-- DB-backed rate-limit counters replace shared-temp files: shared
-- across PHP workers, not readable/resettable by other tenants of
-- the system temp directory. Code falls back to a private
-- php-backend/storage directory until this migration has run, and
-- auth-sensitive buckets (login, setup-status) fail closed when no
-- counter store works. bucket_key is a SHA-256 hash of the bucket
-- name (which contains an IP / user id), never the raw value.

CREATE TABLE IF NOT EXISTS `rate_limit_buckets` (
  `bucket_key` CHAR(64) NOT NULL,
  `window_start` INT UNSIGNED NOT NULL,
  `hit_count` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`bucket_key`),
  INDEX `idx_rate_limit_buckets_window` (`window_start`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
