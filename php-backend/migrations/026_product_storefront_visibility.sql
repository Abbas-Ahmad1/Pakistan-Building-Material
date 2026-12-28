-- 026: per-product storefront visibility.
-- Products added for POS/admin/cashier only (e.g. paint price-list items
-- with no picture) must not appear on the public storefront.
ALTER TABLE `products`
  ADD COLUMN `show_on_storefront` TINYINT(1) NOT NULL DEFAULT 1 AFTER `image_url`;

-- Hide the paint price-list products already added to the demo.
UPDATE `products` SET `show_on_storefront` = 0
WHERE `sku` LIKE 'PNT-PET-%' OR `sku` LIKE 'PNT-NCC-%';
