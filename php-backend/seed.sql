-- ============================================================================
-- Hardware Store POS & ERP - Initial Seed Data for MySQL 8+
-- Default Admin: admin / admin123 | Default Cashier: cashier / cashier123
-- ============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ----------------------------------------------------------------------------
-- Table: roles (2 rows)
-- ----------------------------------------------------------------------------
INSERT INTO `roles` (`id`, `name`, `description`, `created_at`) VALUES (1, 'ADMIN', 'Store Owner / General Administrator with full access', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `roles` (`id`, `name`, `description`, `created_at`) VALUES (2, 'CASHIER', 'Point of Sale Cashier with sales and billing access', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;

-- ----------------------------------------------------------------------------
-- Table: branches (3 rows)
-- ----------------------------------------------------------------------------
INSERT INTO `branches` (`id`, `name`, `code`, `address`, `phone`, `manager_name`, `is_main`, `status`, `created_at`) VALUES (1, 'Branch 1 - Main Store & Central Warehouse', 'BR-01', 'Kumber Bazar Lower Dir Maidan', '+92 300 5936652', 'Imtayaz Ali (Owner)', 1, 'ACTIVE', '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branches` (`id`, `name`, `code`, `address`, `phone`, `manager_name`, `is_main`, `status`, `created_at`) VALUES (2, 'Branch 2 - City Commercial Center', 'BR-02', 'Shop #12-14, Main Commercial Market, Timergara', '+92 300 1801818', 'Majid Mashwani', 0, 'ACTIVE', '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branches` (`id`, `name`, `code`, `address`, `phone`, `manager_name`, `is_main`, `status`, `created_at`) VALUES (3, 'Branch 3 - Highway Industrial Depot', 'BR-03', 'Plot 28, Bypass Road, Chakdara Zone', '+92 300 1234567', 'Tariq Khan', 0, 'ACTIVE', '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;

-- ----------------------------------------------------------------------------
-- Table: users (2 rows)
-- ----------------------------------------------------------------------------
INSERT INTO `users` (`id`, `name`, `username`, `email`, `password_hash`, `role_id`, `status`, `created_at`, `updated_at`, `branch_id`) VALUES (1, 'Imtayaz Ali (Owner)', 'admin', 'imtayazautos@gmail.com', '$2b$10$tbzQTWAjapFfd6DQyZt7meJ.D.NUZBn2Jk5j7Q6uRua1fVpLNUquK', 1, 'active', '2026-09-05 06:14:28', '2026-09-05 06:14:28', 1) ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `users` (`id`, `name`, `username`, `email`, `password_hash`, `role_id`, `status`, `created_at`, `updated_at`, `branch_id`) VALUES (2, 'Majid Mashwani (Cashier)', 'cashier', 'majid@pakistanmaterials.pk', '$2b$10$5lmWn6O64NCthMlZkCDUy.8PWL1f9hxP6WQT6.JHg8hVS7i.Dfx76', 2, 'active', '2026-09-05 06:14:28', '2026-09-05 06:14:28', 1) ON DUPLICATE KEY UPDATE `id`=`id`;

-- ----------------------------------------------------------------------------
-- Table: categories (7 rows)
-- ----------------------------------------------------------------------------
INSERT INTO `categories` (`id`, `name`, `code`, `description`, `created_at`) VALUES (1, 'Pipes & Fittings', 'CAT-PIPE', 'PVC, PPR, UPVC pipes and plumbing fittings', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `categories` (`id`, `name`, `code`, `description`, `created_at`) VALUES (2, 'Sanitary Ware & Ceramics', 'CAT-SANI', 'Basins, toilets, urinals and ceramic fixtures', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `categories` (`id`, `name`, `code`, `description`, `created_at`) VALUES (3, 'Bath & Kitchen Fittings', 'CAT-BATH', 'Taps, mixers, showers and luxury accessories', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `categories` (`id`, `name`, `code`, `description`, `created_at`) VALUES (4, 'Cement & Aggregates', 'CAT-CEM', 'Grey cement, white cement, and binding materials', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `categories` (`id`, `name`, `code`, `description`, `created_at`) VALUES (5, 'Water Storage & Pumps', 'CAT-TANK', 'Polyethylene water tanks, pressure pumps', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `categories` (`id`, `name`, `code`, `description`, `created_at`) VALUES (6, 'Hardware & Tools', 'CAT-TOOL', 'Valves, masonry tools, fasteners and ironmongery', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `categories` (`id`, `name`, `code`, `description`, `created_at`) VALUES (7, 'Paints & Wall Finishes', 'CAT-PNT', 'Interior & exterior emulsions, weathercoat, enamel, primers and rollers', '2026-09-05 06:49:44') ON DUPLICATE KEY UPDATE `id`=`id`;

-- ----------------------------------------------------------------------------
-- Table: subcategories (25 rows)
-- ----------------------------------------------------------------------------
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

-- ----------------------------------------------------------------------------
-- Table: suppliers (4 rows)
-- ----------------------------------------------------------------------------
INSERT INTO `suppliers` (`id`, `name`, `company`, `phone`, `email`, `address`, `total_purchases`, `paid_amount`, `payable_balance`, `created_at`, `updated_at`, `status`) VALUES (1, 'Tariq Mehmood', 'Popular Pipes & Sanitary Ltd', '0321-4567890', 'sales@popularpipes.com', 'Plot 45, Industrial Estate', 850000, 650000, 200000, '2026-09-05 06:14:28', '2026-09-05 06:14:28', 'ACTIVE') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `suppliers` (`id`, `name`, `company`, `phone`, `email`, `address`, `total_purchases`, `paid_amount`, `payable_balance`, `created_at`, `updated_at`, `status`) VALUES (2, 'Sheikh Nadeem', 'Lucky Cement Regional Depot', '0300-9876543', 'orders@luckycement.com', 'Silo #4, Railway Yard', 1250000, 1100000, 150000, '2026-09-05 06:14:28', '2026-09-05 06:14:28', 'ACTIVE') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `suppliers` (`id`, `name`, `company`, `phone`, `email`, `address`, `total_purchases`, `paid_amount`, `payable_balance`, `created_at`, `updated_at`, `status`) VALUES (3, 'Master Ceramics Corp', 'Master Sanitary Industries', '042-3789456', 'info@masterceramics.com', 'G.T. Road, Gujranwala', 980000, 980000, 0, '2026-09-05 06:14:28', '2026-09-05 06:14:28', 'ACTIVE') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `suppliers` (`id`, `name`, `company`, `phone`, `email`, `address`, `total_purchases`, `paid_amount`, `payable_balance`, `created_at`, `updated_at`, `status`) VALUES (4, 'Faisal Iron & Hardware', 'Crown Valves & Tool Importers', '0333-1122334', 'crownvalves@gmail.com', 'Circular Road Hardware Plaza', 420000, 350000, 70000, '2026-09-05 06:14:28', '2026-09-05 06:14:28', 'ACTIVE') ON DUPLICATE KEY UPDATE `id`=`id`;

-- ----------------------------------------------------------------------------
-- Table: products (30 rows)
-- ----------------------------------------------------------------------------
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (1, 'CEM-LCK-50', '8964001001', 'Lucky Cement OPC 50kg Bag', 4, 19, 'Lucky Cement', 'Premium high-strength Portland Grey Cement bag', 'Bag', 1320, 1450, 1400, 317, 50, 2, NULL, 'active', '2026-09-05 06:14:28', '2026-09-09 09:54:36') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (2, 'PVC-POP-01', '8964002001', 'PVC Pipe 1 inch Class-B (13ft length)', 1, 1, 'Popular Pipes', 'Heavy-duty water supply PVC pipe 1" x 13ft', 'Piece', 480, 620, 570, 86, 20, 1, NULL, 'active', '2026-09-05 06:14:28', '2026-09-09 09:55:47') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (3, 'PVC-POP-02', '8964002002', 'PVC Pipe 2 inch Class-D Heavy', 1, 1, 'Popular Pipes', 'Commercial drainage and pressure pipe 2" x 13ft', 'Piece', 950, 1250, 1150, 45, 15, 1, NULL, 'active', '2026-09-05 06:14:28', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (4, 'PPR-POP-25', '8964002003', 'PPR Pipe 25mm Hot & Cold PN20', 1, 2, 'Popular Pipes', 'Standard polypropylene pipe 25mm for hot water', 'Piece', 580, 780, 720, 60, 20, 1, NULL, 'active', '2026-09-05 06:14:28', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (5, 'UPVC-POP-04', '8964002004', 'UPVC Soil & Waste Pipe 4 inch', 1, 1, 'Popular Pipes', 'Sanitary drainage UPVC pipe 4" x 10ft', 'Piece', 1650, 2150, 1980, 30, 10, 1, NULL, 'active', '2026-09-05 06:14:28', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (6, 'ELB-PVC-01', '8964002005', 'PVC Elbow 90 Degree 1 inch Socket', 1, 3, 'Popular Pipes', 'Injection molded PVC pressure 90 degree elbow 1"', 'Piece', 45, 75, 65, 357, 50, 1, NULL, 'active', '2026-09-05 06:14:28', '2026-09-09 08:17:00') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (7, 'TNK-PLY-500', '8964003001', 'Water Tank 500 Liters (Triple Layer)', 5, 9, 'Falcon Poly', 'FDA approved food-grade anti-bacterial overhead water tank', 'Piece', 8500, 11500, 10500, 8, 3, 4, NULL, 'active', '2026-09-05 06:14:28', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (8, 'TNK-PLY-1000', '8964003002', 'Water Tank 1000 Liters (Triple Layer)', 5, 9, 'Falcon Poly', 'Heavy-gauge UV resistant poly water tank 1000L', 'Piece', 14500, 19000, 17500, 4, 2, 4, NULL, 'active', '2026-09-05 06:14:28', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (9, 'TAP-BTH-BRS', '8964004001', 'Heavy Brass Bathroom Bibcock Tap 1/2"', 3, 6, 'Master Sanitary', 'Solid brass chrome-plated long-body bibcock tap', 'Piece', 1200, 1750, 1550, 42, 10, 3, NULL, 'active', '2026-09-05 06:14:28', '2026-09-09 08:21:18') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (10, 'SHW-RAIN-08', '8964004002', 'Rain Shower Head 8 inch with Arm', 3, 7, 'Master Sanitary', 'Square stainless steel luxury rain shower spray', 'Set', 2200, 3200, 2850, 19, 5, 3, NULL, 'active', '2026-09-05 06:14:28', '2026-09-09 07:51:15') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (11, 'SAN-BSN-OVAL', '8964005001', 'Master Ceramic Oval Vanity Basin', 2, 4, 'Master Ceramics', 'Glazed porcelain top-mount vanity wash basin', 'Piece', 4200, 6200, 5600, 12, 4, 3, NULL, 'active', '2026-09-05 06:14:28', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (12, 'SAN-WC-DUAL', '8964005002', 'Master One-Piece Dual Flush Commode', 2, 5, 'Master Ceramics', 'Siphon jet soft-closing seat cover luxury toilet set', 'Set', 16500, 23500, 21500, 7, 3, 3, NULL, 'active', '2026-09-05 06:14:28', '2026-09-09 07:51:15') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (13, 'VLV-BRS-01', '8964006001', 'Heavy Brass Gate Valve 1 inch PN16', 6, 10, 'Crown Valves', 'Full port brass gate valve for water line isolation', 'Piece', 1100, 1600, 1400, 0, 10, 4, NULL, 'active', '2026-09-05 06:14:28', '2026-09-09 08:19:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (14, 'VLV-BAL-05', '8964006002', 'Brass Ball Valve 1/2 inch Heavy', 6, 10, 'Crown Valves', 'Quarter-turn stainless handle brass ball valve', 'Piece', 550, 850, 750, 0, 15, 4, NULL, 'active', '2026-09-05 06:14:28', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (15, 'TOL-TRW-STL', '8964006003', 'Heavy Steel Masonry Trowel 8 inch', 6, 11, 'Falcon Tools', 'Drop-forged carbon steel trowel with wooden handle', 'Piece', 320, 520, 460, 38, 10, 4, NULL, 'active', '2026-09-05 06:14:28', '2026-09-09 08:21:18') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (16, 'PNT-BRG-01', '8964007001', 'Berger WeatherCoat Exterior 1 Gallon (White)', 7, NULL, 'Berger Paints', 'High durability UV-resistant exterior weather protection paint', 'Liter', 4400, 5600, 5200, 23, 6, NULL, NULL, 'active', '2026-09-05 06:49:44', '2026-09-09 10:29:21') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (17, 'PNT-BRT-02', '8964007002', 'Brighto Super Emulsion 4L (Off-White)', 7, NULL, 'Brighto Paints', 'Washable smooth silk finish interior emulsion paint', 'Liter', 3100, 3950, 3650, 28, 8, NULL, NULL, 'active', '2026-09-05 06:49:44', '2026-09-09 09:57:27') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (18, 'PNT-DMD-03', '8964007003', 'Diamond Super Gloss Enamel 1 Gallon', 7, NULL, 'Diamond Paints', 'High-gloss oil enamel paint for wood, metal and trim', 'Liter', 3700, 4700, 4350, 16, 5, NULL, NULL, 'active', '2026-09-05 06:49:44', '2026-09-09 09:59:20') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (19, 'PNT-PUT-20', '8964007004', 'Master Acrylic Wall Putty 20kg Bag', 7, NULL, 'Master Paints', 'Ready to use smooth leveling skim coat putty for interior plaster', 'Bag', 820, 1150, 1020, 44, 10, NULL, NULL, 'active', '2026-09-05 06:49:44', '2026-09-09 08:19:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (20, 'PNT-ROL-09', '8964007005', 'Royal Heavy Duty Paint Roller 9" with Frame', 7, NULL, 'Royal Tools', 'Non-shed micro-fiber roller sleeve with ergonomic cage frame', 'Piece', 420, 650, 550, 40, 10, NULL, NULL, 'active', '2026-09-05 06:49:44', '2026-09-05 06:49:44') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (21, 'PNT-BRS-04', '8964007006', 'Bristle Pro Paint Brush 4 inch Fine Finish', 7, NULL, 'Bristle Pro', 'Pure synthetic flagged bristles for smooth paint application', 'Piece', 180, 290, 240, 55, 12, NULL, NULL, 'active', '2026-09-05 06:49:44', '2026-09-05 06:49:44') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (22, 'CEM-CHT-50', '8964001002', 'Cherat Cement OPC 50kg Bag', 4, 17, 'Cherat Cement', 'Cherat Ordinary Portland Cement (OPC) 50kg bag for residential and commercial construction', 'Bag', 1310, 1440, 1390, 150, 40, NULL, NULL, 'active', '2026-09-09 09:04:31', '2026-09-09 09:59:20') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (23, 'CEM-FC-50', '8964001003', 'Fauji Cement (FCCL) OPC 50kg Bag', 4, 18, 'Fauji Cement (FCCL)', 'Fauji Cement (FCCL) high-grade 50kg Portland cement bag', 'Bag', 1330, 1460, 1410, 200, 50, NULL, NULL, 'active', '2026-09-09 09:04:31', '2026-09-09 09:04:31') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (24, 'CEM-BST-50', '8964001004', 'Bestway Cement OPC 50kg Bag', 4, 20, 'Bestway Cement', 'Bestway all-weather high-strength Portland Cement 50kg bag', 'Bag', 1325, 1450, 1400, 179, 40, NULL, NULL, 'active', '2026-09-09 09:04:31', '2026-09-09 09:57:27') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (25, 'CEM-DGK-50', '8964001005', 'D.G. Khan Cement (DGKC) OPC 50kg Bag', 4, 21, 'D.G. Khan Cement (DGKC)', 'D.G. Khan Cement (DGKC) premium grade 50kg grey Portland cement bag', 'Bag', 1315, 1440, 1395, 159, 40, NULL, NULL, 'active', '2026-09-09 09:04:31', '2026-09-09 09:59:20') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (26, 'CEM-MLC-50', '8964001006', 'Maple Leaf Cement OPC 50kg Bag', 4, 22, 'Maple Leaf Cement', 'Maple Leaf high-early-strength Portland cement 50kg bag', 'Bag', 1335, 1465, 1415, 190, 50, NULL, NULL, 'active', '2026-09-09 09:04:31', '2026-09-09 09:04:31') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (27, 'CEM-FLC-50', '8964001007', 'Falcon Cement OPC 50kg Bag', 4, 23, 'Falcon Cement', 'Falcon Cement durable construction grade 50kg Portland cement bag', 'Bag', 1300, 1430, 1380, 70, 30, NULL, NULL, 'active', '2026-09-09 09:04:31', '2026-09-09 09:04:31') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (28, 'CEM-KHT-50', '8964001008', 'Kohat Cement OPC 50kg Bag', 4, 24, 'Kohat Cement', 'Kohat Cement high-fineness grey Portland cement 50kg bag', 'Bag', 1310, 1435, 1385, 140, 35, NULL, NULL, 'active', '2026-09-09 09:04:31', '2026-09-09 09:04:31') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (29, 'CEM-PNR-50', '8964001009', 'Pioneer Cement OPC 50kg Bag', 4, 25, 'Pioneer Cement', 'Pioneer Cement rapid-setting structural 50kg grey cement bag', 'Bag', 1305, 1430, 1380, 130, 35, NULL, NULL, 'active', '2026-09-09 09:04:31', '2026-09-09 09:04:31') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `products` (`id`, `sku`, `barcode`, `name`, `category_id`, `subcategory_id`, `brand`, `description`, `unit`, `purchase_price`, `selling_price`, `wholesale_price`, `current_stock`, `minimum_stock`, `supplier_id`, `image_url`, `status`, `created_at`, `updated_at`) VALUES (30, 'CEM-PWR-50', '8964001010', 'Power Cement OPC 50kg Bag', 4, 26, 'Power Cement', 'Power Cement high-grade construction 50kg Portland cement bag', 'Bag', 1295, 1420, 1370, 110, 30, NULL, NULL, 'active', '2026-09-09 09:04:31', '2026-09-09 09:04:31') ON DUPLICATE KEY UPDATE `id`=`id`;

-- ----------------------------------------------------------------------------
-- Table: branch_stocks (90 rows)
-- ----------------------------------------------------------------------------
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (1, 1, 1, 189, 50, '2026-09-09 09:54:36') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (2, 2, 1, 79, 25, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (3, 3, 1, 49, 25, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (4, 1, 2, 50, 20, '2026-09-09 09:55:47') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (5, 2, 2, 22, 10, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (6, 3, 2, 14, 10, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (7, 1, 3, 27, 15, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (8, 2, 3, 11, 7, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (9, 3, 3, 7, 7, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (10, 1, 4, 36, 20, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (11, 2, 4, 15, 10, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (12, 3, 4, 9, 10, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (13, 1, 5, 18, 10, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (14, 2, 5, 7, 5, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (15, 3, 5, 5, 5, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (16, 1, 6, 214, 50, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (17, 2, 6, 89, 25, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (18, 3, 6, 54, 25, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (19, 1, 7, 4, 3, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (20, 2, 7, 2, 2, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (21, 3, 7, 2, 2, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (22, 1, 8, 2, 2, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (23, 2, 8, 1, 2, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (24, 3, 8, 1, 2, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (25, 1, 9, 25, 10, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (26, 2, 9, 10, 5, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (27, 3, 9, 7, 5, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (28, 1, 10, 11, 5, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (29, 2, 10, 4, 2, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (30, 3, 10, 4, 2, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (31, 1, 11, 7, 4, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (32, 2, 11, 3, 2, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (33, 3, 11, 2, 2, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (34, 1, 12, 4, 3, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (35, 2, 12, 1, 2, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (36, 3, 12, 2, 2, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (37, 1, 13, 0, 10, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (38, 2, 13, 0, 5, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (39, 3, 13, 0, 5, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (40, 1, 14, 0, 15, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (41, 2, 14, 0, 7, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (42, 3, 14, 0, 7, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (43, 1, 15, 22, 10, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (44, 2, 15, 9, 5, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (45, 3, 15, 7, 5, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (46, 1, 16, 13, 6, '2026-09-09 10:29:21') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (47, 2, 16, 6, 3, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (48, 3, 16, 4, 3, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (49, 1, 17, 16, 8, '2026-09-09 09:57:27') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (50, 2, 17, 7, 4, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (51, 3, 17, 5, 4, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (52, 1, 18, 9, 5, '2026-09-09 09:59:20') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (53, 2, 18, 4, 2, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (54, 3, 18, 3, 2, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (55, 1, 19, 26, 10, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (56, 2, 19, 11, 5, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (57, 3, 19, 7, 5, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (58, 1, 20, 24, 10, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (59, 2, 20, 10, 5, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (60, 3, 20, 6, 5, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (61, 1, 21, 33, 12, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (62, 2, 21, 13, 6, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (63, 3, 21, 9, 6, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (64, 1, 22, 90, 40, '2026-09-09 09:59:20') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (65, 2, 22, 37, 20, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (66, 3, 22, 23, 20, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (67, 1, 23, 120, 50, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (68, 2, 23, 50, 25, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (69, 3, 23, 30, 25, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (70, 1, 24, 107, 40, '2026-09-09 09:57:27') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (71, 2, 24, 45, 20, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (72, 3, 24, 27, 20, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (73, 1, 25, 95, 40, '2026-09-09 09:59:20') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (74, 2, 25, 40, 20, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (75, 3, 25, 24, 20, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (76, 1, 26, 114, 50, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (77, 2, 26, 47, 25, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (78, 3, 26, 29, 25, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (82, 1, 28, 84, 35, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (83, 2, 28, 35, 17, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (84, 3, 28, 21, 17, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (85, 1, 29, 78, 35, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (86, 2, 29, 32, 17, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (87, 3, 29, 20, 17, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (88, 1, 30, 66, 30, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (89, 2, 30, 27, 15, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (90, 3, 30, 17, 15, '2026-09-09 09:39:10') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (145, 1, 27, 50, 10, '2026-09-12 18:19:09') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (146, 2, 27, 20, 5, '2026-09-12 18:19:09') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `branch_stocks` (`id`, `branch_id`, `product_id`, `current_stock`, `minimum_stock`, `updated_at`) VALUES (147, 3, 27, 0, 5, '2026-09-12 18:19:09') ON DUPLICATE KEY UPDATE `id`=`id`;

-- ----------------------------------------------------------------------------
-- Migrations 003-004 data (pre-applied in fresh installs; mirrors
-- migrations/003_dynamic_costing_and_price_history.sql and
-- migrations/004_add_batch_selling_prices.sql so a fresh install matches a
-- database migrated from an older schema)
-- ----------------------------------------------------------------------------
-- 003: Initialize previous_cost and weighted_avg_cost to current purchase_price
UPDATE `products` SET `previous_cost` = `purchase_price`, `weighted_avg_cost` = `purchase_price` WHERE `purchase_price` > 0;

-- 003: Create legacy opening batches for existing stock so existing inventory works seamlessly with FIFO
-- NOTE: The NOT EXISTS guard below is a deliberate deviation from migration 003:
-- it makes seed.sql re-runnable by skipping BATCH-INIT rows that already exist.
INSERT INTO `inventory_batches` (
  `product_id`, `branch_id`, `supplier_id`, `purchase_id`, `batch_number`,
  `unit_cost`, `initial_quantity`, `remaining_quantity`, `received_date`, `notes`
)
SELECT 
  bs.`product_id`,
  bs.`branch_id`,
  p.`supplier_id`,
  NULL,
  CONCAT('BATCH-INIT-', bs.`branch_id`, '-', bs.`product_id`),
  p.`purchase_price`,
  bs.`current_stock`,
  bs.`current_stock`,
  NOW(),
  'Initial opening stock layer from system migration'
FROM `branch_stocks` bs
INNER JOIN `products` p ON bs.`product_id` = p.`id`
WHERE bs.`current_stock` > 0
  AND NOT EXISTS (SELECT 1 FROM `inventory_batches` x WHERE x.`batch_number` = CONCAT('BATCH-INIT-', bs.`branch_id`, '-', bs.`product_id`));

-- 004: Initialize batch selling prices from products table for any existing batches
UPDATE `inventory_batches` ib
JOIN `products` p ON ib.product_id = p.id
SET 
  ib.retail_selling_price = p.selling_price,
  ib.wholesale_selling_price = COALESCE(p.wholesale_price, p.selling_price)
WHERE ib.retail_selling_price = 0.00;

-- ----------------------------------------------------------------------------
-- Table: customers (5 rows)
-- ----------------------------------------------------------------------------
INSERT INTO `customers` (`id`, `name`, `phone`, `email`, `address`, `credit_limit`, `total_purchases`, `total_paid`, `outstanding_balance`, `is_walk_in`, `created_at`, `updated_at`) VALUES (1, 'Walk-in Customer (General Counter)', '0000-0000000', '', 'Over the counter', 0, 245790, 245790, 0, 1, '2026-09-05 06:14:28', '2026-09-09 09:57:27') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `customers` (`id`, `name`, `phone`, `email`, `address`, `credit_limit`, `total_purchases`, `total_paid`, `outstanding_balance`, `is_walk_in`, `created_at`, `updated_at`) VALUES (2, 'Malik Rizwan (Plumbing Contractor)', '0301-7788990', 'rizwan.plumbing@gmail.com', 'DHA Phase 6 Site Office', 150000, 320000, 240000, 71000, 0, '2026-09-05 06:14:28', '2026-09-09 07:51:15') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `customers` (`id`, `name`, `phone`, `email`, `address`, `credit_limit`, `total_purchases`, `total_paid`, `outstanding_balance`, `is_walk_in`, `created_at`, `updated_at`) VALUES (3, 'Al-Madina Construction Co.', '0322-5544332', 'contact@almadinabuilders.com', 'Gulberg III Commercial Plaza', 500000, 740000, 600000, 140000, 0, '2026-09-05 06:14:28', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `customers` (`id`, `name`, `phone`, `email`, `address`, `credit_limit`, `total_purchases`, `total_paid`, `outstanding_balance`, `is_walk_in`, `created_at`, `updated_at`) VALUES (4, 'Engr. Zafar Iqbal', '0334-9988776', 'zafar.engineer@outlook.com', 'House 112, Johar Town', 50000, 124500, 124500, 0, 0, '2026-09-05 06:14:28', '2026-09-09 07:43:34') ON DUPLICATE KEY UPDATE `id`=`id`;
INSERT INTO `customers` (`id`, `name`, `phone`, `email`, `address`, `credit_limit`, `total_purchases`, `total_paid`, `outstanding_balance`, `is_walk_in`, `created_at`, `updated_at`) VALUES (5, 'Khan', '2345', '', 'Lal Qilla', 0, 11200, 5600, 0, 0, '2026-09-09 09:46:25', '2026-09-09 10:29:21') ON DUPLICATE KEY UPDATE `id`=`id`;

-- ----------------------------------------------------------------------------
-- Table: settings (16 rows)
-- ----------------------------------------------------------------------------
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('store_name', 'Pakistan Building Materials & paint store', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('currency', 'Rs.', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('invoice_prefix', 'INV-', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('tax_rate', '0', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('default_discount', '0', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('low_stock_threshold', '10', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('zakat_rate', '2.5', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('invoice_footer', 'Thank you for your business! Goods once sold can be exchanged within 7 days with original invoice.', '2026-09-05 06:14:28') ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('email', 'imtayazautos@gmail.com', '2026-09-12 18:19:09') ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('owner_name', 'Imtayaz Ali', '2026-09-12 18:19:09') ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('address', 'Kumber Bazar Lower Dir Maidan', '2026-09-12 18:19:09') ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('phone', '+92 300 5936652 / +92 300 1801818', '2026-09-12 18:19:09') ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('phone_primary', '+92 300 5936652', '2026-09-12 18:19:09') ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('phone_secondary', '+92 300 1801818', '2026-09-12 18:19:09') ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('allow_negative_stock', 'false', '2026-09-12 18:19:09') ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
INSERT INTO `settings` (`key`, `value`, `updated_at`) VALUES ('inventory_costing_method', 'FIFO', '2026-09-12 18:19:09') ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);

SET FOREIGN_KEY_CHECKS = 1;
