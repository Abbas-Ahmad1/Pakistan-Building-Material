-- Migration 045: auto Riyal Received on Hawala form approval
-- (Abbas/client, 2026-12-31).
--
-- When ADMIN approves a Saudi assistant form request that carries
-- a Riyal amount + rate, the shop has received that Riyal, so a
-- RECEIVED riyal_transactions row is created automatically in the
-- approval transaction (selling stays a manual entry). These
-- columns link the auto row to its source request/order; the
-- UNIQUE index on source_request_id makes a duplicate auto row
-- for one request impossible at the DB level (NULLs never collide,
-- so manual entries are unaffected). The deterministic
-- idempotency_key 'hawala-form-request-<id>' is a second guard.
--
-- Deploy order: run with (or before) the code. The code probes for
-- these columns, so code-first deployment still auto-records via
-- the idempotency key; only the explicit link columns wait for
-- this migration. App does not auto-run migrations.

ALTER TABLE `riyal_transactions`
  ADD COLUMN `source_request_id` INT DEFAULT NULL AFTER `note`,
  ADD COLUMN `source_order_id` INT DEFAULT NULL AFTER `source_request_id`,
  ADD UNIQUE INDEX `uq_riyal_source_request` (`source_request_id`),
  ADD INDEX `idx_riyal_source_order` (`source_order_id`),
  ADD CONSTRAINT `fk_riyal_source_request` FOREIGN KEY (`source_request_id`) REFERENCES `hawala_requests` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_riyal_source_order` FOREIGN KEY (`source_order_id`) REFERENCES `hawala_orders` (`id`) ON DELETE SET NULL;
