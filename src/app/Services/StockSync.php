<?php
namespace App\Services;

use App\Core\Auth;
use App\Core\Db;

/**
 * 在庫の自動連動。
 * - 発注の納品（済・納品数入力）で在庫を加算し、変更・取消時は差分だけ戻す。
 * - 原材料発注一覧の登録・保存（受注）で使用量を在庫から減算し、変更・削除時は差分だけ調整する。
 */
class StockSync
{
    private const EPS = 0.0005;

    /** 発注（納品済数）の増減を在庫へ反映する */
    public static function syncOrder(int $orderId): void
    {
        $order = Db::one('SELECT id, order_no, status, deleted_at FROM purchase_orders WHERE id = ?', [$orderId]);
        if ($order === null) {
            return;
        }
        $active = $order['deleted_at'] === null && $order['status'] !== 'canceled';
        $items  = Db::all(
            'SELECT i.id, i.material_id, i.received_qty, i.stocked_qty, i.stocked_received_qty, m.purchase_qty
               FROM purchase_order_items i
               JOIN materials m ON m.id = i.material_id
              WHERE i.order_id = ?
              ORDER BY i.material_id, i.id
              FOR UPDATE',
            [$orderId]
        );
        foreach ($items as $item) {
            $beforeQty = round((float)$item['stocked_qty'], 3);
            $beforeRec = round((float)$item['stocked_received_qty'], 3);
            $targetRec = $active ? round((float)$item['received_qty'], 3) : 0.0;
            $diffRec   = round($targetRec - $beforeRec, 3);
            if (abs($diffRec) < self::EPS) {
                continue;
            }
            $factor = (float)$item['purchase_qty'] > 0 ? (float)$item['purchase_qty'] : 1.0;
            if ($targetRec < self::EPS) {
                $targetQty = 0.0;
            } elseif ($diffRec > 0) {
                $targetQty = round($beforeQty + $diffRec * $factor, 3);
            } else {
                $avgUnit   = $beforeRec > self::EPS ? ($beforeQty / $beforeRec) : $factor;
                $targetQty = round(max(0.0, $beforeQty + $diffRec * $avgUnit), 3);
            }
            $delta = round($targetQty - $beforeQty, 3);
            if (abs($delta) >= self::EPS) {
                self::applyDelta((int)$item['material_id'], $delta, 'receive', '納品反映（' . $order['order_no'] . '）');
            }
            Db::exec(
                'UPDATE purchase_order_items SET stocked_qty = ?, stocked_received_qty = ? WHERE id = ?',
                [$targetQty, $targetRec, (int)$item['id']]
            );
        }
    }

    /** 在庫を動かさず、発注の反映済み量だけ基準値として記録する（Excel取り込み用） */
    public static function seedOrder(int $orderId): void
    {
        Db::exec(
            "UPDATE purchase_order_items i
               JOIN purchase_orders o ON o.id = i.order_id
               JOIN materials m ON m.id = i.material_id
                SET i.stocked_received_qty = CASE
                      WHEN o.deleted_at IS NULL AND o.status <> 'canceled'
                      THEN i.received_qty
                      ELSE 0
                    END,
                    i.stocked_qty = CASE
                      WHEN o.deleted_at IS NULL AND o.status <> 'canceled'
                      THEN ROUND(i.received_qty * COALESCE(NULLIF(m.purchase_qty, 0), 1), 3)
                      ELSE 0
                    END
              WHERE i.order_id = ?",
            [$orderId]
        );
    }

    /** 原材料発注一覧（受注）の使用量（原材料＋資材）の差分を在庫へ反映する */
    public static function syncSheet(int $sheetId): void
    {
        $sheet   = OrderSheet::find($sheetId);
        $targets = $sheet !== null ? self::sheetUsageMap($sheet) : [];
        $current = [];
        foreach (Db::all('SELECT material_id, qty FROM order_sheet_deductions WHERE sheet_id = ? ORDER BY material_id FOR UPDATE', [$sheetId]) as $r) {
            $current[(int)$r['material_id']] = (float)$r['qty'];
        }
        $mids = array_unique(array_merge(array_keys($targets), array_keys($current)));
        sort($mids);
        $note = $sheet !== null
            ? ('受注（' . $sheet['product_name'] . '・' . (int)$sheet['qty'] . '）')
            : ('受注削除（シート#' . $sheetId . '）');

        foreach ($mids as $mid) {
            $want = round($targets[$mid] ?? 0.0, 3);
            $done = round($current[$mid] ?? 0.0, 3);
            $diff = round($want - $done, 3);
            if (abs($diff) < self::EPS) {
                continue;
            }
            self::applyDelta((int)$mid, -$diff, 'consume', $note);
            if ($want >= self::EPS) {
                Db::exec(
                    'INSERT INTO order_sheet_deductions (sheet_id, material_id, qty) VALUES (?,?,?)
                     ON DUPLICATE KEY UPDATE qty = VALUES(qty)',
                    [$sheetId, (int)$mid, $want]
                );
            } else {
                Db::exec('DELETE FROM order_sheet_deductions WHERE sheet_id = ? AND material_id = ?', [$sheetId, (int)$mid]);
            }
        }
    }

