-- Migration 016: Batch 1 critical audit fixes.
-- Idempotency keys stop double-submit duplicates on sale, sales return,
-- purchase, purchase return, expense and quotation creation. Nullable:
-- legacy rows and requests without a key stay valid, nothing fabricated.
-- quotations.loading_fee stores the estimate loading fee as its own amount
-- instead of a negative discount, so lines total = grand total.
-- sales_returns.shift_id/branch_id record where a cash refund actually
-- left the drawer (current OPEN shift), never a closed shift.

ALTER TABLE `sales`
  ADD COLUMN `idempotency_key` VARCHAR(128) NULL AFTER `status`,
  ADD UNIQUE INDEX `uq_sales_idempotency` (`idempotency_key`);

ALTER TABLE `sales_returns`
  ADD COLUMN `branch_id` INT NULL AFTER `customer_id`,
  ADD COLUMN `shift_id` INT NULL AFTER `branch_id`,
  ADD COLUMN `excess_amount` DECIMAL(14,2) NOT NULL DEFAULT 0.00 AFTER `ledger_credit_amount`,
  ADD COLUMN `idempotency_key` VARCHAR(128) NULL AFTER `processed_by`,
  ADD UNIQUE INDEX `uq_sales_returns_idempotency` (`idempotency_key`),
  ADD INDEX `idx_returns_branch` (`branch_id`),
  ADD INDEX `idx_returns_shift` (`shift_id`),
  ADD CONSTRAINT `fk_returns_branch` FOREIGN KEY (`branch_id`)
    REFERENCES `branches` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `fk_returns_shift` FOREIGN KEY (`shift_id`)
    REFERENCES `cash_drawer_shifts` (`id`) ON DELETE SET NULL;

ALTER TABLE `purchases`
  ADD COLUMN `idempotency_key` VARCHAR(128) NULL,
  ADD UNIQUE INDEX `uq_purchases_idempotency` (`idempotency_key`);

ALTER TABLE `purchase_returns`
  ADD COLUMN `idempotency_key` VARCHAR(128) NULL AFTER `created_by`,
  ADD UNIQUE INDEX `uq_purchase_returns_idempotency` (`idempotency_key`);

ALTER TABLE `expenses`
  ADD COLUMN `idempotency_key` VARCHAR(128) NULL AFTER `branch_id`,
  ADD UNIQUE INDEX `uq_expenses_idempotency` (`idempotency_key`);

ALTER TABLE `quotations`
  ADD COLUMN `loading_fee` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `discount_amount`,
  ADD COLUMN `idempotency_key` VARCHAR(128) NULL AFTER `branch_id`,
  ADD UNIQUE INDEX `uq_quotations_idempotency` (`idempotency_key`);
