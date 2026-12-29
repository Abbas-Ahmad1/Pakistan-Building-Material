-- Migration 035: LOW business fixes (2026-12-29 audit).
-- NOTE: 033/034 are reserved for parallel LOW batches; this file is
-- independent of them. Deploy order: run before/with the matching
-- code (ExpensesController tolerates the column being absent and
-- still records the bypass in description + audit log).
--
-- BIZ-20: expenses.drawer_bypass_reason records why an ADMIN cash
-- expense did not come out of a drawer shift (no open shift, or
-- backdated). NULL = normal expense (drawer-linked or non-cash).
--
-- BIZ-23: verify document-number uniqueness. sales.invoice_number,
-- purchases.purchase_number and quotations.quotation_number are
-- UNIQUE in database.sql; an older database missing a unique index
-- gets one here. If duplicates already exist the index is skipped
-- (never renumber or delete bills to force it): find them with e.g.
--   SELECT invoice_number, COUNT(*) c FROM sales
--   GROUP BY invoice_number HAVING c > 1
-- and resolve manually, then add the index by hand. Sequence gaps
-- themselves are expected (deleted quotations, prefix changes) and
-- are not repaired.

ALTER TABLE `expenses` ADD COLUMN `drawer_bypass_reason` VARCHAR(255) DEFAULT NULL AFTER `drawer_expense_id`;

SET @dup_count = (
  SELECT COUNT(*) FROM (
    SELECT `invoice_number` FROM `sales`
    GROUP BY `invoice_number` HAVING COUNT(*) > 1
  ) AS `dups`
);
SET @index_exists = (
  SELECT COUNT(*) FROM `information_schema`.`STATISTICS`
  WHERE `TABLE_SCHEMA` = DATABASE()
    AND `TABLE_NAME` = 'sales'
    AND `COLUMN_NAME` = 'invoice_number'
    AND `NON_UNIQUE` = 0
);
SET @sql = IF(
  @dup_count = 0 AND @index_exists = 0,
  'ALTER TABLE `sales` ADD UNIQUE INDEX `uq_sales_invoice_number` (`invoice_number`)',
  'SELECT 1'
);
PREPARE `stmt_035_sales` FROM @sql;
EXECUTE `stmt_035_sales`;
DEALLOCATE PREPARE `stmt_035_sales`;

SET @dup_count = (
  SELECT COUNT(*) FROM (
    SELECT `purchase_number` FROM `purchases`
    GROUP BY `purchase_number` HAVING COUNT(*) > 1
  ) AS `dups`
);
SET @index_exists = (
  SELECT COUNT(*) FROM `information_schema`.`STATISTICS`
  WHERE `TABLE_SCHEMA` = DATABASE()
    AND `TABLE_NAME` = 'purchases'
    AND `COLUMN_NAME` = 'purchase_number'
    AND `NON_UNIQUE` = 0
);
SET @sql = IF(
  @dup_count = 0 AND @index_exists = 0,
  'ALTER TABLE `purchases` ADD UNIQUE INDEX `uq_purchases_purchase_number` (`purchase_number`)',
  'SELECT 1'
);
PREPARE `stmt_035_purchases` FROM @sql;
EXECUTE `stmt_035_purchases`;
DEALLOCATE PREPARE `stmt_035_purchases`;

SET @dup_count = (
  SELECT COUNT(*) FROM (
    SELECT `quotation_number` FROM `quotations`
    GROUP BY `quotation_number` HAVING COUNT(*) > 1
  ) AS `dups`
);
SET @index_exists = (
  SELECT COUNT(*) FROM `information_schema`.`STATISTICS`
  WHERE `TABLE_SCHEMA` = DATABASE()
    AND `TABLE_NAME` = 'quotations'
    AND `COLUMN_NAME` = 'quotation_number'
    AND `NON_UNIQUE` = 0
);
SET @sql = IF(
  @dup_count = 0 AND @index_exists = 0,
  'ALTER TABLE `quotations` ADD UNIQUE INDEX `uq_quotations_quotation_number` (`quotation_number`)',
  'SELECT 1'
);
PREPARE `stmt_035_quotations` FROM @sql;
EXECUTE `stmt_035_quotations`;
DEALLOCATE PREPARE `stmt_035_quotations`;
