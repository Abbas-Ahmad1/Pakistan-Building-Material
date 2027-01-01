-- Migration 051: passkey/session revoke triggers on users +
-- hawala_requests.idempotency_payload_hash (B-03, B-05).
--
-- Fresh installs (database.sql) already carry all of this; this
-- file brings an EXISTING database to the same shape. Run it
-- after 048 (passkey tables) and 040 (hawala idempotency key).
-- The app does not auto-run migrations: run it via
-- migrate_schema.php or by hand in phpMyAdmin. It is safe to
-- re-run by hand: the triggers are dropped and recreated with
-- the identical definition, the column/CHECK additions are
-- guarded by information_schema probes (ADD COLUMN IF NOT
-- EXISTS is MariaDB-only, so it is not used), and the ledger
-- insert is ON DUPLICATE KEY. Works on MariaDB and MySQL 8.
--
-- B-03: a password reset/change, role change (demotion or
-- promotion) or status change (deactivate or reactivate)
-- deletes the user's passkey credentials/challenges at the
-- database level, whichever code path made the update, so a
-- fingerprint registered before it can never be resurrected.
-- The password condition requires the OLD hash to already be
-- at the current bcrypt cost ($2y$12$): a cost-upgrade rehash
-- of the same password at login (old cost < 12) is not a
-- password change and must not wipe devices. Role/status
-- changes also delete sessions here; password changes revoke
-- sessions in the controllers (all on admin reset, other
-- sessions on self change, so the just-proven current session
-- is not killed). The controllers also purge on admin
-- reset/role/status change, self change, proven login and
-- passkey login as defence in depth.
--
-- B-05: idempotency_payload_hash is the SHA-256 of the
-- canonical validated public-form payload (PIN never
-- included) bound to the idempotency key: same key +
-- different payload is a 409, not a silent replay of the
-- first request. NULL for pre-051 rows and keyless submits;
-- the CHECK only pins the shape (NULL or exactly 64 chars),
-- matching database.sql.

DROP TRIGGER IF EXISTS `trg_users_passkey_revoke`;
CREATE TRIGGER `trg_users_passkey_revoke`
AFTER UPDATE ON `users`
FOR EACH ROW
DELETE FROM `passkey_credentials`
 WHERE `user_id` = OLD.`id`
   AND ((OLD.`password_hash` <> NEW.`password_hash` AND OLD.`password_hash` LIKE '$2y$12$%')
        OR OLD.`role_id` <> NEW.`role_id`
        OR OLD.`status` <> NEW.`status`);

DROP TRIGGER IF EXISTS `trg_users_passkey_challenge_revoke`;
CREATE TRIGGER `trg_users_passkey_challenge_revoke`
AFTER UPDATE ON `users`
FOR EACH ROW
DELETE FROM `passkey_challenges`
 WHERE `user_id` = OLD.`id`
   AND ((OLD.`password_hash` <> NEW.`password_hash` AND OLD.`password_hash` LIKE '$2y$12$%')
        OR OLD.`role_id` <> NEW.`role_id`
        OR OLD.`status` <> NEW.`status`);

DROP TRIGGER IF EXISTS `trg_users_session_revoke`;
CREATE TRIGGER `trg_users_session_revoke`
AFTER UPDATE ON `users`
FOR EACH ROW
DELETE FROM `user_sessions`
 WHERE `user_id` = OLD.`id`
   AND (OLD.`role_id` <> NEW.`role_id` OR OLD.`status` <> NEW.`status`);

SET @col_exists_051 = (
  SELECT COUNT(*) FROM `information_schema`.`COLUMNS`
  WHERE `TABLE_SCHEMA` = DATABASE()
    AND `TABLE_NAME` = 'hawala_requests'
    AND `COLUMN_NAME` = 'idempotency_payload_hash'
);
SET @sql_051 = IF(
  @col_exists_051 = 0,
  'ALTER TABLE `hawala_requests` ADD COLUMN `idempotency_payload_hash` CHAR(64) DEFAULT NULL AFTER `idempotency_key`',
  'SELECT 1'
);
PREPARE `stmt_051_hash_col` FROM @sql_051;
EXECUTE `stmt_051_hash_col`;
DEALLOCATE PREPARE `stmt_051_hash_col`;

SET @chk_exists_051 = (
  SELECT COUNT(*) FROM `information_schema`.`TABLE_CONSTRAINTS`
  WHERE `CONSTRAINT_SCHEMA` = DATABASE()
    AND `TABLE_NAME` = 'hawala_requests'
    AND `CONSTRAINT_NAME` = 'chk_hawala_req_idempotency_hash'
    AND `CONSTRAINT_TYPE` = 'CHECK'
);
SET @sql_051 = IF(
  @chk_exists_051 = 0,
  'ALTER TABLE `hawala_requests` ADD CONSTRAINT `chk_hawala_req_idempotency_hash` CHECK (`idempotency_payload_hash` IS NULL OR CHAR_LENGTH(`idempotency_payload_hash`) = 64)',
  'SELECT 1'
);
PREPARE `stmt_051_hash_chk` FROM @sql_051;
EXECUTE `stmt_051_hash_chk`;
DEALLOCATE PREPARE `stmt_051_hash_chk`;

-- Ledger row, so a manual phpMyAdmin run is recorded exactly
-- like a migrate_schema.php run (which inserts the same row
-- again, harmlessly, via ON DUPLICATE KEY).
CREATE TABLE IF NOT EXISTS `schema_migrations` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `migration` VARCHAR(255) NOT NULL UNIQUE,
  `applied_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `schema_migrations` (`migration`)
VALUES ('051_passkey_revoke_triggers_idempotency_hash.sql')
ON DUPLICATE KEY UPDATE `migration` = `migration`;
