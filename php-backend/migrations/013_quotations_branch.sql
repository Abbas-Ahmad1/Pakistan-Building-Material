-- Migration 013: Stage 1 cashier branch security — quotations branch.
-- Legacy quotations keep branch_id NULL ("branch unknown"); no branch is
-- ever fabricated or backfilled. Cashiers see only their session branch
-- (NULL rows are hidden from them); ADMIN sees all rows including NULL.
-- New quotations always record the session branch server-side (an ADMIN
-- may name another branch explicitly).

ALTER TABLE `quotations`
  ADD COLUMN `branch_id` INT NULL AFTER `created_by`,
  ADD INDEX `idx_quotations_branch` (`branch_id`),
  ADD CONSTRAINT `fk_quotations_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE SET NULL;
