-- =====================================================
-- Migration: Fashion Kingdom Schema Synchronization
-- Adds missing columns and tables safely to existing DB
-- =====================================================

-- 1. Add item_type and garment_category to products if missing
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'item_type');
SET @sql = IF(@col_exists = 0, 'ALTER TABLE `products` ADD COLUMN `item_type` ENUM(\'product\',\'material\') NOT NULL DEFAULT \'product\' AFTER `subcategory_id`', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'products' AND COLUMN_NAME = 'garment_category');
SET @sql = IF(@col_exists = 0, 'ALTER TABLE `products` ADD COLUMN `garment_category` VARCHAR(100) DEFAULT \'General\' AFTER `brand`', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. Ensure material_consumptions table exists
CREATE TABLE IF NOT EXISTS `material_consumptions` (
  `id`                  INT AUTO_INCREMENT PRIMARY KEY,
  `consumption_no`      VARCHAR(50)  UNIQUE NOT NULL,
  `production_date`     DATE         NOT NULL,
  `client_firm`         VARCHAR(150) DEFAULT NULL,
  `batch_order_no`      VARCHAR(100) DEFAULT NULL,
  `uniform_category`    VARCHAR(100) DEFAULT NULL,
  `garment_type`        VARCHAR(100) NOT NULL,
  `units_produced`      INT          NOT NULL DEFAULT 0,
  `finished_product_id` INT          DEFAULT NULL,
  `finished_variant_id` INT          DEFAULT NULL,
  `tailor_name`         VARCHAR(100) DEFAULT NULL,
  `total_fabric_meters` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `size_breakdown`      LONGTEXT     DEFAULT NULL,
  `notes`               TEXT,
  `created_by`          INT          DEFAULT NULL,
  `created_at`          TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
  INDEX (`production_date`),
  INDEX (`garment_type`),
  INDEX (`batch_order_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Ensure material_consumption_items table exists
CREATE TABLE IF NOT EXISTS `material_consumption_items` (
  `id`             INT AUTO_INCREMENT PRIMARY KEY,
  `consumption_id` INT          NOT NULL,
  `variant_id`     INT          NOT NULL,
  `material_role`  VARCHAR(50)  DEFAULT 'fabric',
  `qty_used`       DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `unit`           VARCHAR(20)  DEFAULT 'meters',
  `notes`          VARCHAR(255) DEFAULT NULL,
  FOREIGN KEY (`consumption_id`) REFERENCES `material_consumptions`(`id`) ON DELETE CASCADE,
  INDEX (`variant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
