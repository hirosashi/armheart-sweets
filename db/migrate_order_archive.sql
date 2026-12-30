-- 発注の管理：商品（原材料発注一覧）ごとのアーカイブ機能用カラム追加
SET @col_exists := (
  SELECT COUNT(*)
    FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
     AND TABLE_NAME = 'order_sheets'
     AND COLUMN_NAME = 'archived_at'
);
SET @sql := IF(
  @col_exists = 0,
  "ALTER TABLE order_sheets ADD COLUMN archived_at DATETIME NULL COMMENT '発注の管理からアーカイブした日時' AFTER note, ADD KEY idx_os_archived (archived_at)",
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
