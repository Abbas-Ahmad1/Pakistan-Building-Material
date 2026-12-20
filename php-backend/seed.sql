-- ============================================================================
-- Pakistan Building Materials POS - CLEAN fresh-start seed (client go-live)
-- Import AFTER database.sql. Contains ONLY: roles, one main branch,
-- building-material categories/subcategories, walk-in customer and neutral
-- settings. NO demo products, customers, suppliers, stock or balances.
-- No default users: create the first administrator via the one-time setup
-- screen (POST /api/auth/setup). Demo/test data lives in seed-demo.sql and
-- must never be imported into a client database.
-- ============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- Roles (2 rows)
INSERT INTO `roles` (`id`, `name`, `description`, `created_at`) VALUES (1, 'ADMIN', 'Store Owner / General Administrator with full access', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `roles` (`id`, `name`, `description`, `created_at`) VALUES (2, 'CASHIER', 'Point of Sale Cashier with sales and billing access', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;

-- One main branch (rename/address/phone in Settings/Branches after setup)
INSERT INTO `branches` (`id`, `name`, `code`, `address`, `phone`, `manager_name`, `is_main`, `status`, `created_at`) VALUES (1, 'Main Branch', 'BR-01', '', '', '', 1, 'ACTIVE', NOW()) ON DUPLICATE KEY UPDATE `id`=`id`;

-- Categories (7 rows)
INSERT INTO `categories` (`id`, `name`, `code`, `description`, `created_at`) VALUES (1, 'Pipes & Fittings', 'CAT-PIPE', 'PVC, PPR, UPVC pipes and plumbing fittings', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `categories` (`id`, `name`, `code`, `description`, `created_at`) VALUES (2, 'Sanitary Ware & Ceramics', 'CAT-SANI', 'Basins, toilets, urinals and ceramic fixtures', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `categories` (`id`, `name`, `code`, `description`, `created_at`) VALUES (3, 'Bath & Kitchen Fittings', 'CAT-BATH', 'Taps, mixers, showers and luxury accessories', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `categories` (`id`, `name`, `code`, `description`, `created_at`) VALUES (4, 'Cement & Aggregates', 'CAT-CEM', 'Grey cement, white cement, and binding materials', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `categories` (`id`, `name`, `code`, `description`, `created_at`) VALUES (5, 'Water Storage & Pumps', 'CAT-TANK', 'Polyethylene water tanks, pressure pumps', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `categories` (`id`, `name`, `code`, `description`, `created_at`) VALUES (6, 'Hardware & Tools', 'CAT-TOOL', 'Valves, masonry tools, fasteners and ironmongery', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `categories` (`id`, `name`, `code`, `description`, `created_at`) VALUES (7, 'Paints & Wall Finishes', 'CAT-PNT', 'Interior & exterior emulsions, weathercoat, enamel, primers and rollers', '2026-09-05 06:49:44') ON DUPLICATE KEY UPDATE `id`=`id`;

-- Subcategories (25 rows)
INSERT INTO `subcategories` (`id`, `category_id`, `name`, `created_at`) VALUES (1, 1, 'PVC Pressure Pipes', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `subcategories` (`id`, `category_id`, `name`, `created_at`) VALUES (2, 1, 'PPR Hot/Cold Pipes', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `subcategories` (`id`, `category_id`, `name`, `created_at`) VALUES (3, 1, 'Pipe Elbows & Sockets', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `subcategories` (`id`, `category_id`, `name`, `created_at`) VALUES (4, 2, 'Wash Basins', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `subcategories` (`id`, `category_id`, `name`, `created_at`) VALUES (5, 2, 'Commode & WC Sets', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `subcategories` (`id`, `category_id`, `name`, `created_at`) VALUES (6, 3, 'Bathroom Taps & Mixers', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `subcategories` (`id`, `category_id`, `name`, `created_at`) VALUES (7, 3, 'Shower Heads & Columns', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `subcategories` (`id`, `category_id`, `name`, `created_at`) VALUES (9, 5, 'Overhead Water Tanks', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `subcategories` (`id`, `category_id`, `name`, `created_at`) VALUES (10, 6, 'Brass Gate & Ball Valves', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `subcategories` (`id`, `category_id`, `name`, `created_at`) VALUES (11, 6, 'Hand Tools & Trowels', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `subcategories` (`id`, `category_id`, `name`, `created_at`) VALUES (12, 7, 'WeatherCoat & Exterior', '2026-09-05 06:49:44') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `subcategories` (`id`, `category_id`, `name`, `created_at`) VALUES (13, 7, 'Interior Emulsions', '2026-09-05 06:49:44') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `subcategories` (`id`, `category_id`, `name`, `created_at`) VALUES (14, 7, 'Enamel & Gloss Paint', '2026-09-05 06:49:44') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `subcategories` (`id`, `category_id`, `name`, `created_at`) VALUES (15, 7, 'Wall Putty & Primers', '2026-09-05 06:49:44') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `subcategories` (`id`, `category_id`, `name`, `created_at`) VALUES (16, 7, 'Paint Brushes & Rollers', '2026-09-05 06:49:44') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `subcategories` (`id`, `category_id`, `name`, `created_at`) VALUES (17, 4, 'Cherat Cement', '2026-09-09 09:04:31') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `subcategories` (`id`, `category_id`, `name`, `created_at`) VALUES (18, 4, 'Fauji Cement (FCCL)', '2026-09-09 09:04:31') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `subcategories` (`id`, `category_id`, `name`, `created_at`) VALUES (19, 4, 'Lucky Cement', '2026-09-09 09:04:31') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `subcategories` (`id`, `category_id`, `name`, `created_at`) VALUES (20, 4, 'Bestway Cement', '2026-09-09 09:04:31') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `subcategories` (`id`, `category_id`, `name`, `created_at`) VALUES (21, 4, 'D.G. Khan Cement (DGKC)', '2026-09-09 09:04:31') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `subcategories` (`id`, `category_id`, `name`, `created_at`) VALUES (22, 4, 'Maple Leaf Cement', '2026-09-09 09:04:31') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `subcategories` (`id`, `category_id`, `name`, `created_at`) VALUES (23, 4, 'Falcon Cement', '2026-09-09 09:04:31') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `subcategories` (`id`, `category_id`, `name`, `created_at`) VALUES (24, 4, 'Kohat Cement', '2026-09-09 09:04:31') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `subcategories` (`id`, `category_id`, `name`, `created_at`) VALUES (25, 4, 'Pioneer Cement', '2026-09-09 09:04:31') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `subcategories` (`id`, `category_id`, `name`, `created_at`) VALUES (26, 4, 'Power Cement', '2026-09-09 09:04:31') ON DUPLICATE KEY UPDATE `id`=`id`;

-- Walk-in customer (zero balances; udhaar requires a named customer)
INSERT INTO `customers` (`id`, `name`, `phone`, `email`, `address`, `credit_limit`, `total_purchases`, `total_paid`, `outstanding_balance`, `is_walk_in`, `created_at`, `updated_at`) VALUES (1, 'Walk-in Customer (General Counter)', '', '', 'Over the counter', 0, 0, 0, 0, 1, NOW(), NOW()) ON DUPLICATE KEY UPDATE `id`=`id`;

-- Neutral settings (16 rows; set real shop identity in Settings after setup)
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('store_name', 'Building Materials Store', NOW()) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('currency', 'Rs.', NOW()) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('invoice_prefix', 'INV-', NOW()) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('tax_rate', '0', NOW()) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('default_discount', '0', NOW()) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('low_stock_threshold', '10', NOW()) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('zakat_rate', '2.5', NOW()) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('invoice_footer', 'Goods once sold can be exchanged within 7 days with original invoice.', NOW()) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('email', '', NOW()) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('owner_name', '', NOW()) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('address', '', NOW()) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('phone', '', NOW()) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('phone_primary', '', NOW()) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('phone_secondary', '', NOW()) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('allow_negative_stock', 'false', NOW()) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('inventory_costing_method', 'FIFO', NOW()) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);

SET FOREIGN_KEY_CHECKS = 1;
