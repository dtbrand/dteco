-- Columns the PHP code reads/writes on `banners` that the repo migrations fail to add
-- (2026_09_12_000005 expects an `image` column the master schema names `image_url`).
ALTER TABLE `banners` ADD COLUMN IF NOT EXISTS `placement` VARCHAR(50) NULL AFTER `banner_type`;
ALTER TABLE `banners` ADD COLUMN IF NOT EXISTS `image` VARCHAR(255) NULL AFTER `image_url`;
ALTER TABLE `banners` ADD COLUMN IF NOT EXISTS `image_mobile` VARCHAR(255) NULL AFTER `image`;
ALTER TABLE `banners` ADD COLUMN IF NOT EXISTS `bg_color` VARCHAR(50) NOT NULL DEFAULT '#181512' AFTER `image_mobile`;
ALTER TABLE `banners` ADD COLUMN IF NOT EXISTS `cta_url` VARCHAR(255) NULL AFTER `cta_link`;
ALTER TABLE `banners` ADD COLUMN IF NOT EXISTS `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP;
ALTER TABLE `banners` ADD COLUMN IF NOT EXISTS `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP;
ALTER TABLE `banners` MODIFY `image_url` VARCHAR(255) NULL;
UPDATE `banners` SET `image` = `image_url` WHERE `image` IS NULL;
UPDATE `banners` SET `cta_url` = `cta_link` WHERE `cta_url` IS NULL;
