-- Migration 046: Hawala form request-level payment method
-- (Abbas, 2027-01-01).
--
-- The Saudi assistant form gains ONE payment-method section for
-- the whole request: Cash / Bank Account / JazzCash / Easypaisa.
-- Cash needs no number; the other three require an account
-- number (validated server-side: bank IBAN/account digits,
-- JazzCash/Easypaisa PK mobile 03xxxxxxxxx). ADMIN approval
-- copies method + number onto the hawala order. Existing
-- requests/orders default to Cash with no number.
--
-- Deploy order: run with (or before) the code. The code probes
-- for these columns: Cash submits/approvals still work before
-- the migration, but a non-cash submit is refused with a clear
-- 409 instead of silently losing the account number. App does
-- not auto-run migrations.

ALTER TABLE `hawala_requests`
  ADD COLUMN `payment_method` ENUM('CASH','BANK','JAZZCASH','EASYPAISA') NOT NULL DEFAULT 'CASH' AFTER `riyal_total`,
  ADD COLUMN `payment_account_number` VARCHAR(64) DEFAULT NULL AFTER `payment_method`,
  ADD CONSTRAINT `chk_hawala_req_payment_account` CHECK (
    (`payment_method` = 'CASH' AND `payment_account_number` IS NULL)
    OR (`payment_method` <> 'CASH' AND `payment_account_number` IS NOT NULL AND `payment_account_number` <> '')
  );

ALTER TABLE `hawala_orders`
  ADD COLUMN `payment_method` ENUM('CASH','BANK','JAZZCASH','EASYPAISA') NOT NULL DEFAULT 'CASH' AFTER `sender_mobile`,
  ADD COLUMN `payment_account_number` VARCHAR(64) DEFAULT NULL AFTER `payment_method`,
  ADD CONSTRAINT `chk_hawala_orders_payment_account` CHECK (
    (`payment_method` = 'CASH' AND `payment_account_number` IS NULL)
    OR (`payment_method` <> 'CASH' AND `payment_account_number` IS NOT NULL AND `payment_account_number` <> '')
  );