    /** 在庫を動かさず、シートの現在使用量だけ引き落とし基準値として記録する（Excel取り込み用） */
    public static function seedSheet(int $sheetId): void
    {
        Db::exec('DELETE FROM order_sheet_deductions WHERE sheet_id = ?', [$sheetId]);
        $sheet = OrderSheet::find($sheetId);
        if ($sheet === null) {
            return;
        }
        foreach (self::sheetUsageMap($sheet) as $mid => $qty) {
            Db::exec(
                'INSERT INTO order_sheet_deductions (sheet_id, material_id, qty) VALUES (?,?,?)',
                [$sheetId, (int)$mid, $qty]
            );
        }
    }

    /** シート1件の材料別使用量（部位の原材料＋資材） */
    private static function sheetUsageMap(array $sheet): array
    {
        $map = [];
        foreach (OrderSheet::parts($sheet) as $part) {
            foreach ($part['rows'] as $r) {
                $mid = (int)$r['material_id'];
                $map[$mid] = ($map[$mid] ?? 0.0) + (float)$r['use_qty'];
            }
        }
        foreach (OrderSheet::packs((int)$sheet['id']) as $r) {
            $mid = (int)$r['material_id'];
            $map[$mid] = ($map[$mid] ?? 0.0) + (float)$r['use_qty'];
        }
        $out = [];
        foreach ($map as $mid => $qty) {
            $rounded = round($qty, 3);
            if ($rounded >= self::EPS) {
                $out[$mid] = $rounded;
            }
        }
        return $out;
    }

    /** 在庫ロットに差分を加減算し、調整履歴へ記録する */
    private static function applyDelta(int $materialId, float $delta, string $reason, string $note): void
    {
        if (abs($delta) < self::EPS) {
            return;
        }
        $managed = Db::value('SELECT is_stock_managed FROM materials WHERE id = ? AND deleted_at IS NULL FOR UPDATE', [$materialId]);
        if ((int)$managed !== 1) {
            return;
        }
        $lots = Db::all(
            'SELECT id, qty FROM inventory WHERE material_id = ? ORDER BY expiry_date IS NULL, expiry_date, id FOR UPDATE',
            [$materialId]
        );
        if ($lots === []) {
            $after = round($delta, 3);
            $invId = Db::insert(
                'INSERT INTO inventory (material_id, lot_no, qty, updated_by) VALUES (?, NULL, ?, ?)',
                [$materialId, $after, Auth::id()]
            );
            self::logAdjustment($invId, $materialId, null, $after, $reason, $note);
            return;
        }
        if ($delta > 0) {
            $lot    = $lots[0];
            $before = (float)$lot['qty'];
            $after  = round($before + $delta, 3);
            Db::exec('UPDATE inventory SET qty = ?, updated_by = ? WHERE id = ?', [$after, Auth::id(), (int)$lot['id']]);
            self::logAdjustment((int)$lot['id'], $materialId, $before, $after, $reason, $note);
            return;
        }

        // 減算：賞味期限が近い正のロットから優先して引き、足りない分は先頭ロットをマイナスにする
        $remain = round(-$delta, 3);
        $changes = [];
        foreach ($lots as $idx => $lot) {
            $q = (float)$lot['qty'];
            if ($q <= 0 || $remain < self::EPS) {
                continue;
            }
            $take = min($q, $remain);
            $lots[$idx]['qty'] = round($q - $take, 3);
            $changes[(int)$lot['id']] = ['before' => $q, 'after' => $lots[$idx]['qty']];
            $remain = round($remain - $take, 3);
        }
        if ($remain >= self::EPS) {
            $firstId = (int)$lots[0]['id'];
            $before  = isset($changes[$firstId]) ? $changes[$firstId]['before'] : (float)$lots[0]['qty'];
            $after   = round((float)$lots[0]['qty'] - $remain, 3);
            $changes[$firstId] = ['before' => $before, 'after' => $after];
        }
        foreach ($changes as $invId => $c) {
            Db::exec('UPDATE inventory SET qty = ?, updated_by = ? WHERE id = ?', [$c['after'], Auth::id(), $invId]);
            self::logAdjustment($invId, $materialId, $c['before'], $c['after'], $reason, $note);
        }
    }

    private static function logAdjustment(int $invId, int $materialId, ?float $before, float $after, string $reason, string $note): void
    {
        Db::exec(
            'INSERT INTO inventory_adjustments (inventory_id, material_id, before_qty, after_qty, reason, note, created_by)
             VALUES (?,?,?,?,?,?,?)',
            [$invId, $materialId, $before, $after, $reason, mb_substr($note, 0, 255), Auth::id()]
        );
    }
}
