-- Migration 039: expense reversal instead of hard delete (M-17,
-- 2026-12-31 master audit Batch B).
--
-- Deleting an expense used to erase it and restate the original
-- day in P&L/daily/dashboard. Now DELETE /api/expenses/{id} VOIDs
-- the row: it counts on expense_date and reverses (negative leg)
-- on voided_at in every report, exactly like paint/hawala/udhaar
-- voids. Existing rows are ACTIVE. Deploy order: run this
-- migration with (or before) the Batch B code; the code tolerates
-- the columns being absent only as a legacy fallback.

ALTER TABLE `expenses`
  ADD COLUMN `status` ENUM('ACTIVE', 'VOID') NOT NULL DEFAULT 'ACTIVE' AFTER `drawer_bypass_reason`,
  ADD COLUMN `voided_at` DATETIME DEFAULT NULL AFTER `status`,
  ADD COLUMN `voided_by` INT DEFAULT NULL AFTER `voided_at`,
  ADD INDEX `idx_expenses_status_voided` (`status`, `voided_at`),
  ADD CONSTRAINT `fk_expenses_voided_by` FOREIGN KEY (`voided_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;
