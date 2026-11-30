-- Equivalent of: php artisan migrate
-- (just the one pending migration: 2026_10_20_000000_add_soft_deletes_to_catalog_and_customers_tables)
-- Run this ONCE via phpMyAdmin's SQL tab (or Import tab) on the production database.

ALTER TABLE `brands` ADD COLUMN IF NOT EXISTS `deleted_at` TIMESTAMP NULL DEFAULT NULL;
ALTER TABLE `product_types` ADD COLUMN IF NOT EXISTS `deleted_at` TIMESTAMP NULL DEFAULT NULL;
ALTER TABLE `colors` ADD COLUMN IF NOT EXISTS `deleted_at` TIMESTAMP NULL DEFAULT NULL;
ALTER TABLE `product_models` ADD COLUMN IF NOT EXISTS `deleted_at` TIMESTAMP NULL DEFAULT NULL;
ALTER TABLE `customers` ADD COLUMN IF NOT EXISTS `deleted_at` TIMESTAMP NULL DEFAULT NULL;

-- Tell Laravel this migration has already run, so a future `php artisan migrate`
-- (once PDO is fixed) won't try to run it again and fail on "column already exists".
INSERT INTO `migrations` (`migration`, `batch`)
VALUES (
  '2026_10_20_000000_add_soft_deletes_to_catalog_and_customers_tables',
  (SELECT MAX(`batch`) + 1 FROM `migrations`)
);
