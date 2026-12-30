<?php
use App\Controllers\OrderController;
use App\Core\App;
use App\Core\Csrf;
use App\Core\View;
$basePath = $isArchived ? '/orders/archived' : '/orders';
$title = $isArchived ? '発注の管理（アーカイブ済み）' : '発注の管理';
$statusClass = ['draft' => 'judge-short', 'ordered' => 'judge-tight', 'partial' => 'judge-tight', 'delivered' => 'judge-ok', 'canceled' => 'judge-exempt'];
?>
<h1 class="page-title"><?= View::e($title) ?></h1>
<p class="page-lead">
  <?php if ($isArchived): ?>
    アーカイブした商品の発注履歴です。「一覧に戻す」で通常の発注の管理へ戻せます。
  <?php else: ?>
    商品ごとに発注がまとまっています。見出しを押すと開閉でき、納品済みの商品はアーカイブして整理できます。
  <?php endif; ?>
</p>

<div class="filter-bar order-toolbar">
  <a class="btn btn-plain<?= $status === '' ? ' active' : '' ?>" href="<?= View::e(App::url($basePath)) ?>">すべて</a>
  <?php foreach (OrderController::STATUS_LABELS as $key => $label): ?>
    <a class="btn btn-plain<?= $status === $key ? ' active' : '' ?>"
       href="<?= View::e(App::url($basePath . '?status=' . $key)) ?>"><?= View::e($label) ?></a>
  <?php endforeach; ?>

  <span class="order-toolbar-right">
    <?php if (count($groups) > 1): ?>
      <button type="button" class="btn btn-plain btn-small js-acc-open">すべて開く</button>
      <button type="button" class="btn btn-plain btn-small js-acc-close">すべて閉じる</button>
    <?php endif; ?>
    <?php if ($isArchived): ?>
      <a class="btn btn-plain" href="<?= View::e(App::url('/orders')) ?>">← 発注の管理へ</a>
    <?php else: ?>
      <a class="btn btn-plain" href="<?= View::e(App::url('/orders/archived')) ?>">アーカイブ済み（<?= (int)$archivedCount ?>件）</a>
    <?php endif; ?>
  </span>
</div>

<?php foreach ($groups as $idx => $g):
    $open = count($groups) === 1 || $status !== '' || $idx === 0;
?>
<details class="order-group"<?= $open ? ' open' : '' ?>>
  <summary class="order-group-head">
    <span class="order-group-title"><?= View::e($g['product_name']) ?></span>
    <?php if ($g['sheet_qty'] !== null): ?>
      <span class="small">製造数 <?= View::e(View::num($g['sheet_qty'])) ?></span>
    <?php endif; ?>
    <span class="order-group-meta">
      <?php if ($g['all_delivered']): ?>
        <span class="chip judge-ok">全件納品済（<?= (int)$g['delivered_count'] ?>／<?= (int)$g['active_count'] ?>件）</span>
      <?php else: ?>
        <span class="chip">納品 <?= (int)$g['delivered_count'] ?>／<?= (int)$g['active_count'] ?>件（計<?= count($g['orders']) ?>件）</span>
      <?php endif; ?>
      <?php if ($isArchived && !empty($g['archived_at'])): ?>
        <span class="small">アーカイブ：<?= View::e(View::d($g['archived_at'])) ?></span>
      <?php endif; ?>
    </span>
    <span class="order-group-actions">
      <?php if ($g['sheet_id'] > 0): ?>
        <a class="btn btn-plain btn-small" href="<?= View::e(App::url('/sheets/show?id=' . (int)$g['sheet_id'])) ?>">原材料発注一覧</a>
        <?php if ($canEdit): ?>
          <form method="post" action="<?= View::e(App::url('/orders/archive')) ?>" class="inline-form">
            <?= Csrf::field() ?>
            <input type="hidden" name="sheet_id" value="<?= (int)$g['sheet_id'] ?>">
            <?php if ($isArchived): ?>
              <input type="hidden" name="action" value="unarchive">
              <button class="btn btn-plain btn-small">一覧に戻す</button>
            <?php else: ?>
              <input type="hidden" name="action" value="archive">
              <button class="btn <?= $g['all_delivered'] ? 'btn-primary' : 'btn-plain' ?> btn-small">アーカイブ</button>
            <?php endif; ?>
          </form>
        <?php endif; ?>
      <?php endif; ?>
    </span>
  </summary>
  <div class="order-group-body">
    <table class="table">
      <thead>
        <tr>
          <th>発注番号</th><th>品名</th><th>メーカー</th><th>発注先</th><th>発注日</th><th>希望納期</th>
          <th>納品</th><th>状態</th><th></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($g['orders'] as $o): ?>
        <tr>
          <td><a href="<?= View::e(App::url('/orders/show?id=' . $o['id'])) ?>"><?= View::e($o['order_no']) ?></a></td>
          <td><?= View::e($o['item_label']) ?></td>
          <td><?= View::e($o['maker_label']) ?></td>
          <td><?= View::e($o['vendor_name']) ?></td>
          <td><?= View::e(View::d($o['order_date'])) ?></td>
          <td><?= View::e(View::d($o['desired_date'])) ?></td>
          <td><?php $pg = $progress[(int)$o['id']] ?? null;
              if ($pg && $pg['item_count'] > 0 && in_array($o['status'], ['ordered', 'partial', 'delivered'], true)): ?>
            <span class="bar"><span class="bar-fill" style="width:<?= (int)floor($pg['received_count'] * 100 / $pg['item_count']) ?>%"></span></span>
            <?= (int)$pg['received_count'] ?>／<?= (int)$pg['item_count'] ?>
          <?php endif; ?></td>
          <td class="<?= View::e($statusClass[$o['status']] ?? '') ?>"><?= View::e(OrderController::STATUS_LABELS[$o['status']] ?? $o['status']) ?></td>
          <td>
            <a class="btn btn-plain btn-small" href="<?= View::e(App::url('/orders/show?id=' . $o['id'])) ?>">内容</a>
            <?php if (trim((string)$o['vendor_name']) !== ''): ?>
            <a class="btn btn-plain btn-small" href="<?= View::e(App::url('/orders/print?id=' . $o['id'])) ?>" target="_blank">発注書</a>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</details>
<?php endforeach; ?>

<?php if ($groups === []): ?>
  <div class="box text-center note">
    <?= $isArchived ? 'アーカイブ済みの商品はありません。' : '発注はまだありません。' ?>
  </div>
<?php endif; ?>
