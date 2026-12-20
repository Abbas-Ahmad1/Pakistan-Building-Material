-- Migration 010: Stage E branch dimension for expenses.
-- Legacy expenses keep branch_id NULL ("branch unknown" in reports);
-- no branch is ever fabricated or backfilled. New expenses always record
-- the session branch server-side.

ALTER TABLE `expenses`
  ADD COLUMN `branch_id` INT NULL AFTER `recorded_by`,
  ADD INDEX `idx_expenses_branch_date` (`branch_id`, `expense_date`),
  ADD CONSTRAINT `fk_expenses_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE SET NULL;
