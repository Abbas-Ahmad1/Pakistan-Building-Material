-- Migration 017: Batch 2 audit item 23 - unique canonical customer mobile
-- The mobile number is the customer khata identity, so the database must
-- enforce one customer per number, not only the application pre-checks
-- (which can race under concurrent requests).
--
-- phone_canonical is a STORED generated column derived from phone, so
-- every writer (Customers, POS auto-create, quotation conversion) is
-- covered without code changes. It holds the canonical 03xxxxxxxxx form
-- for Pakistani mobiles stored as 03..., +92..., 92..., 0092... or bare
-- 3... (spaces, dashes, dots and brackets ignored), and NULL for the
-- walk-in customer, empty values and non-mobile numbers such as
-- landlines. A unique index allows any number of NULLs, so those rows
-- are unaffected. The expression uses only deterministic functions
-- (REPLACE, TRIM, LEFT, LENGTH, SUBSTRING, CONCAT) as MySQL requires
-- for generated columns. Existing phone values are NOT rewritten.
--
-- Duplicate handling (must not crash): if legacy duplicate mobiles
-- already exist, adding the unique index would fail and block every
-- later migration, so the index is added only when no duplicates are
-- present. In that case this migration still succeeds, the application
-- duplicate checks keep enforcing the rule, and an ADMIN must merge the
-- duplicate customers first and then add the index manually with:
--   ALTER TABLE customers ADD UNIQUE INDEX uq_customers_phone_canonical (phone_canonical)
-- Find duplicates with:
--   SELECT phone_canonical, COUNT(*) AS c FROM customers WHERE phone_canonical IS NOT NULL GROUP BY phone_canonical HAVING c > 1
-- Verify the index exists with:
--   SHOW INDEX FROM customers WHERE Key_name = 'uq_customers_phone_canonical'

ALTER TABLE `customers`
  ADD COLUMN `phone_canonical` VARCHAR(11) GENERATED ALWAYS AS (
    CASE
      WHEN `is_walk_in` = 1 THEN NULL
      WHEN LENGTH(TRIM(LEADING '+' FROM REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`phone`, ''), ' ', ''), '-', ''), '.', ''), '(', ''), ')', ''))) = 11
       AND LEFT(TRIM(LEADING '+' FROM REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`phone`, ''), ' ', ''), '-', ''), '.', ''), '(', ''), ')', '')), 2) = '03'
        THEN TRIM(LEADING '+' FROM REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`phone`, ''), ' ', ''), '-', ''), '.', ''), '(', ''), ')', ''))
      WHEN LENGTH(TRIM(LEADING '+' FROM REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`phone`, ''), ' ', ''), '-', ''), '.', ''), '(', ''), ')', ''))) = 12
       AND LEFT(TRIM(LEADING '+' FROM REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`phone`, ''), ' ', ''), '-', ''), '.', ''), '(', ''), ')', '')), 3) = '923'
        THEN CONCAT('0', SUBSTRING(TRIM(LEADING '+' FROM REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`phone`, ''), ' ', ''), '-', ''), '.', ''), '(', ''), ')', '')), 3))
      WHEN LENGTH(TRIM(LEADING '+' FROM REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`phone`, ''), ' ', ''), '-', ''), '.', ''), '(', ''), ')', ''))) = 14
       AND LEFT(TRIM(LEADING '+' FROM REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`phone`, ''), ' ', ''), '-', ''), '.', ''), '(', ''), ')', '')), 5) = '00923'
        THEN CONCAT('0', SUBSTRING(TRIM(LEADING '+' FROM REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`phone`, ''), ' ', ''), '-', ''), '.', ''), '(', ''), ')', '')), 5))
      WHEN LENGTH(TRIM(LEADING '+' FROM REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`phone`, ''), ' ', ''), '-', ''), '.', ''), '(', ''), ')', ''))) = 10
       AND LEFT(TRIM(LEADING '+' FROM REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`phone`, ''), ' ', ''), '-', ''), '.', ''), '(', ''), ')', '')), 1) = '3'
        THEN CONCAT('0', TRIM(LEADING '+' FROM REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(`phone`, ''), ' ', ''), '-', ''), '.', ''), '(', ''), ')', '')))
      ELSE NULL
    END
  ) STORED AFTER `phone`;

SET @dup_count = (
  SELECT COUNT(*) FROM (
    SELECT `phone_canonical` FROM `customers`
    WHERE `phone_canonical` IS NOT NULL
    GROUP BY `phone_canonical`
    HAVING COUNT(*) > 1
  ) AS `dups`
);

SET @index_exists = (
  SELECT COUNT(*) FROM `information_schema`.`STATISTICS`
  WHERE `TABLE_SCHEMA` = DATABASE()
    AND `TABLE_NAME` = 'customers'
    AND `INDEX_NAME` = 'uq_customers_phone_canonical'
);

SET @sql = IF(
  @dup_count = 0 AND @index_exists = 0,
  'ALTER TABLE `customers` ADD UNIQUE INDEX `uq_customers_phone_canonical` (`phone_canonical`)',
  'SELECT 1'
);

PREPARE `stmt_017` FROM @sql;
EXECUTE `stmt_017`;
DEALLOCATE PREPARE `stmt_017`;
