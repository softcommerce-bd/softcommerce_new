-- Dashboard "Today's Snapshot": indexes for the orders queries. Run once in phpMyAdmin.
-- If MySQL answers "Duplicate key name", that index already exists: skip that line.
ALTER TABLE `orders` ADD INDEX `orders_created_at_idx` (`created_at`);
ALTER TABLE `orders` ADD INDEX `orders_status_created_idx` (`delivery_status`, `created_at`);

-- rollback
-- ALTER TABLE `orders` DROP INDEX `orders_created_at_idx`;
-- ALTER TABLE `orders` DROP INDEX `orders_status_created_idx`;
