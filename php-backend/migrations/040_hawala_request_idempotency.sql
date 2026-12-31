-- Migration 040: hawala public-form request idempotency (M-06,
-- 2026-12-31 master audit Batch C).
--
-- The public form now sends an idempotency key with each submit
-- (generated once per form mount, regenerated after success), so
-- a double-tap or a retried submit after a network drop returns
-- the original request instead of creating a second PENDING row
-- the shop might approve and pay twice. The unique index is
-- scoped per form link; NULL keys (old cached forms that send
-- none) never collide, since MySQL/MariaDB allow many NULLs in a
-- unique index.
--
-- Deploy order: run this migration with (or before) the Batch C
-- code. The code tolerates the column being absent (submits work
-- without dedupe) so code-first deployment does not break the
-- form, but dedupe only starts once this has run.

ALTER TABLE `hawala_requests`
  ADD COLUMN `idempotency_key` VARCHAR(64) DEFAULT NULL AFTER `note`,
  ADD UNIQUE INDEX `uq_hawala_req_link_idempotency` (`link_id`, `idempotency_key`);
