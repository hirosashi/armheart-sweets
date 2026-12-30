<?php
namespace App\Controllers;

use App\Core\App;
use App\Core\Auth;
use App\Core\Clock;
use App\Core\Csrf;
use App\Core\Db;
use App\Core\OperationLog;
use App\Core\Session;
use App\Core\Validator;
use App\Core\View;
use App\Core\Xlsx;
use App\Services\OrderSheet;
use App\Services\OrderSheetImport;
use App\Services\Orders;
use App\Services\StockSync;

/** 原材料発注一覧（Excelと同じ並びのかんたん画面） */
class SheetController
{
    private const MAX_BYTES = 5 * 1024 * 1024;

    public static function index(): void
    {
        Auth::requireLogin();
        $sheets = OrderSheet::all();
        [$weeks, $months] = self::buildWeeks($sheets);
        View::render('sheets/index', [
            'sheets'   => $sheets,
            'products' => Db::all('SELECT id, name FROM products WHERE deleted_at IS NULL ORDER BY name'),
            'weeks'    => $weeks,
            'months'   => $months,
            'today'    => Clock::today(),
            'canEdit'  => Auth::can('order'),
        ]);
    }

    /** 週単位カレンダーの週・月ヘッダ配列を生成（月曜始まり、Clock::today()基準） */
    private static function buildWeeks(array $sheets): array
    {
        $tz    = new \DateTimeZone('Asia/Tokyo');
        $today = new \DateTimeImmutable(Clock::today(), $tz);
        $mondayOf = static function (\DateTimeImmutable $d): \DateTimeImmutable {
            $dow = (int)$d->format('N') - 1;
            return $dow > 0 ? $d->modify('-' . $dow . ' days') : $d;
        };

        $curMon   = $mondayOf($today);
        $startMon = $curMon->modify('-4 weeks');
        $endMon   = $curMon->modify('+12 weeks');
        $minStart = $curMon->modify('-52 weeks');
        $maxEnd   = $curMon->modify('+52 weeks');

        foreach ($sheets as $s) {
            $od = (string)($s['order_date'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $od)) {
                continue;
            }
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $od, $tz);
            if ($d === false || $d->format('Y-m-d') !== $od) {
                continue;
            }
            $m = $mondayOf($d);
            if ($m < $startMon) {
                $startMon = $m->modify('-1 week');
            }
            if ($m > $endMon) {
                $endMon = $m->modify('+2 weeks');
            }
        }
        if ($startMon < $minStart) {
            $startMon = $minStart;
        }
        if ($endMon > $maxEnd) {
            $endMon = $maxEnd;
        }

        $weeks  = [];
        $months = [];
        $cur    = $startMon;
        while ($cur <= $endMon) {
            $end = $cur->modify('+6 days');
            $ym  = $cur->format('Y年n月');
            $weeks[] = [
                'start'      => $cur->format('Y-m-d'),
                'end'        => $end->format('Y-m-d'),
                'label'      => $cur->format('n/j'),
                'is_current' => $cur->format('Y-m-d') === $curMon->format('Y-m-d'),
            ];
            $lastIdx = count($months) - 1;
            if ($lastIdx >= 0 && $months[$lastIdx]['label'] === $ym) {
                $months[$lastIdx]['span']++;
            } else {
                $months[] = ['label' => $ym, 'span' => 1];
            }
            $cur = $cur->modify('+7 days');
        }

