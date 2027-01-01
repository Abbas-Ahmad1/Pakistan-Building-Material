-- Migration 047: optional proof picture on the Hawala form
-- (Abbas, 2027-01-01).
--
-- The Saudi assistant may OPTIONALLY attach one proof picture
-- (screenshot/photo of the payment) to a form request. It is
-- never required: a request without a picture works exactly as
-- before. Only JPG/PNG/WEBP up to 5MB are accepted, verified
-- server-side by MIME + image header and re-encoded through GD
-- (metadata stripped) before storage, same as product uploads.
--
-- The file itself is stored under php-backend/uploads/proofs/
-- with a random unguessable name and a deny-all .htaccess in
-- that directory: it is NOT a public product image. The only
-- way to view it is the ADMIN-only authenticated endpoints
-- GET /api/hawala/requests/{id}/proof and
-- GET /api/hawala/orders/{id}/proof. Cashiers cannot view it.
-- These columns hold only the stored filename + MIME type;
-- approval copies them from the request onto the order.
--
-- Deploy order: run with (or before) the code. The code probes
-- for these columns: submits without a picture still work
-- before the migration, but a submit WITH a picture is refused
-- with a clear 409 instead of silently dropping the proof.
-- App does not auto-run migrations.

ALTER TABLE `hawala_requests`
  ADD COLUMN `proof_filename` VARCHAR(128) DEFAULT NULL AFTER `payment_account_number`,
  ADD COLUMN `proof_mime` VARCHAR(32) DEFAULT NULL AFTER `proof_filename`;

ALTER TABLE `hawala_orders`
  ADD COLUMN `proof_filename` VARCHAR(128) DEFAULT NULL AFTER `payment_account_number`,
  ADD COLUMN `proof_mime` VARCHAR(32) DEFAULT NULL AFTER `proof_filename`;
