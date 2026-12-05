-- Wishlist price-drop alerts: remember the price each item was saved at and the last price we alerted on.
ALTER TABLE `wishlist_items`
  ADD COLUMN IF NOT EXISTS `saved_price` DECIMAL(12,2) NULL,
  ADD COLUMN IF NOT EXISTS `alerted_price` DECIMAL(12,2) NULL,
  ADD COLUMN IF NOT EXISTS `alerted_at` DATETIME NULL;

CREATE TABLE IF NOT EXISTS `cron_runs` (
  `run_id` VARCHAR(100) NOT NULL PRIMARY KEY,
  `job` VARCHAR(50) NOT NULL,
  `started_at` DATETIME NOT NULL,
  `finished_at` DATETIME NULL,
  `result` TEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `notification_templates`
  (`template_key`, `channel`, `title`, `subject`, `category`, `content`, `variables_json`, `is_active`, `meta_template_id`, `created_at`, `updated_at`)
VALUES
  ('dt_price_drop_email', 'email', 'Wishlist Price Drop Email',
   'Price drop on {{item_count}} item(s) in your wishlist',
   'Marketing',
   'Dear {{customer_name}},\n\nGood news! The price has dropped on {{item_count}} item(s) you saved:\n\n{{items}}\n\nShop them now: {{wishlist_url}}\n\nWarm regards,\nDT Brand''s',
   '["customer_name","item_count","items","wishlist_url"]', 1, NULL, NOW(), NOW()),
  ('dt_price_drop_wa', 'whatsapp', 'Wishlist Price Drop WhatsApp', NULL,
   'Marketing',
   'Namaste {{customer_name}}! The price dropped on {{item_count}} item(s) in your DT Brand''s wishlist: {{items_short}}. Shop now: {{wishlist_url}}',
   '["customer_name","item_count","items_short","wishlist_url"]', 1, 'dt_price_drop_alert', NOW(), NOW());

INSERT IGNORE INTO `settings` (`key_name`, `value`) VALUES
  ('price_drop_alerts_email', '1'),
  ('price_drop_alerts_whatsapp', '1');

-- Provider rows shipped with made-up credentials and a fake "operational" status; real config now comes from .env.
UPDATE `notification_providers` SET `config_json` = '{}', `status` = 'unconfigured', `last_health_check` = NULL, `latency_ms` = NULL, `last_error` = NULL;
