-- Smart QR POS (run once in phpMyAdmin > SQL, with the admin database selected). Safe to run twice.
-- Equivalent of the migrations 2026_12_16_000100_create_product_qr_tables and 2026_12_16_000200_add_smart_qr_permissions.
-- The barcode tables are not touched.

CREATE TABLE IF NOT EXISTS `product_qr_codes` (
  `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT,
  `product_id` int NOT NULL,
  `variant_id` int DEFAULT NULL,
  `qr_token` varchar(40) NOT NULL,
  `qr_type` enum('product','individual_unit') NOT NULL DEFAULT 'product',
  `unit_code` varchar(64) DEFAULT NULL,
  `scope_key` varchar(40) DEFAULT NULL,
  `status` enum('active','disabled') NOT NULL DEFAULT 'active',
  `generated_by` int UNSIGNED DEFAULT NULL,
  `print_count` int UNSIGNED NOT NULL DEFAULT 0,
  `last_printed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `product_qr_codes_qr_token_unique` (`qr_token`),
  UNIQUE KEY `product_qr_codes_unit_code_unique` (`unit_code`),
  UNIQUE KEY `product_qr_codes_scope_key_unique` (`scope_key`),
  KEY `product_qr_codes_product_variant_index` (`product_id`,`variant_id`),
  KEY `product_qr_codes_status_index` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `product_qr_logs` (
  `id` bigint UNSIGNED NOT NULL AUTO_INCREMENT,
  `product_qr_code_id` bigint UNSIGNED DEFAULT NULL,
  `user_id` int UNSIGNED DEFAULT NULL,
  `action` varchar(30) NOT NULL,
  `copies` int UNSIGNED DEFAULT NULL,
  `meta` text,
  `ip_address` varchar(45) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `product_qr_logs_code_index` (`product_qr_code_id`),
  KEY `product_qr_logs_action_index` (`action`,`created_at`),
  KEY `product_qr_logs_user_index` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Optional foreign keys. Run these only when `products`, `product_stocks` and `users` are InnoDB (phpMyAdmin > table > Operations shows the engine);
-- on MyISAM they fail with errno 150 and can be skipped, the module works without them.
-- ALTER TABLE `product_qr_codes` ADD CONSTRAINT `product_qr_codes_product_fk` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`) ON DELETE CASCADE;
-- ALTER TABLE `product_qr_codes` ADD CONSTRAINT `product_qr_codes_variant_fk` FOREIGN KEY (`variant_id`) REFERENCES `product_stocks` (`id`) ON DELETE CASCADE;
-- ALTER TABLE `product_qr_codes` ADD CONSTRAINT `product_qr_codes_user_fk` FOREIGN KEY (`generated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;
-- ALTER TABLE `product_qr_logs` ADD CONSTRAINT `product_qr_logs_code_fk` FOREIGN KEY (`product_qr_code_id`) REFERENCES `product_qr_codes` (`id`) ON DELETE SET NULL;

-- Permissions
INSERT INTO `permissions` (`name`, `section`, `guard_name`, `created_at`, `updated_at`)
SELECT n, 'pos_system', 'web', NOW(), NOW() FROM (SELECT 'smart_qr_pos' AS n UNION SELECT 'manage_qr_codes' UNION SELECT 'print_qr_labels') x
WHERE NOT EXISTS (SELECT 1 FROM `permissions` p WHERE p.`name` = x.n AND p.`guard_name` = 'web');

-- Roles that can already use the POS keep working: they receive the three new permissions
INSERT IGNORE INTO `role_has_permissions` (`permission_id`, `role_id`)
SELECT np.`id`, r.`role_id`
FROM `role_has_permissions` r
JOIN `permissions` pm ON pm.`id` = r.`permission_id` AND pm.`name` = 'pos_manager' AND pm.`guard_name` = 'web'
JOIN `permissions` np ON np.`name` IN ('smart_qr_pos','manage_qr_codes','print_qr_labels') AND np.`guard_name` = 'web';