        return [$weeks, $months];
    }

    /** 受注一覧から受注日を即時更新 */
    public static function updateOrderDate(): void
    {
        Auth::requireLogin();
        Csrf::verify();
        $isAjax = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
            || str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');

        if (!Auth::can('order')) {
            if ($isAjax) {
                http_response_code(403);
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['ok' => false, 'error' => '権限がありません。'], JSON_UNESCAPED_UNICODE);
                return;
            }
            Session::flash('warn', 'この操作をする権限がありません。');
            App::redirect('/sheets');
        }

        $id  = (int)($_POST['id'] ?? 0);
        $raw = trim((string)($_POST['order_date'] ?? ''));
        $v   = (new Validator())->date($raw, '受注日');
        if ($v->fails()) {
            $msg = implode(' ', $v->errors());
            if ($isAjax) {
                http_response_code(400);
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
                return;
            }
            Session::flash('warn', $msg);
            App::redirect('/sheets');
        }
        $orderDate = $raw !== '' ? $raw : null;

        $sheet = OrderSheet::find($id);
        if ($sheet === null) {
            if ($isAjax) {
                http_response_code(404);
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['ok' => false, 'error' => '対象の受注が見つかりません。'], JSON_UNESCAPED_UNICODE);
                return;
            }
            App::redirect('/sheets');
        }

        Db::exec(
            'UPDATE order_sheets SET order_date = ?, updated_by = ? WHERE id = ?',
            [$orderDate, Auth::id(), $id]
        );
        OperationLog::write(
            'update',
            'order_sheets',
            (string)$id,
            '受注日を更新しました：' . ($orderDate ?? '未設定')
        );

        if ($isAjax) {
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['ok' => true, 'order_date' => $orderDate], JSON_UNESCAPED_UNICODE);
            return;
        }
        App::redirect('/sheets');
    }

    public static function create(): void
    {
        self::guard('/sheets');
        $productId   = (int)($_POST['product_id'] ?? 0);
        $productName = mb_substr(trim((string)($_POST['product_name'] ?? '')), 0, 100);
        $qty         = max(0, (int)($_POST['qty'] ?? 0));
        $rawDate     = trim((string)($_POST['order_date'] ?? ''));

        $v = (new Validator())->date($rawDate, '受注日');
        if ($v->fails()) {
            Session::flash('warn', implode(' ', $v->errors()));
            App::redirect('/sheets');
        }
        $orderDate = $rawDate !== '' ? $rawDate : null;

        if ($productName === '' && $productId <= 0) {
            Session::flash('warn', '商品名を入力してください。');
            App::redirect('/sheets');
        }

        $pdo = Db::conn();
        $pdo->beginTransaction();
        $createdProduct = false;
        try {
            if ($productName !== '') {
                $existingId = Db::value(
                    'SELECT id FROM products WHERE name = ? AND deleted_at IS NULL LIMIT 1',
                    [$productName]
                );
                if ($existingId) {
                    $productId = (int)$existingId;
                } else {
                    $productId = Db::insert(
                        'INSERT INTO products (name, created_by, updated_by) VALUES (?,?,?)',
                        [$productName, Auth::id(), Auth::id()]
                    );
                    OperationLog::write('create', 'products', (string)$productId, '受注一覧から商品を追加：' . $productName);
                    $createdProduct = true;
                }
            } elseif (!Db::value('SELECT id FROM products WHERE id = ? AND deleted_at IS NULL', [$productId])) {
                $pdo->rollBack();
                Session::flash('warn', '商品を選んでください。');
                App::redirect('/sheets');
            }

            $id = Db::insert(
                'INSERT INTO order_sheets (product_id, qty, order_date, created_by, updated_by) VALUES (?,?,?,?,?)',
                [$productId, $qty, $orderDate, Auth::id(), Auth::id()]
            );
            OperationLog::write('create', 'order_sheets', (string)$id, '受注一覧を作成しました');
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        if ($createdProduct) {
            Session::flash('info', '新しい商品「' . $productName . '」を商品マスタに登録して作成しました。');
        }
        App::redirect('/sheets/show?id=' . $id);
    }

    /** Excel（原材料発注一覧）を読み、取り込む前の確認画面へ */
    public static function upload(): void
    {
        self::guard('/sheets');
        $file = $_FILES['file'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $tooBig = is_array($file) && in_array($file['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
            Session::flash('warn', $tooBig ? 'ファイルが大きすぎます（5MBまで）。' : 'Excelファイルを選んでください。');
            App::redirect('/sheets');
        }
        if (strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION)) !== 'xlsx') {
            Session::flash('warn', 'Excelファイル（.xlsx）を選んでください。古い形式（.xls）は、Excelで「.xlsx」として保存しなおしてください。');
            App::redirect('/sheets');
        }
        if ((int)$file['size'] > self::MAX_BYTES) {
            Session::flash('warn', 'ファイルが大きすぎます（5MBまで）。');
            App::redirect('/sheets');
        }
        try {
            $data = OrderSheetImport::parse(Xlsx::read((string)$file['tmp_name']), (string)$file['name']);
        } catch (\RuntimeException $e) {
            Session::flash('warn', $e->getMessage());
            App::redirect('/sheets');
        }
        Session::set('sheet_import', $data);
        App::redirect('/sheets/import');
    }

    public static function importForm(): void
    {
        Auth::requireLogin();
        $data = Session::get('sheet_import');
        if (!is_array($data)) {
            App::redirect('/sheets');
        }
        $products = Db::all('SELECT id, name FROM products WHERE deleted_at IS NULL ORDER BY name');
        $match = 0;
        foreach ($products as $p) {
            if (preg_replace('/\s+/u', '', mb_convert_kana($p['name'], 'asKV')) === preg_replace('/\s+/u', '', mb_convert_kana($data['product_name'], 'asKV'))) {
                $match = (int)$p['id'];
            }
        }
        View::render('sheets/import', [
            'imp' => $data, 'plan' => OrderSheetImport::plan($data), 'products' => $products, 'match' => $match,
            'canEdit' => Auth::can('order'),
        ]);
    }

    public static function import(): void
    {
        self::guard('/sheets/import');
        $data = Session::get('sheet_import');
        if (!is_array($data)) {
            App::redirect('/sheets');
        }
        $productId = (int)($_POST['product_id'] ?? 0);
        $newName   = self::str($_POST['product_name'] ?? '', 200);
        if ($productId > 0 && !Db::value('SELECT id FROM products WHERE id = ? AND deleted_at IS NULL', [$productId])) {
            $productId = 0;
        }
        if ($productId <= 0 && $newName === null) {
            Session::flash('warn', '商品を選ぶか、新しい商品名を入れてください。');
            App::redirect('/sheets/import');
        }
        $data['qty'] = max(0, (int)($_POST['qty'] ?? $data['qty']));
        $pdo = Db::conn();
        $pdo->beginTransaction();
        try {
            $id = OrderSheetImport::run($data, $productId, $newName, !empty($_POST['with_stock']));
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        Session::set('sheet_import', null);
        Session::flash('info', 'Excelの内容を取り込みました。');
        App::redirect('/sheets/show?id=' . $id);
    }

    public static function show(): void
    {
        Auth::requireLogin();
        $sheet = OrderSheet::find((int)($_GET['id'] ?? 0));
        if ($sheet === null) {
            App::redirect('/sheets');
        }
        View::render('sheets/show', [
            'sheet'     => $sheet,
            'parts'     => OrderSheet::parts($sheet),
            'packs'     => OrderSheet::packs((int)$sheet['id']),
            'materials' => Db::all('SELECT name, kind FROM materials WHERE deleted_at IS NULL ORDER BY name'),
            'partNames' => Db::all('SELECT name FROM parts WHERE deleted_at IS NULL ORDER BY name'),
            'vendors'   => Db::all("SELECT DISTINCT v FROM (SELECT vendor_name AS v FROM materials WHERE vendor_name IS NOT NULL AND deleted_at IS NULL
                                    UNION SELECT vendor_name FROM purchase_orders WHERE vendor_name IS NOT NULL AND deleted_at IS NULL) t ORDER BY v"),
            'canEdit'   => Auth::can('order'),
            'usages'    => self::sheetUsages((int)$sheet['id']),
        ]);
    }

    public static function delete(): void
    {
        self::guard('/sheets');
        $id    = (int)($_POST['id'] ?? 0);
        $sheet = OrderSheet::find($id);
        if ($sheet === null) {
            App::redirect('/sheets');
        }
        $usages = self::sheetUsages($id);
        if ($usages !== []) {
            Session::flash('warn', '発注があるため削除できません。');
            App::redirect('/sheets/show?id=' . $id);
        }
        $pdo = Db::conn();
        $pdo->beginTransaction();
        try {
            Db::exec(
                'UPDATE order_sheets SET deleted_at = ?, updated_by = ? WHERE id = ? AND deleted_at IS NULL',
                [Clock::now(), Auth::id(), $id]
            );
            OperationLog::write('delete', 'order_sheets', (string)$id, '原材料発注一覧を削除しました：' . $sheet['product_name']);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        Session::flash('info', '原材料発注一覧を削除しました。');
        App::redirect('/sheets');
    }

    /** 紐づく発注（取消済みも含む）を返す。1件でもあればシート削除を止める */
    private static function sheetUsages(int $id): array
    {
        $out = [];
        foreach (Db::all(
            'SELECT order_no, status FROM purchase_orders WHERE sheet_id = ? AND deleted_at IS NULL ORDER BY id',
            [$id]
        ) as $r) {
            $label = OrderController::STATUS_LABELS[$r['status']] ?? $r['status'];
            $out[] = '発注（' . $r['order_no'] . '・' . $label . '）';
        }
        return $out;
    }

    public static function export(): void
    {
        Auth::requireLogin();
        $sheet = OrderSheet::find((int)($_GET['id'] ?? 0));
        if ($sheet === null) {
            App::redirect('/sheets');
        }
        $parts = OrderSheet::parts($sheet);
        $packs = OrderSheet::packs((int)$sheet['id']);
        $path  = Xlsx::write(['原材料発注一覧' => OrderSheet::excelRows($sheet, $parts, $packs)]);
        $name  = '原材料発注一覧（' . $sheet['product_name'] . '）_' . str_replace('-', '', Clock::today()) . '.xlsx';
        OperationLog::write('export', 'order_sheets', (string)$sheet['id'], 'Excelに書き出しました');

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header("Content-Disposition: attachment; filename=\"order_sheet.xlsx\"; filename*=UTF-8''" . rawurlencode($name));
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: no-store');
        readfile($path);
        unlink($path);
        exit;
    }

    /** 画面の内容をまとめて保存する（配合・材料・発注・資材） */
    public static function save(): void
    {
        $id    = (int)($_POST['id'] ?? 0);
        self::guard('/sheets/show?id=' . $id);
        $sheet = OrderSheet::find($id);
        if ($sheet === null) {
            App::redirect('/sheets');
        }
        $productId = (int)$sheet['product_id'];
        $partIds   = array_map('intval', array_column(
            Db::all('SELECT part_id FROM product_parts WHERE product_id = ?', [$productId]), 'part_id'));
        $warn = [];

        $pdo = Db::conn();
        $pdo->beginTransaction();
        try {
            Db::exec('UPDATE order_sheets SET qty = ?, note = ?, updated_by = ? WHERE id = ?',
                     [max(0, (int)($_POST['qty'] ?? 0)), self::str($_POST['note'] ?? '', 255), Auth::id(), $id]);

            // 1Bでできる数
            foreach ((array)($_POST['pieces'] ?? []) as $ppId => $v) {
                Db::exec('UPDATE product_parts SET batch_pieces = ? WHERE id = ? AND product_id = ?',
                         [self::num($v), (int)$ppId, $productId]);
            }
            foreach ((array)($_POST['remove_part'] ?? []) as $ppId => $on) {
                Db::exec('DELETE FROM product_parts WHERE id = ? AND product_id = ?', [(int)$ppId, $productId]);
            }

            // 材料（発注先・発注単位・単位・保管配送。資材欄など未送信の項目は上書きしない）
            foreach ((array)($_POST['mat'] ?? []) as $mid => $f) {
                $f = (array)$f;
                $sets = ['vendor_name = ?', 'purchase_unit = ?', 'updated_by = ?'];
                $vals = [self::str($f['vendor'] ?? '', 100), self::str($f['unit'] ?? '', 20), Auth::id()];
                if (array_key_exists('storage', $f)) {
                    $storage = (string)$f['storage'];
                    $sets[] = 'storage = ?';
                    $vals[] = in_array($storage, OrderSheet::STORAGES, true) ? $storage : null;
                }
                if (array_key_exists('per', $f)) {
                    $sets[] = 'purchase_qty = ?';
                    $vals[] = self::num($f['per']);
                }
                $vals[] = (int)$mid;
                Db::exec(
                    'UPDATE materials SET ' . implode(', ', $sets) . ' WHERE id = ? AND deleted_at IS NULL',
                    $vals
                );
            }

            // 1B配合量・原材料を外す・追加
            $touched = [];
            foreach ((array)($_POST['pm'] ?? []) as $partId => $mats) {
                $partId = (int)$partId;
                if (!in_array($partId, $partIds, true)) {
                    continue;
                }
                foreach ((array)$mats as $mid => $f) {
                    $f = (array)$f;
                    if (!empty($f['remove'])) {
                        Db::exec('DELETE FROM part_materials WHERE part_id = ? AND material_id = ?', [$partId, (int)$mid]);
                    } elseif (($q = self::num($f['qty'] ?? '')) !== null && $q > 0) {
                        Db::exec('UPDATE part_materials SET qty = ? WHERE part_id = ? AND material_id = ?', [$q, $partId, (int)$mid]);
                    }
                    $touched[$partId] = true;
                }
            }
            foreach ((array)($_POST['new_pm'] ?? []) as $partId => $f) {
                $partId = (int)$partId;
                $f = (array)$f;
                $name = self::str($f['name'] ?? '', 100);
                if ($name === null || !in_array($partId, $partIds, true)) {
                    continue;
                }
                $q = self::num($f['qty'] ?? '');
                if ($q === null || $q <= 0) {
                    $warn[] = '「' . $name . '」は1B配合量が空のため追加していません。';
                    continue;
                }
                $mid = self::materialId($name, 'material');
                Db::exec(
                    'INSERT INTO part_materials (part_id, material_id, qty, sort_no)
                     VALUES (?,?,?, (SELECT IFNULL(MAX(x.sort_no),0)+1 FROM part_materials x WHERE x.part_id = ?))
                     ON DUPLICATE KEY UPDATE qty = VALUES(qty)',
                    [$partId, $mid, $q, $partId]
                );
                $touched[$partId] = true;
            }
            foreach (array_keys($touched) as $partId) {
                Db::exec('UPDATE parts SET batch_total_qty = (SELECT IFNULL(SUM(qty),0) FROM part_materials WHERE part_id = ?) WHERE id = ?',
                         [$partId, $partId]);
            }

            // 部位を追加
            $newPart = self::str($_POST['new_part']['name'] ?? '', 100);
            if ($newPart !== null) {
                $partId = (int)(Db::value('SELECT id FROM parts WHERE name = ? AND deleted_at IS NULL ORDER BY id LIMIT 1', [$newPart]) ?: 0);
                if ($partId === 0) {
                    $partId = Db::insert('INSERT INTO parts (name, unit, created_by) VALUES (?,?,?)', [$newPart, 'g', Auth::id()]);
                }
                if (in_array($partId, $partIds, true)) {
                    $warn[] = '部位「' . $newPart . '」はもう入っています。';
                } else {
                    Db::exec(
                        'INSERT INTO product_parts (product_id, part_id, fill_qty, fill_unit, pieces_per_fill, use_pieces, batch_pieces, sort_no)
                         VALUES (?,?,?,?,1,1,?, (SELECT IFNULL(MAX(x.sort_no),0)+1 FROM product_parts x WHERE x.product_id = ?))',
                        [$productId, $partId, 0, 'g', self::num($_POST['new_part']['pieces'] ?? ''), $productId]
                    );
                }
            }

            // 資材
            foreach ((array)($_POST['pack'] ?? []) as $spId => $f) {
                $f = (array)$f;
                if (!empty($f['remove'])) {
                    Db::exec('DELETE FROM order_sheet_packs WHERE id = ? AND sheet_id = ?', [(int)$spId, $id]);
                } else {
                    Db::exec('UPDATE order_sheet_packs SET purpose = ?, use_qty = ? WHERE id = ? AND sheet_id = ?',
                             [self::str($f['purpose'] ?? '', 100), self::num($f['use_qty'] ?? ''), (int)$spId, $id]);
                }
            }
            $packName = self::str($_POST['new_pack']['name'] ?? '', 100);
            if ($packName !== null) {
                $mid = self::materialId($packName, 'pack_product');
                Db::exec(
                    'INSERT INTO order_sheet_packs (sheet_id, material_id, purpose, use_qty, sort_no)
                     VALUES (?,?,?,?, (SELECT IFNULL(MAX(x.sort_no),0)+1 FROM order_sheet_packs x WHERE x.sheet_id = ?))
                     ON DUPLICATE KEY UPDATE purpose = VALUES(purpose), use_qty = VALUES(use_qty)',
                    [$id, $mid, self::str($_POST['new_pack']['purpose'] ?? '', 100), self::num($_POST['new_pack']['use_qty'] ?? ''), $id]
                );
            }

            // 今ある発注の修正（発注数を空・0にすると取消）
            foreach ((array)($_POST['order'] ?? []) as $orderId => $f) {
                self::updateOrder($id, (int)$orderId, (array)$f);
            }
            // 分けて発注（新しい行）
            foreach ((array)($_POST['new_order'] ?? []) as $key => $lines) {
                [$partId, $mid] = array_map('intval', explode('-', (string)$key) + [0, 0]);
                foreach ((array)$lines as $f) {
                    self::createOrder($id, $partId, $mid, (array)$f);
                }
            }

            // 「商品の構成」の充填量を 1Bでできる数 に合わせる（スケジュール・必要な材料の画面と数字をそろえる）
            Db::exec(
                'UPDATE product_parts pp JOIN parts p ON p.id = pp.part_id
                    SET pp.fill_qty = ROUND(p.batch_total_qty * p.yield_rate * pp.pieces_per_fill / (pp.batch_pieces * pp.use_pieces), 3)
                  WHERE pp.product_id = ? AND pp.batch_pieces > 0 AND p.batch_total_qty > 0 AND pp.use_pieces > 0',
                [$productId]
            );
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        OperationLog::write('update', 'order_sheets', (string)$id, '原材料発注一覧を保存しました');
        Session::flash('info', '保存しました。材料・配合・発注の画面にも反映されています。');
        if ($warn !== []) {
            Session::flash('warn', implode(' ', $warn));
        }
        App::redirect('/sheets/show?id=' . $id);
    }

    private static function updateOrder(int $sheetId, int $orderId, array $f): void
    {
        $o = Db::one("SELECT * FROM purchase_orders WHERE id = ? AND sheet_id = ? AND deleted_at IS NULL AND status <> 'canceled'",
                     [$orderId, $sheetId]);
        if ($o === null) {
            return;
        }
        $qty = self::num($f['qty'] ?? '');
        if ($qty === null || $qty <= 0) {
            Db::exec("UPDATE purchase_orders SET status = 'canceled', updated_by = ? WHERE id = ?", [Auth::id(), $orderId]);
            StockSync::syncOrder($orderId);
            OperationLog::write('update', 'purchase_orders', (string)$orderId, '原材料発注一覧で発注を取消にしました');
            return;
        }
        $orderDate = Clock::normalizeDate($f['order_date'] ?? null);
        $done      = !empty($f['done']);
        if ($done) {
            Db::exec('UPDATE purchase_order_items SET qty = ?, received_qty = ? WHERE order_id = ?', [$qty, $qty, $orderId]);
            $status = 'delivered';
        } else {
            if ($o['status'] === 'delivered') {
                Db::exec('UPDATE purchase_order_items SET qty = ?, received_qty = 0 WHERE order_id = ?', [$qty, $orderId]);
            } else {
                Db::exec('UPDATE purchase_order_items SET qty = ?, received_qty = LEAST(received_qty, ?) WHERE order_id = ?',
                         [$qty, $qty, $orderId]);
            }
            $status = Orders::statusFromItems($orderId);
            if ($status === 'ordered' && $orderDate === null && $o['status'] === 'draft') {
                $status = 'draft';
            }
        }
        Db::exec(
            'UPDATE purchase_orders SET status = ?, order_date = ?, desired_date = ?, vendor_name = ?,
                    delivered_date = CASE WHEN ? = \'delivered\' THEN IFNULL(delivered_date, ?) ELSE NULL END, updated_by = ?
              WHERE id = ?',
            [$status, $orderDate, Clock::normalizeDate($f['desired_date'] ?? null), self::vendorOf((int)Db::value(
                'SELECT material_id FROM purchase_order_items WHERE order_id = ? ORDER BY id LIMIT 1', [$orderId])) ?? $o['vendor_name'],
             $status, Clock::today(), Auth::id(), $orderId]
        );
        StockSync::syncOrder($orderId);
    }

    private static function createOrder(int $sheetId, int $partId, int $mid, array $f): void
    {
        $qty = self::num($f['qty'] ?? '');
        if ($qty === null || $qty <= 0) {
            return;
        }
        OrderSheet::createOrder($sheetId, $partId, $mid, $qty, Clock::normalizeDate($f['order_date'] ?? null),
                                Clock::normalizeDate($f['desired_date'] ?? null), !empty($f['done']));
    }

    private static function vendorOf(int $materialId): ?string
    {
        $v = Db::value('SELECT vendor_name FROM materials WHERE id = ?', [$materialId]);
        return $v !== null && $v !== '' ? (string)$v : null;
    }

    /** 名前が同じ材料があればそれを使い、なければ新しく登録する */
    private static function materialId(string $name, string $kind): int
    {
        $id = Db::value('SELECT id FROM materials WHERE name = ? AND deleted_at IS NULL ORDER BY id LIMIT 1', [$name]);
        if ($id) {
            return (int)$id;
        }
        $id = Db::insert('INSERT INTO materials (name, kind, unit, note, created_by) VALUES (?,?,?,?,?)',
                         [$name, $kind, $kind === 'material' ? 'g' : '個', '原材料発注一覧で追加', Auth::id()]);
        OperationLog::write('create', 'materials', (string)$id, '原材料発注一覧で材料を登録しました：' . $name);
        return $id;
    }

    private static function guard(string $back): void
    {
        Auth::requireLogin();
        Csrf::verify();
        if (!Auth::can('order')) {
            Session::flash('warn', 'この操作をする権限がありません。');
            App::redirect($back);
        }
    }

    private static function str($v, int $max): ?string
    {
        $v = trim((string)$v);
        return $v === '' ? null : mb_substr($v, 0, $max);
    }

    private static function num($v): ?float
    {
        $v = trim(str_replace([',', '，'], '', mb_convert_kana((string)$v, 'n')));
        return $v === '' || !is_numeric($v) ? null : (float)$v;
    }
}
