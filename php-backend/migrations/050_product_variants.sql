-- Migration 050: product variant attributes (paint colour / packing picker).
--
-- Each colour+packing combination stays its own product row (own SKU,
-- stock and price, so billing/inventory math is unchanged). These
-- nullable columns only describe how POS groups variants into one
-- card: products sharing variant_group (fallback: name) + brand open
-- a picker where the cashier chooses colour (name + code) and then
-- packing (Bucket/Gallon/Quarter/Tinlet) before the exact variant
-- is added to the cart. Plain products leave all four NULL and are
-- completely unaffected.
--
-- Deploy order: run with (or before) the code. The code probes for
-- these columns, so code-first deployment keeps listing/selling
-- products normally (variant fields read as NULL; saving variant
-- values before this migration returns a clear error instead of
-- silently dropping them). App does not auto-run migrations.

ALTER TABLE `products`
  ADD COLUMN `variant_group` VARCHAR(255) DEFAULT NULL AFTER `brand`,
  ADD COLUMN `color_name` VARCHAR(100) DEFAULT NULL AFTER `variant_group`,
  ADD COLUMN `color_code` VARCHAR(50) DEFAULT NULL AFTER `color_name`,
  ADD COLUMN `packing` VARCHAR(50) DEFAULT NULL AFTER `color_code`,
  ADD INDEX `idx_products_variant_group` (`variant_group`),
  ADD INDEX `idx_products_color_code` (`color_code`);
