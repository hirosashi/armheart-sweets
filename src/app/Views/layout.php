<?php
use App\Core\App;
use App\Core\Auth;
use App\Core\Clock;
use App\Core\View;

// 主に使う画面
$menuWork = [
    ['label' => '原材料発注一覧', 'path' => '/sheets', 'also' => ['/', '/menu']],
    ['label' => '発注の管理',     'path' => '/orders'],
    ['label' => '材料の在庫',     'path' => '/stock'],
];

// 必要なときだけ使うマスタ・設定
$menuSetup = [
    ['label' => '材料の一覧',     'path' => '/materials'],
    ['label' => '商品の一覧',     'path' => '/products'],
    ['label' => '部位の一覧',     'path' => '/parts'],
    ['label' => 'パスワード変更', 'path' => '/password'],
];

$current = rtrim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/', '/');
$isActive = static function (array $m) use ($current): bool {
    $base = rtrim(App::url($m['path']), '/');
    if ($current === $base || str_starts_with($current, $base . '/')) {
        return true;
    }
    foreach ($m['also'] ?? [] as $alt) {
        if ($current === rtrim(App::url($alt), '/')) {
            return true;
        }
    }
    return false;
};
$setupOpen = false;
foreach ($menuSetup as $m) {
    if ($isActive($m)) {
        $setupOpen = true;
    }
}
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= View::e(($title ?? '') !== '' ? $title . '｜' : '') ?><?= View::e(App::config('app_name')) ?></title>
<link rel="stylesheet" href="<?= View::e(App::url('/assets/css/app.css')) ?>?v=<?= (int)@filemtime(__DIR__ . '/../../assets/css/app.css') ?>">
</head>
<body>
<header class="topbar">
  <a class="topbar-title" href="<?= View::e(App::url('/sheets')) ?>"><?= View::e(App::config('app_name')) ?></a>

  <?php if (Auth::check()): ?>
  <nav class="mainmenu">
    <?php foreach ($menuWork as $m): ?>
      <a class="mainmenu-item<?= $isActive($m) ? ' active' : '' ?>" href="<?= View::e(App::url($m['path'])) ?>"><?= View::e($m['label']) ?></a>
    <?php endforeach; ?>
    <details class="mainmenu-drop<?= $setupOpen ? ' active' : '' ?>">
      <summary>マスタ・設定</summary>
      <div class="drop-list">
        <?php foreach ($menuSetup as $m): ?>
          <a class="drop-item<?= $isActive($m) ? ' active' : '' ?>" href="<?= View::e(App::url($m['path'])) ?>"><?= View::e($m['label']) ?></a>
        <?php endforeach; ?>
      </div>
    </details>
  </nav>
  <?php endif; ?>

  <div class="topbar-user">
    <?php if (Auth::check()): ?>
      <span class="user-name"><?= View::e(Auth::user()['name']) ?></span>
      <a class="topbar-link" href="<?= View::e(App::url('/logout')) ?>">ログアウト</a>
    <?php endif; ?>
  </div>
</header>

<div class="layout">
  <main class="content">
    <?php foreach (($flash ?? []) as $type => $message): ?>
      <div class="alert alert-<?= View::e($type) ?>"><?= View::e($message) ?></div>
    <?php endforeach; ?>
    <?= $content ?>
  </main>
</div>

<footer class="footer">
  <?= View::e(App::config('app_name')) ?>　|　<?= View::e(Clock::dt(Clock::now())) ?>（日本時間）
</footer>
<script src="<?= View::e(App::url('/assets/js/app.js')) ?>?v=<?= (int)@filemtime(__DIR__ . '/../../assets/js/app.js') ?>"></script>
</body>
</html>
