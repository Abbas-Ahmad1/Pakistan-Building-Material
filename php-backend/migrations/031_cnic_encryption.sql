-- Migration 031: CNIC encryption at rest (SEC-03).
--
-- Hawala receiver CNICs (migrations 029/030) were stored as plain
-- #####-#######-# text in VARCHAR(15), indexed, and therefore also
-- plain in every backup dump. With CNIC_ENCRYPTION_KEY set in
-- php-backend/.env (32 bytes, hex or base64 -- see
-- DEPLOYMENT_CPANEL.md), HawalaController now stores new CNICs as
-- AES-256-GCM ciphertext (enc:v1:<base64>, ~67 characters) via
-- App\Core\CnicCrypto, so the columns must widen first. Legacy
-- plaintext rows stay readable as-is; scripts/encrypt-cnic.php
-- encrypts them in place once the key is set.
--
-- receiver_cnic_hash holds a keyed HMAC-SHA256 of the 13 digits
-- (never a plain hash: 13 digits are brute-forceable), replacing
-- the plaintext CNIC indexes so exact-CNIC lookup stays possible
-- without decrypting rows or indexing identity numbers. It is NULL
-- while no key is configured -- without the key there is nothing
-- safe to store -- and is never returned by the API.
--
-- One DDL action per statement so the failure-safe migrator can
-- resume after any failure; already-applied actions are skipped.
-- Nothing is deleted or rewritten by this migration: widening a
-- VARCHAR and adding nullable columns preserves every row.

ALTER TABLE `hawala_order_receivers` MODIFY COLUMN `receiver_cnic` VARCHAR(255) DEFAULT NULL;
ALTER TABLE `hawala_order_receivers` ADD COLUMN `receiver_cnic_hash` CHAR(64) DEFAULT NULL AFTER `receiver_cnic`;
ALTER TABLE `hawala_order_receivers` ADD INDEX `idx_hawala_receivers_cnic_hash` (`receiver_cnic_hash`);
ALTER TABLE `hawala_order_receivers` DROP INDEX `idx_hawala_receivers_cnic`;

ALTER TABLE `hawala_payments` MODIFY COLUMN `receiver_cnic` VARCHAR(255) DEFAULT NULL;
ALTER TABLE `hawala_payments` ADD COLUMN `receiver_cnic_hash` CHAR(64) DEFAULT NULL AFTER `receiver_cnic`;
ALTER TABLE `hawala_payments` ADD INDEX `idx_hawala_payments_cnic_hash` (`receiver_cnic_hash`);
ALTER TABLE `hawala_payments` DROP INDEX `idx_hawala_payments_cnic`;
