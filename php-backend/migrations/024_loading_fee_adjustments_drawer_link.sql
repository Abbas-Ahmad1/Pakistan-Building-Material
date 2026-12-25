-- Migration 024: MEDIUM batch integration (F-08 + F-21).
--
-- 1. sale_loading_fee_adjustments: dated record of every loading-fee
--    change on an existing sale (SalesController::updateLoadingFee).
--    Profit & loss attributes amount_diff to the period it was
--    recorded in instead of restating the sale period. Columns match
--    the defensive INSERT/SELECT already in Sales/Reports controllers.
-- 2. expenses.drawer_expense_id: exact link from a mirrored cash
--    expense to its drawer_expenses row, so deleting the expense
--    removes exactly that drawer entry (no amount/note heuristic).
--    ON DELETE SET NULL: deleting the drawer row first never blocks
--    on, or cascades into, the expense record.
--
-- Existing rows: drawer_expense_id stays NULL for pre-024 mirrors;
-- ExpensesController keeps its heuristic only for those legacy rows.

CREATE TABLE IF NOT EXISTS `sale_loading_fee_adjustments` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `sale_id` INT NOT NULL,
  `branch_id` INT DEFAULT NULL,
  `old_fee` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `new_fee` DECIMAL(14,2) NOT NULL DEFAULT 0.00,
  `amount_diff` DECIMAL(14,2) NOT NULL,
  `created_by` INT DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_loading_adj_sale` (`sale_id`),
  INDEX `idx_loading_adj_branch_created` (`branch_id`, `created_at`),
  INDEX `idx_loading_adj_created` (`created_at`),
  CONSTRAINT `fk_loading_adj_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`id`),
  CONSTRAINT `fk_loading_adj_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_loading_adj_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_loading_adj_fees` CHECK (`old_fee` >= 0 AND `new_fee` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `expenses` ADD COLUMN `drawer_expense_id` INT DEFAULT NULL;
ALTER TABLE `expenses` ADD INDEX `idx_expenses_drawer_expense` (`drawer_expense_id`);
ALTER TABLE `expenses` ADD CONSTRAINT `fk_expenses_drawer_expense` FOREIGN KEY (`drawer_expense_id`) REFERENCES `drawer_expenses` (`id`) ON DELETE SET NULL;
