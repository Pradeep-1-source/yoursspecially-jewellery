-- ==========================================================
-- YoursSpeciallyJewellery - Safe Coupon Management Migration
-- Compatible with MySQL 5.7+ / 8.0+ / MariaDB (Hostinger)
-- Preserves all existing tables and data.
-- ==========================================================

-- 1. Extend coupons table with description, per_customer_limit, and timestamps
ALTER TABLE `coupons`
  ADD COLUMN `description` VARCHAR(255) DEFAULT NULL AFTER `code`,
  ADD COLUMN `per_customer_limit` INT DEFAULT NULL AFTER `usage_limit`,
  ADD COLUMN `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  ADD COLUMN `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP;

-- 2. Extend orders table to store applied coupon_id and coupon_code alongside discount
ALTER TABLE `orders`
  ADD COLUMN `coupon_id` INT UNSIGNED DEFAULT NULL AFTER `discount`,
  ADD COLUMN `coupon_code` VARCHAR(50) DEFAULT NULL AFTER `coupon_id`,
  ADD INDEX `idx_order_coupon` (`coupon_id`);

-- 3. Create coupon_usages tracking table for atomic usage & per-customer enforcement
CREATE TABLE IF NOT EXISTS `coupon_usages` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `coupon_id` INT UNSIGNED NOT NULL,
  `coupon_code` VARCHAR(50) NOT NULL,
  `order_id` INT UNSIGNED NOT NULL,
  `customer_id` INT UNSIGNED DEFAULT NULL,
  `customer_email` VARCHAR(150) DEFAULT NULL,
  `customer_phone` VARCHAR(20) DEFAULT NULL,
  `discount_amount` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `status` ENUM('reserved','completed','released') NOT NULL DEFAULT 'reserved',
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_cu_order` (`order_id`),
  INDEX `idx_cu_coupon_status` (`coupon_id`, `status`),
  INDEX `idx_cu_customer` (`customer_id`),
  INDEX `idx_cu_email` (`customer_email`),
  INDEX `idx_cu_phone` (`customer_phone`),
  CONSTRAINT `fk_cu_coupon` FOREIGN KEY (`coupon_id`) REFERENCES `coupons` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cu_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
