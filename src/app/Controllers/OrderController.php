<?php
namespace App\Controllers;

use App\Core\App;
use App\Core\Auth;
use App\Core\Clock;
use App\Core\Csrf;
use App\Core\Db;
use App\Core\OperationLog;
use App\Core\Session;
use App\Core\View;
use App\Services\Orders;
use App\Services\StockSync;

class OrderController
{
    public const STATUS_LABELS = [
        'draft'     => '未発注',
        'ordered'   => '発注済',
        'partial'   => '一部納品',
        'delivered' => '納品済',
        'canceled'  => '取消',
    ];

    /** ボタンで直接変えられる状態（一部納品は品目の納品数から自動で決まる） */
    public const MANUAL_STATUSES = ['draft', 'ordered', 'delivered', 'canceled'];

    /** 発注の一覧（未アーカイブの商品ごとブロック表示） */
    public static function index(): void
    {
        self::renderList(false);
    }

    /** アーカイブ済み商品の発注一覧 */
    public static function archived(): void
    {
        self::renderList(true);
    }

    /** 商品（原材料発注一覧）のアーカイブ／解除 */
    public static function archive(): void
    {
        Auth::requireLogin();
        Csrf::verify();
        if (!Auth::can('order')) {
            Session::flash('warn', 'この操作をする権限がありません。');
            App::redirect('/orders');
        }

        $sheetId   = (int)($_POST['sheet_id'] ?? 0);
        $unarchive = (string)($_POST['action'] ?? '') === 'unarchive';
        $sheet     = Db::one(
            'SELECT sh.id, pr.name AS product_name
               FROM order_sheets sh
               JOIN products pr ON pr.id = sh.product_id
              WHERE sh.id = ? AND sh.deleted_at IS NULL',
            [$sheetId]
        );
        if ($sheet === null) {
            App::redirect($unarchive ? '/orders/archived' : '/orders');
        }

        Db::exec(
            'UPDATE order_sheets SET archived_at = ?, updated_by = ? WHERE id = ?',
            [$unarchive ? null : Clock::now(), Auth::id(), $sheetId]
        );
        OperationLog::write(
            'update',
            'order_sheets',
            (string)$sheetId,
            ($unarchive ? 'アーカイブを解除しました：' : '発注の管理からアーカイブしました：') . $sheet['product_name']
        );
        Session::flash(
            'info',
            '「' . $sheet['product_name'] . '」を' . ($unarchive ? '発注の管理へ戻しました。' : 'アーカイブしました。')
        );
        App::redirect($unarchive ? '/orders/archived' : '/orders');
    }

