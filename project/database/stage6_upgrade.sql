-- ==========================================================
-- Stage 6 upgrade: shelf life per material
-- Run ONCE in phpMyAdmin: select vada_inventory > SQL tab > paste > Go.
-- Safe to run twice: it skips the column if it already exists.
-- ==========================================================

USE vada_inventory;

SET @has_col = (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'materials' AND COLUMN_NAME = 'shelf_life_days'
);
SET @sql = IF(@has_col = 0,
  'ALTER TABLE materials ADD COLUMN shelf_life_days SMALLINT UNSIGNED NULL AFTER latest_price',
  'SELECT "shelf_life_days already exists" AS info');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Fill in typical shelf life for materials you already added (only where it is still empty).
-- You can change any of these later by editing the material.
UPDATE materials SET shelf_life_days = 2  WHERE shelf_life_days IS NULL AND (LOWER(name) LIKE '%pav%' OR LOWER(name) LIKE '%bun%' OR LOWER(name) LIKE '%milk%');
UPDATE materials SET shelf_life_days = 3  WHERE shelf_life_days IS NULL AND (LOWER(name) LIKE '%bread%' OR LOWER(name) LIKE '%coriander%');
UPDATE materials SET shelf_life_days = 4  WHERE shelf_life_days IS NULL AND LOWER(name) LIKE '%curd%';
UPDATE materials SET shelf_life_days = 5  WHERE shelf_life_days IS NULL AND (LOWER(name) LIKE '%paneer%' OR LOWER(name) LIKE '%chilli%' OR LOWER(name) LIKE '%chili%' OR LOWER(name) LIKE '%curry leav%');
UPDATE materials SET shelf_life_days = 20 WHERE shelf_life_days IS NULL AND (LOWER(name) LIKE '%potato%' OR LOWER(name) LIKE '%onion%');
