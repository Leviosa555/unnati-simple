-- Migration: Material Wastage & Yield Variance Tracking
-- Safe and idempotent migration for Fashion Kingdom

CREATE TABLE IF NOT EXISTS `material_wastage_logs` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `consumption_id` INT DEFAULT NULL,
  `consumption_no` VARCHAR(50) DEFAULT NULL,
  `production_date` DATE NOT NULL,
  `client_firm` VARCHAR(150) DEFAULT NULL,
  `garment_type` VARCHAR(100) DEFAULT NULL,
  `tailor_name` VARCHAR(100) DEFAULT NULL,
  `units_produced` INT NOT NULL DEFAULT 0,
  `theoretical_units` INT NOT NULL DEFAULT 0,
  `variant_id` INT DEFAULT NULL,
  `material_role` VARCHAR(50) DEFAULT 'fabric',
  `material_name` VARCHAR(150) NOT NULL,
  `allocated_qty` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `standard_needed_qty` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `wasted_qty` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `returned_qty` DECIMAL(10,2) NOT NULL DEFAULT 0.00,
  `unit` VARCHAR(20) DEFAULT 'meters',
  `disposition` ENUM('returned_to_stock', 'scrapped', 'split') NOT NULL DEFAULT 'scrapped',
  `reason` VARCHAR(150) NOT NULL,
  `notes` TEXT DEFAULT NULL,
  `created_by` INT NOT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX (`consumption_id`),
  INDEX (`variant_id`),
  INDEX (`production_date`),
  INDEX (`reason`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Add helper columns to material_consumptions if not present
SET @dbname = DATABASE();
SET @tablename = "material_consumptions";

SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @dbname
      AND TABLE_NAME = @tablename
      AND COLUMN_NAME = "theoretical_units"
  ) > 0,
  "SELECT 1",
  "ALTER TABLE material_consumptions ADD COLUMN `theoretical_units` INT DEFAULT 0 AFTER `units_produced`;"
));
PREPARE alterIfNotExists FROM @preparedStatement;
EXECUTE alterIfNotExists;
DEALLOCATE PREPARE alterIfNotExists;

SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @dbname
      AND TABLE_NAME = @tablename
      AND COLUMN_NAME = "wasted_fabric_meters"
  ) > 0,
  "SELECT 1",
  "ALTER TABLE material_consumptions ADD COLUMN `wasted_fabric_meters` DECIMAL(10,2) DEFAULT 0.00 AFTER `total_fabric_meters`;"
));
PREPARE alterIfNotExists FROM @preparedStatement;
EXECUTE alterIfNotExists;
DEALLOCATE PREPARE alterIfNotExists;

SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @dbname
      AND TABLE_NAME = @tablename
      AND COLUMN_NAME = "wastage_disposition"
  ) > 0,
  "SELECT 1",
  "ALTER TABLE material_consumptions ADD COLUMN `wastage_disposition` VARCHAR(50) DEFAULT 'returned_to_stock' AFTER `wasted_fabric_meters`;"
));
PREPARE alterIfNotExists FROM @preparedStatement;
EXECUTE alterIfNotExists;
DEALLOCATE PREPARE alterIfNotExists;

SET @preparedStatement = (SELECT IF(
  (
    SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @dbname
      AND TABLE_NAME = @tablename
      AND COLUMN_NAME = "wastage_reason"
  ) > 0,
  "SELECT 1",
  "ALTER TABLE material_consumptions ADD COLUMN `wastage_reason` VARCHAR(150) DEFAULT NULL AFTER `wastage_disposition`;"
));
PREPARE alterIfNotExists FROM @preparedStatement;
EXECUTE alterIfNotExists;
DEALLOCATE PREPARE alterIfNotExists;