    private static function renderList(bool $archived): void
    {
        Auth::requireLogin();

        $status = (string)($_GET['status'] ?? '');
        $params = [];
        $where  = 'o.deleted_at IS NULL';
        $where .= $archived
            ? ' AND sh.id IS NOT NULL AND sh.archived_at IS NOT NULL'
            : ' AND (sh.id IS NULL OR sh.archived_at IS NULL)';
        if (isset(self::STATUS_LABELS[$status])) {
            $where .= ' AND o.status = ?';
            $params[] = $status;
        }

        $orders = Db::all(
            "SELECT o.*, s.name AS supplier_name, c.name AS company_name,
                    pr.name AS sheet_product_name, sh.qty AS sheet_qty, sh.archived_at AS sheet_archived_at,
                    (SELECT COUNT(*) FROM purchase_order_items i WHERE i.order_id = o.id) AS item_count
               FROM purchase_orders o
               LEFT JOIN suppliers s ON s.id = o.supplier_id
          LEFT JOIN companies c ON c.id = o.company_id
          LEFT JOIN order_sheets sh ON sh.id = o.sheet_id AND sh.deleted_at IS NULL
          LEFT JOIN products pr ON pr.id = sh.product_id
              WHERE {$where}
              ORDER BY COALESCE(sh.id, 0) DESC, o.order_date DESC, o.id DESC",
            $params
        );

        $orderIds  = array_column($orders, 'id');
        $summaries = Orders::itemSummaries($orderIds);

        // 商品（シート）ごとにブロック化
        $groups = [];
        foreach ($orders as $o) {
            $sid = !empty($o['sheet_id']) && !empty($o['sheet_product_name']) ? (int)$o['sheet_id'] : 0;
            $key = $sid > 0 ? 's-' . $sid : 'other';
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'sheet_id'        => $sid,
                    'product_name'    => $sid > 0 ? (string)$o['sheet_product_name'] : 'その他（一覧に紐づかない発注）',
                    'sheet_qty'       => $o['sheet_qty'],
                    'archived_at'     => $o['sheet_archived_at'],
                    'orders'          => [],
                    'active_count'    => 0,
                    'delivered_count' => 0,
                ];
            }
            $oid = (int)$o['id'];
            $sum = $summaries[$oid] ?? ['names' => [], 'makers' => []];
            $o['item_label']  = implode('、', $sum['names']);
            $o['maker_label'] = $sum['makers'] !== [] ? implode('、', $sum['makers']) : (string)($o['supplier_name'] ?? '');
            $groups[$key]['orders'][] = $o;
            if ($o['status'] !== 'canceled') {
                $groups[$key]['active_count']++;
                if ($o['status'] === 'delivered') {
                    $groups[$key]['delivered_count']++;
                }
            }
        }
        foreach ($groups as &$g) {
            $g['all_delivered'] = $g['active_count'] > 0 && $g['delivered_count'] === $g['active_count'];
        }
        unset($g);

        $archivedCount = (int)Db::value(
            'SELECT COUNT(DISTINCT sh.id)
               FROM order_sheets sh
               JOIN purchase_orders o ON o.sheet_id = sh.id AND o.deleted_at IS NULL
              WHERE sh.deleted_at IS NULL AND sh.archived_at IS NOT NULL'
        );

        View::render('orders/index', [
            'groups'        => array_values($groups),
            'status'        => $status,
            'progress'      => Orders::itemProgress($orderIds),
            'isArchived'    => $archived,
            'archivedCount' => $archivedCount,
            'canEdit'       => Auth::can('order'),
        ]);
    }

    /** 発注1件の内容 */
    public static function show(): void
    {
        Auth::requireLogin();

        $id    = (int)($_GET['id'] ?? 0);
        $order = self::find($id);
        if (!$order) {
            App::redirect('/orders');
        }

        View::render('orders/show', [
            'order'   => $order,
            'items'   => self::items($id),
            'vendors' => Db::all(
                "SELECT DISTINCT vendor_name FROM purchase_orders
                  WHERE vendor_name IS NOT NULL AND deleted_at IS NULL ORDER BY vendor_name"
            ),
            'makers'  => Db::all(
                "SELECT DISTINCT maker_name FROM materials
                  WHERE maker_name IS NOT NULL AND maker_name <> '' AND deleted_at IS NULL ORDER BY maker_name"
            ),
        ]);
    }

    /** 発注書（印刷用・ブラウザの印刷からPDFにできる） */
    public static function print(): void
    {
        Auth::requireLogin();

        $id    = (int)($_GET['id'] ?? 0);
        $order = self::find($id);
        if (!$order) {
            App::redirect('/orders');
        }
        if (trim((string)$order['vendor_name']) === '') {
            Session::flash('warn', '発注先が入っていないため、発注書を印刷できません。発注先を入れて保存してください。');
            App::redirect('/orders/show?id=' . $id);
        }

        View::render('orders/print', [
            'order' => $order,
            'items' => self::items($id),
        ], false);
    }

    /** 発注内容の更新（発注先・希望納期・納品場所・備考・数量） */
    public static function save(): void
    {
        Auth::requireLogin();
        Csrf::verify();
        if (!Auth::can('order')) {
            Session::flash('warn', 'この操作をする権限がありません。');
            App::redirect('/orders');
        }

        $id = (int)($_POST['id'] ?? 0);
        if (!self::find($id)) {
            App::redirect('/orders');
        }

        self::tx(static function () use ($id): void {
            Db::exec(
                'UPDATE purchase_orders SET vendor_name = ?, delivery_place = ?, order_date = ?, desired_date = ?,
                        note = ?, updated_by = ?
                  WHERE id = ?',
                [mb_substr(trim((string)($_POST['vendor_name'] ?? '')), 0, 100) ?: null,
                 trim((string)($_POST['delivery_place'] ?? '')) ?: null,
                 Clock::normalizeDate($_POST['order_date'] ?? null),
                 Clock::normalizeDate($_POST['desired_date'] ?? null),
                 trim((string)($_POST['note'] ?? '')) ?: null,
                 Auth::id(), $id]
            );

            $deleteIds = [];
            $itemMakers = (array)($_POST['item_maker'] ?? []);
            foreach ((array)($_POST['item_qty'] ?? []) as $itemId => $qty) {
                $itemId = (int)$itemId;
                $qty    = (float)$qty;
                if ($qty > 0) {
                    Db::exec(
                        'UPDATE purchase_order_items
                            SET qty = ?, received_qty = LEAST(received_qty, ?), item_name = ?, note = ?
                          WHERE id = ? AND order_id = ?',
                        [$qty, $qty,
                         trim((string)($_POST['item_name'][$itemId] ?? '')) ?: null,
                         trim((string)($_POST['item_note'][$itemId] ?? '')) ?: null,
                         $itemId, $id]
                    );
                    if (array_key_exists($itemId, $itemMakers)) {
                        $mid = Db::value('SELECT material_id FROM purchase_order_items WHERE id = ? AND order_id = ?', [$itemId, $id]);
                        if ($mid) {
                            $maker = mb_substr(trim((string)$itemMakers[$itemId]), 0, 100) ?: null;
                            Db::exec(
                                'UPDATE materials SET maker_name = ?, updated_by = ? WHERE id = ? AND deleted_at IS NULL',
                                [$maker, Auth::id(), (int)$mid]
                            );
                        }
                    }
                } else {
                    Db::exec('UPDATE purchase_order_items SET received_qty = 0 WHERE id = ? AND order_id = ?', [$itemId, $id]);
                    $deleteIds[] = $itemId;
                }
            }
            StockSync::syncOrder($id);
            foreach ($deleteIds as $delId) {
                Db::exec('DELETE FROM purchase_order_items WHERE id = ? AND order_id = ?', [$delId, $id]);
            }

            // 数量を減らした結果で納品の進み具合が変わることがあるので、発注済以降は状態を決め直す
            $order = self::find($id);
            if ($order !== null && in_array($order['status'], ['ordered', 'partial', 'delivered'], true)) {
                Db::exec('UPDATE purchase_orders SET status = ? WHERE id = ?', [Orders::statusFromItems($id), $id]);
            }

            OperationLog::write('update', 'purchase_orders', (string)$id, '発注内容を修正しました');
        });
        Session::flash('info', '発注内容を保存しました。');
        App::redirect('/orders/show?id=' . $id);
    }

    /** 発注の状態を進める（未発注→発注済→納品済 / 取消） */
    public static function updateStatus(): void
    {
        Auth::requireLogin();
        Csrf::verify();
        if (!Auth::can('order')) {
            Session::flash('warn', 'この操作をする権限がありません。');
            App::redirect('/orders');
        }

        $id     = (int)($_POST['id'] ?? 0);
        $status = (string)($_POST['status'] ?? '');
        if (!self::find($id) || !in_array($status, self::MANUAL_STATUSES, true)) {
            App::redirect('/orders');
        }

        self::tx(static function () use ($id, $status): void {
            // 納品済にするときは全品目を発注数どおり納品したことにする。発注済・未発注に戻すときは納品数をクリアする
            if ($status === 'delivered') {
                Db::exec('UPDATE purchase_order_items SET received_qty = qty WHERE order_id = ?', [$id]);
            } elseif ($status !== 'canceled') {
                Db::exec('UPDATE purchase_order_items SET received_qty = 0 WHERE order_id = ?', [$id]);
            }
            Db::exec(
                'UPDATE purchase_orders SET status = ?,
                        order_date = CASE WHEN ? = \'ordered\' AND order_date IS NULL THEN ? ELSE order_date END,
                        delivered_date = CASE WHEN ? = \'delivered\' THEN ? ELSE NULL END,
                        updated_by = ?
                  WHERE id = ?',
                [$status, $status, Clock::today(), $status, Clock::today(), Auth::id(), $id]
            );
            StockSync::syncOrder($id);
            OperationLog::write('update', 'purchase_orders', (string)$id, '発注の状態を' . self::STATUS_LABELS[$status] . 'にしました');
        });
        Session::flash('info', '状態を「' . self::STATUS_LABELS[$status] . '」にしました。');
        App::redirect('/orders/show?id=' . $id);
    }

    /** 品目ごとの納品数を入れる（発注全体の状態は納品数から自動で決まる） */
    public static function receive(): void
    {
        Auth::requireLogin();
        Csrf::verify();
        if (!Auth::can('order')) {
            Session::flash('warn', 'この操作をする権限がありません。');
            App::redirect('/orders');
        }

        $id    = (int)($_POST['id'] ?? 0);
        $order = self::find($id);
        if (!$order || !in_array($order['status'], ['ordered', 'partial', 'delivered'], true)) {
            Session::flash('warn', '納品数は「発注済」にしたあとに入れられます。');
            App::redirect('/orders/show?id=' . $id);
        }

        $all  = isset($_POST['receive_all']);
        $over = [];
        $rows = [];
        foreach (self::items($id) as $item) {
            $itemId = (int)$item['id'];
            $qty = $all ? (float)$item['qty'] : (float)($_POST['received_qty'][$itemId] ?? 0);
            if ($qty < 0) {
                $qty = 0.0;
            }
            if ($qty > (float)$item['qty']) {
                $over[] = ($item['item_name'] ?: $item['material_name']) . '（発注 ' . View::num($item['qty']) . '）';
            }
            $rows[] = [$qty, $itemId];
        }
        if ($over !== []) {
            Session::flash('warn', '納品された数が発注した数を超えています：' . implode('、', $over) . '。発注数以下で入れてください。');
            App::redirect('/orders/show?id=' . $id);
        }
        $status = '';
        self::tx(static function () use ($id, $rows, &$status): void {
            foreach ($rows as [$qty, $itemId]) {
                Db::exec('UPDATE purchase_order_items SET received_qty = ? WHERE id = ? AND order_id = ?',
                         [$qty, $itemId, $id]);
            }

            $status = Orders::statusFromItems($id);
            Db::exec(
                'UPDATE purchase_orders SET status = ?,
                        delivered_date = CASE WHEN ? = \'delivered\' THEN IFNULL(delivered_date, ?) ELSE NULL END,
                        updated_by = ?
                  WHERE id = ?',
                [$status, $status, Clock::today(), Auth::id(), $id]
            );
            StockSync::syncOrder($id);
            OperationLog::write('update', 'purchase_orders', (string)$id, '納品数を入力しました（' . self::STATUS_LABELS[$status] . '）');
        });
        Session::flash('info', '納品数を保存しました。状態は「' . self::STATUS_LABELS[$status] . '」です。');
        App::redirect('/orders/show?id=' . $id);
    }

    private static function tx(callable $fn): void
    {
        $pdo = Db::conn();
        $pdo->beginTransaction();
        try {
            $fn();
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private static function find(int $id): ?array
    {
        return Db::one(
            'SELECT o.*, s.name AS supplier_name, c.name AS company_name, c.zip AS company_zip,
                    c.address AS company_address, c.tel AS company_tel, c.fax AS company_fax,
                    pr.name AS sheet_product_name, sh.qty AS sheet_qty
               FROM purchase_orders o
               LEFT JOIN suppliers s ON s.id = o.supplier_id
          LEFT JOIN companies c ON c.id = o.company_id
          LEFT JOIN order_sheets sh ON sh.id = o.sheet_id AND sh.deleted_at IS NULL
          LEFT JOIN products pr ON pr.id = sh.product_id
              WHERE o.id = ? AND o.deleted_at IS NULL',
            [$id]
        );
    }

    private static function items(int $orderId): array
    {
        return Db::all(
            'SELECT i.*, m.name AS material_name, m.unit AS material_unit, m.maker_name
               FROM purchase_order_items i
               JOIN materials m ON m.id = i.material_id
              WHERE i.order_id = ?
              ORDER BY i.sort_no, i.id',
            [$orderId]
        );
    }
}
