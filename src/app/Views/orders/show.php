<?php
use App\Controllers\OrderController;
use App\Core\App;
use App\Core\Auth;
use App\Core\Clock;
use App\Core\Csrf;
use App\Core\View;
$title = '発注 ' . $order['order_no'];
$editable = Auth::can('order');
$next = ['draft' => 'ordered', 'ordered' => 'delivered', 'partial' => 'delivered'];
$receivable = in_array($order['status'], ['ordered', 'partial', 'delivered'], true);
$itemCount = count($items);
$receivedCount = count(array_filter($items, fn($i) => (float)$i['received_qty'] >= (float)$i['qty']));
?>
<h1 class="page-title">発注 <?= View::e($order['order_no']) ?>
  <span class="badge"><?= View::e(OrderController::STATUS_LABELS[$order['status']]) ?></span>
  <?php if ($receivable && $itemCount > 0): ?>
    <span class="note">納品 <?= $receivedCount ?>／<?= $itemCount ?> 品目</span>
  <?php endif; ?></h1>
<p class="page-lead">
  <a href="<?= View::e(App::url('/orders')) ?>">← 発注の一覧へ</a>
  <?php if (!empty($order['sheet_id']) && !empty($order['sheet_product_name'])): ?>
  　／<a href="<?= View::e(App::url('/sheets/show?id=' . (int)$order['sheet_id'])) ?>">原材料発注一覧（<?= View::e($order['sheet_product_name']) ?>）へ</a>
  <?php endif; ?>
  <?php if (trim((string)$order['vendor_name']) !== ''): ?>
  　<a class="btn" href="<?= View::e(App::url('/orders/print?id=' . $order['id'])) ?>" target="_blank">発注書を印刷する</a>
  <span class="note">印刷画面から「PDFに保存」も選べます。</span>
  <?php else: ?>
  　<span class="note">発注書を印刷するには、下の「発注先」を入れて保存してください。</span>
  <?php endif; ?>
</p>

<form method="post" action="<?= View::e(App::url('/orders/save')) ?>">
  <?= Csrf::field() ?>
  <input type="hidden" name="id" value="<?= (int)$order['id'] ?>">

  <table class="table table-narrow">
    <tbody>
      <?php
        $makerNames = array_values(array_unique(array_filter(array_map(
            static fn($i) => trim((string)($i['maker_name'] ?? '')),
            $items
        ), static fn($v) => $v !== '')));
        $makerDisplay = $makerNames !== [] ? implode('、', $makerNames) : (string)($order['supplier_name'] ?? '');
      ?>
      <tr><th>メーカー</th><td colspan="3"><?= View::e($makerDisplay) ?>
        <?php if ($editable): ?><span class="note">（下の「発注する品」のメーカー欄から入力・変更できます）</span><?php endif; ?></td></tr>
      <tr>
        <th>発注先</th>
        <td><input type="text" name="vendor_name" value="<?= View::e($order['vendor_name']) ?>" class="w-300" maxlength="100"
                   list="vendor-list" placeholder="実際に発注する商社名" <?= $editable ? '' : 'readonly' ?>>
          <datalist id="vendor-list">
            <?php foreach ($vendors as $vd): ?><option value="<?= View::e($vd['vendor_name']) ?>"><?php endforeach; ?>
          </datalist></td>
        <th>納品場所</th>
        <td><input type="text" name="delivery_place" value="<?= View::e($order['delivery_place']) ?>" class="w-300" <?= $editable ? '' : 'readonly' ?>></td>
      </tr>
      <tr>
        <th>発注日</th><td><input type="date" name="order_date" value="<?= View::e($order['order_date']) ?>" <?= $editable ? '' : 'readonly' ?>></td>
        <th>希望納期</th><td><input type="date" name="desired_date" value="<?= View::e($order['desired_date']) ?>" <?= $editable ? '' : 'readonly' ?>></td>
      </tr>
      <?php if (!empty($order['sheet_id']) && !empty($order['sheet_product_name'])): ?>
      <tr><th>原材料発注一覧</th><td colspan="3">
        <a href="<?= View::e(App::url('/sheets/show?id=' . (int)$order['sheet_id'])) ?>"><?= View::e($order['sheet_product_name']) ?></a>
        <?php if ($order['sheet_qty'] !== null): ?>（製造数 <?= View::e(View::num($order['sheet_qty'])) ?>）<?php endif; ?>
      </td></tr>
      <?php elseif ($order['period_from'] || $order['period_to']): ?>
      <tr><th>対象の日</th><td colspan="3"><?= View::e(Clock::dayLabel($order['period_from'] ?? $order['period_to'])) ?>
        <?php if ($order['period_to'] && $order['period_to'] !== $order['period_from']): ?> 〜 <?= View::e(Clock::dayLabel($order['period_to'])) ?><?php endif; ?>
        のぶん</td></tr>
      <?php endif; ?>
      <tr><th>備考</th><td colspan="3"><input type="text" name="note" value="<?= View::e($order['note']) ?>" class="w-400" <?= $editable ? '' : 'readonly' ?>></td></tr>
    </tbody>
  </table>

  <h2 class="sec-title">発注する品</h2>
  <datalist id="maker-list">
    <?php foreach ($makers ?? [] as $mk): ?><option value="<?= View::e($mk['maker_name']) ?>"><?php endforeach; ?>
  </datalist>
  <table class="table">
    <thead><tr><th>品名</th><th>材料</th><th>メーカー</th><th class="num">数量</th><th>単位</th><th class="num">納品された数</th><th>備考</th></tr></thead>
    <tbody>
    <?php foreach ($items as $i): ?>
      <tr>
        <td><input type="text" name="item_name[<?= (int)$i['id'] ?>]" value="<?= View::e($i['item_name'] ?? $i['material_name']) ?>" class="w-300" <?= $editable ? '' : 'readonly' ?>></td>
        <td><?= View::e($i['material_name']) ?></td>
        <td><input type="text" name="item_maker[<?= (int)$i['id'] ?>]" value="<?= View::e($i['maker_name'] ?? '') ?>" class="w-200" maxlength="100" list="maker-list" placeholder="メーカー名" <?= $editable ? '' : 'readonly' ?>></td>
        <td class="num"><input type="number" step="0.001" name="item_qty[<?= (int)$i['id'] ?>]" value="<?= View::e($i['qty']) ?>" class="w-100" <?= $editable ? '' : 'readonly' ?>></td>
        <td><?= View::e($i['unit']) ?></td>
        <td class="num <?= (float)$i['received_qty'] >= (float)$i['qty'] ? 'judge-ok' : ((float)$i['received_qty'] > 0 ? 'judge-tight' : '') ?>">
          <?= View::e(View::num($i['received_qty'], 0)) ?></td>
        <td><input type="text" name="item_note[<?= (int)$i['id'] ?>]" value="<?= View::e($i['note']) ?>" class="w-200" <?= $editable ? '' : 'readonly' ?>></td>
      </tr>
    <?php endforeach; ?>
    <?php if ($items === []): ?>
      <tr><td colspan="7" class="text-center">品目がありません。</td></tr>
    <?php endif; ?>
    </tbody>
  </table>
  <p class="note">数量を0にして保存すると、その品を発注から外します。</p>

  <?php if ($editable): ?>
    <p><button class="btn">内容を保存する</button></p>
  <?php endif; ?>
