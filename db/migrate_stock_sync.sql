-- 在庫の自動連動（納品で＋、原材料発注一覧の受注登録・変更で−）用の追加。
-- 既存の在庫数（inventory）は遡って変更せず、既存の納品済み発注・既存シートを基準値として記録する。

ALTER TABLE purchase_order_items
  ADD COLUMN stocked_qty      DECIMAL(12,3) NOT NULL DEFAULT 0 COMMENT '在庫へ反映済みの納品量（管理単位）' AFTER received_qty,
  ADD COLUMN stocked_unit_qty DECIMAL(12,3) NULL COMMENT '在庫反映時の1荷姿あたり換算量（荷姿未設定時はNULL）' AFTER stocked_qty;

UPDATE purchase_order_items i
  JOIN purchase_orders o ON o.id = i.order_id
  JOIN materials m ON m.id = i.material_id
   SET i.stocked_unit_qty = CASE
         WHEN o.deleted_at IS NULL AND o.status <> 'canceled' AND i.received_qty > 0 AND m.purchase_qty > 0
         THEN m.purchase_qty
         ELSE NULL
       END,
       i.stocked_qty = CASE
         WHEN o.deleted_at IS NULL AND o.status <> 'canceled'
         THEN ROUND(i.received_qty * COALESCE(NULLIF(m.purchase_qty, 0), 1), 3)
         ELSE 0
       END;

CREATE TABLE IF NOT EXISTS order_sheet_deductions (
  sheet_id    INT UNSIGNED  NOT NULL,
  material_id INT UNSIGNED  NOT NULL,
  qty         DECIMAL(12,3) NOT NULL DEFAULT 0 COMMENT '在庫から引き落とし済みの量（管理単位）',
  updated_at  DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (sheet_id, material_id),
  KEY idx_osd_material (material_id),
  CONSTRAINT fk_osd_sheet    FOREIGN KEY (sheet_id)    REFERENCES order_sheets(id) ON DELETE CASCADE,
  CONSTRAINT fk_osd_material FOREIGN KEY (material_id) REFERENCES materials(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='原材料発注一覧の受注に伴う在庫引き落とし記録';

INSERT INTO order_sheet_deductions (sheet_id, material_id, qty)
SELECT sheet_id, material_id, ROUND(SUM(use_qty), 3) AS total_qty
  FROM (
    SELECT s.id AS sheet_id, pm.material_id,
           pm.qty * (
             CASE
               WHEN s.qty > 0 AND (
                 CASE
                   WHEN pp.batch_pieces IS NOT NULL THEN pp.batch_pieces
                   WHEN pp.fill_qty > 0 AND pp.use_pieces > 0
                     THEN ROUND(p.yield_rate * p.batch_total_qty * pp.pieces_per_fill / (pp.fill_qty * pp.use_pieces), 1)
                   ELSE NULL
                 END
               ) > 0
               THEN CEIL(s.qty / (
                 CASE
                   WHEN pp.batch_pieces IS NOT NULL THEN pp.batch_pieces
                   WHEN pp.fill_qty > 0 AND pp.use_pieces > 0
                     THEN ROUND(p.yield_rate * p.batch_total_qty * pp.pieces_per_fill / (pp.fill_qty * pp.use_pieces), 1)
                   ELSE NULL
                 END
               ))
               ELSE 0
             END
           ) AS use_qty
      FROM order_sheets s
      JOIN product_parts pp ON pp.product_id = s.product_id
      JOIN parts p ON p.id = pp.part_id AND p.deleted_at IS NULL
      JOIN part_materials pm ON pm.part_id = p.id
      JOIN materials m ON m.id = pm.material_id AND m.deleted_at IS NULL
     WHERE s.deleted_at IS NULL
    UNION ALL
    SELECT s.id AS sheet_id, sp.material_id, IFNULL(sp.use_qty, 0) AS use_qty
      FROM order_sheets s
      JOIN order_sheet_packs sp ON sp.sheet_id = s.id
      JOIN materials m ON m.id = sp.material_id AND m.deleted_at IS NULL
     WHERE s.deleted_at IS NULL
  ) t
 GROUP BY sheet_id, material_id
HAVING ROUND(SUM(use_qty), 3) > 0
ON DUPLICATE KEY UPDATE qty = VALUES(qty);
