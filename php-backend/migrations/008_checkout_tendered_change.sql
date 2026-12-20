-- Migration 008: Stage C checkout tendered/change record.
-- tendered_amount is the cash note the customer handed over and
-- change_amount is what was returned. Both are record-only: paid_amount
-- stays capped at the bill total, so drawer expected cash counts the
-- bill amount and never the tendered note.

ALTER TABLE `sales`
  ADD COLUMN `tendered_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `paid_amount`,
  ADD COLUMN `change_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `tendered_amount`;
