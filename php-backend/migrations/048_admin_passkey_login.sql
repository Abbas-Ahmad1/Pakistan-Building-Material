-- Migration 048: ADMIN-only fingerprint / passkey (WebAuthn) login
-- (Abbas, 2027-01-01).
--
-- The ADMIN may register a platform passkey (phone/laptop
-- fingerprint) after password login and then sign in with the
-- fingerprint instead of typing the password. Cashier accounts
-- can never register or use a passkey (enforced server-side);
-- password login stays as the fallback for everyone.
--
-- passkey_credentials holds one row per registered device: the
-- credential id (base64url), the COSE public key converted to
-- PEM, the authenticator sign count (clone detection) and a
-- device label. No private key material ever reaches the server;
-- the fingerprint itself never leaves the device.
--
-- passkey_challenges holds single-use ceremony challenges
-- (5-minute expiry, deleted when consumed) so a captured
-- assertion cannot be replayed.
--
-- Deploy order: run with (or before) the code. The code probes
-- for these tables: before the migration the fingerprint
-- endpoints answer a clear 409 and password login is unaffected.
-- App does not auto-run migrations.

CREATE TABLE IF NOT EXISTS `passkey_credentials` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT NOT NULL,
  `credential_id` VARCHAR(512) NOT NULL,
  `public_key_pem` TEXT NOT NULL,
  `sign_count` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `device_name` VARCHAR(100) NOT NULL DEFAULT 'This device',
  `transports` VARCHAR(100) DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_used_at` DATETIME DEFAULT NULL,
  UNIQUE INDEX `uq_passkey_credential` (`credential_id`),
  INDEX `idx_passkey_user` (`user_id`),
  CONSTRAINT `fk_passkey_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `passkey_challenges` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `challenge_hash` CHAR(64) NOT NULL,
  `purpose` ENUM('register','login') NOT NULL,
  `user_id` INT DEFAULT NULL,
  `expires_at` DATETIME NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE INDEX `uq_passkey_challenge` (`challenge_hash`),
  INDEX `idx_passkey_challenge_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
