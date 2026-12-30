<?php
declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';

use App\Core\App;
use App\Core\Router;
use App\Controllers\AuthController;
use App\Controllers\MaterialController;
use App\Controllers\OrderController;
use App\Controllers\PartController;
use App\Controllers\ProductController;
use App\Controllers\SheetController;
use App\Controllers\StockController;

$router = new Router();

$router->get('/login',  [AuthController::class, 'showLogin']);
$router->post('/login', [AuthController::class, 'login']);
$router->get('/logout', [AuthController::class, 'logout']);
$router->post('/logout', [AuthController::class, 'logout']);

// トップは原材料発注一覧
$router->get('/',     [SheetController::class, 'index']);
$router->get('/menu', [SheetController::class, 'index']);

// パスワード変更
$router->get('/password',  [AuthController::class, 'showPassword']);
$router->post('/password', [AuthController::class, 'changePassword']);

// 原材料発注一覧（メイン画面）
$router->get('/sheets',         [SheetController::class, 'index']);
$router->post('/sheets/create', [SheetController::class, 'create']);
$router->get('/sheets/show',    [SheetController::class, 'show']);
$router->post('/sheets/save',       [SheetController::class, 'save']);
$router->post('/sheets/order-date', [SheetController::class, 'updateOrderDate']);
$router->post('/sheets/delete',     [SheetController::class, 'delete']);
$router->get('/sheets/export',  [SheetController::class, 'export']);
$router->post('/sheets/upload', [SheetController::class, 'upload']);
$router->get('/sheets/import',  [SheetController::class, 'importForm']);
$router->post('/sheets/import', [SheetController::class, 'import']);

// 発注の管理
$router->get('/orders',          [OrderController::class, 'index']);
$router->get('/orders/archived', [OrderController::class, 'archived']);
$router->post('/orders/archive', [OrderController::class, 'archive']);
$router->get('/orders/show',     [OrderController::class, 'show']);
$router->get('/orders/print',    [OrderController::class, 'print']);
$router->post('/orders/save',    [OrderController::class, 'save']);
$router->post('/orders/status',  [OrderController::class, 'updateStatus']);
$router->post('/orders/receive', [OrderController::class, 'receive']);

// 材料の在庫・棚卸し
$router->get('/stock',         [StockController::class, 'index']);
$router->get('/stock/show',    [StockController::class, 'show']);
$router->post('/stock/adjust', [StockController::class, 'adjust']);

// マスタ：材料
$router->get('/materials',        [MaterialController::class, 'index']);
$router->get('/materials/edit',   [MaterialController::class, 'edit']);
$router->post('/materials/save',  [MaterialController::class, 'save']);
$router->post('/materials/delete', [MaterialController::class, 'delete']);

// マスタ：商品と配合
$router->get('/products',           [ProductController::class, 'index']);
$router->get('/products/show',      [ProductController::class, 'show']);
$router->get('/products/edit',      [ProductController::class, 'edit']);
$router->post('/products/save',     [ProductController::class, 'save']);
$router->post('/products/delete',   [ProductController::class, 'delete']);
$router->post('/products/part',     [ProductController::class, 'savePart']);
$router->post('/products/material', [ProductController::class, 'saveMaterial']);

// マスタ：部位（パーツ）と配合
$router->get('/parts',           [PartController::class, 'index']);
$router->get('/parts/show',      [PartController::class, 'show']);
$router->post('/parts/save',     [PartController::class, 'save']);
$router->post('/parts/delete',   [PartController::class, 'delete']);
$router->post('/parts/material', [PartController::class, 'saveMaterial']);

try {
    $router->dispatch();
} catch (Throwable $e) {
    error_log($e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);
    \App\Core\View::render('error', [
        'title'   => 'エラーが発生しました',
        'message' => App::config('debug')
            ? $e->getMessage() . ' (' . $e->getFile() . ':' . $e->getLine() . ')'
            : 'システムの内部でエラーが発生しました。時間をおいてやり直してください。',
    ], false);
}
