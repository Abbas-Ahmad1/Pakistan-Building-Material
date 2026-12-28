-- Migration 030: Direct Hawala payment receiver CNIC proof.
--
-- Same proof rule as order receivers (migration 029): a direct
-- Hawala payout may record the receiver CNIC (optional, Abbas decision); when entered it must be valid (13 digits, stored
-- formatted #####-#######-#). ADMIN sees the full number, cashiers
-- see it masked (enforced in HawalaController). Existing payments
-- keep NULL (recorded before this rule).

ALTER TABLE `hawala_payments`
  ADD COLUMN `receiver_cnic` VARCHAR(15) DEFAULT NULL AFTER `receiver_mobile`,
  ADD INDEX `idx_hawala_payments_cnic` (`receiver_cnic`);
