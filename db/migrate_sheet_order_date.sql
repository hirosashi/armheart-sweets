-- 受注一覧：受注日（order_date）カラム追加
SET @col_exists := (
  SELECT COUNT(*)
    FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'order_sheets'
     AND COLUMN_NAME = 'order_date'
);
SET @sql := IF(
  @col_exists = 0,
  "ALTER TABLE order_sheets ADD COLUMN order_date DATE NULL COMMENT '受注日' AFTER qty, ADD KEY idx_os_order_date (order_date)",
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