</form>

<?php if ($editable && $receivable && $items !== []): ?>
<h2 class="sec-title" id="receive">納品された数を入れる</h2>
<p class="note">届いた分だけ入れて保存すると「一部納品」、全品目が揃うと「納品済」に自動で変わります。</p>
<form method="post" action="<?= View::e(App::url('/orders/receive')) ?>" class="box">
  <?= Csrf::field() ?>
  <input type="hidden" name="id" value="<?= (int)$order['id'] ?>">
  <table class="table table-narrow">
    <thead><tr><th>品名</th><th class="num">発注数</th><th class="num">納品された数</th></tr></thead>
    <tbody>
    <?php foreach ($items as $i): ?>
      <tr>
        <td><?= View::e($i['item_name'] ?? $i['material_name']) ?></td>
        <td class="num"><?= View::e(View::num($i['qty'], 0)) ?><?= View::e($i['unit']) ?></td>
        <td class="num"><input type="number" step="0.001" min="0" name="received_qty[<?= (int)$i['id'] ?>]"
               value="<?= View::e($i['received_qty']) ?>" class="w-100"><?= View::e($i['unit']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p><button class="btn">納品数を保存する</button>
     <button class="btn btn-plain" name="receive_all" value="1">全部届いた（納品済にする）</button></p>
</form>
<?php endif; ?>

<?php if ($editable): ?>
<div class="box">
  <strong>状態を変える</strong>
  <?php foreach (OrderController::STATUS_LABELS as $key => $label): ?>
    <?php if ($key === $order['status'] || !in_array($key, OrderController::MANUAL_STATUSES, true)) { continue; } ?>
    <form method="post" action="<?= View::e(App::url('/orders/status')) ?>" class="inline-form">
      <?= Csrf::field() ?>
      <input type="hidden" name="id" value="<?= (int)$order['id'] ?>">
      <input type="hidden" name="status" value="<?= View::e($key) ?>">
      <button class="btn <?= ($next[$order['status']] ?? '') === $key ? '' : 'btn-plain' ?>"><?= View::e($label) ?>にする</button>
    </form>
  <?php endforeach; ?>
</div>
<?php endif; ?>
