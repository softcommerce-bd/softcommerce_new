-- Order QR scanning + courier return (migration 2026_12_17_000100). Safe to run more than once.
CREATE TABLE IF NOT EXISTS `order_courier_returns` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `order_id` bigint unsigned NOT NULL,
  `picked_up_at` timestamp NULL DEFAULT NULL,
  `picked_up_by` bigint unsigned NULL DEFAULT NULL,
  `return_scanned_at` timestamp NULL DEFAULT NULL,
  `received_by` bigint unsigned NULL DEFAULT NULL,
  `return_cost` decimal(12,2) NULL DEFAULT NULL,
  `cost_entered_at` timestamp NULL DEFAULT NULL,
  `cost_entered_by` bigint unsigned NULL DEFAULT NULL,
  `payment_account_id` bigint unsigned NULL DEFAULT NULL,
  `expense_payment_id` bigint unsigned NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  UNIQUE KEY `order_courier_returns_order_id_unique` (`order_id`),
  KEY `order_courier_returns_expense_payment_id_index` (`expense_payment_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `order_scan_logs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `order_id` bigint unsigned NULL DEFAULT NULL,
  `user_id` bigint unsigned NULL DEFAULT NULL,
  `action` varchar(30) NOT NULL,
  `old_status` varchar(30) NULL DEFAULT NULL,
  `new_status` varchar(30) NULL DEFAULT NULL,
  `scanned_code` varchar(255) NULL DEFAULT NULL,
  `message` varchar(255) NULL DEFAULT NULL,
  `meta` text NULL,
  `ip` varchar(45) NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY `order_scan_logs_order_id_index` (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `permissions` (`name`,`section`,`guard_name`,`created_at`,`updated_at`)
SELECT 'scan_orders','orders','web',NOW(),NOW() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `permissions` WHERE `name`='scan_orders' AND `guard_name`='web');
INSERT INTO `permissions` (`name`,`section`,`guard_name`,`created_at`,`updated_at`)
SELECT 'manage_courier_return_cost','orders','web',NOW(),NOW() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `permissions` WHERE `name`='manage_courier_return_cost' AND `guard_name`='web');

-- roles that can already update the delivery status receive both
INSERT IGNORE INTO `role_has_permissions` (`permission_id`,`role_id`)
SELECT p.id, r.role_id FROM `permissions` p
JOIN (SELECT rp.role_id FROM `role_has_permissions` rp JOIN `permissions` b ON b.id=rp.permission_id AND b.name='update_order_delivery_status') r
WHERE p.name IN ('scan_orders','manage_courier_return_cost') AND p.guard_name='web';

INSERT INTO `chart_of_accounts` (`code`,`name`,`type`,`sub_type`,`opening_balance`,`current_balance`,`status`,`is_deleted`,`description`,`created_at`,`updated_at`)
SELECT 'SYS-CRET-DLV','Courier Return Delivery Expense','expense','expense',0,0,'active',0,'Manual courier return delivery cost, posted from the order page.',NOW(),NOW() FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `chart_of_accounts` WHERE (`name`='Courier Return Delivery Expense' AND `type`='expense') OR `code`='SYS-CRET-DLV');

INSERT INTO `migrations` (`migration`, `batch`)
SELECT '2026_12_17_000100_create_order_courier_return_tables', (SELECT COALESCE(MAX(`batch`), 0) + 1 FROM `migrations`) FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration`='2026_12_17_000100_create_order_courier_return_tables');
