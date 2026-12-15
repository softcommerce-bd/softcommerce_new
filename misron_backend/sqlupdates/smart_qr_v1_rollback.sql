-- Removes Smart QR POS data. The QR labels already printed will stop resolving. Run only if you are sure.
DELETE rp FROM `role_has_permissions` rp JOIN `permissions` p ON p.`id` = rp.`permission_id` WHERE p.`name` IN ('smart_qr_pos','manage_qr_codes','print_qr_labels');
DELETE FROM `model_has_permissions` WHERE `permission_id` IN (SELECT `id` FROM `permissions` WHERE `name` IN ('smart_qr_pos','manage_qr_codes','print_qr_labels'));
DELETE FROM `permissions` WHERE `name` IN ('smart_qr_pos','manage_qr_codes','print_qr_labels');
DROP TABLE IF EXISTS `product_qr_logs`;
DROP TABLE IF EXISTS `product_qr_codes`;
