<?php
use App\Core\App;
use App\Core\Csrf;
use App\Core\View;
$title = '受注一覧';
$shortDate = static function (?string $ymd): string {
    if (!$ymd || !preg_match('/^\d{4}-(\d{2})-(\d{2})$/', $ymd, $m)) {
        return '';
    }
    return (int)$m[1] . '/' . (int)$m[2];
};
?>
<h1 class="page-title">受注一覧</h1>
<p class="page-lead">商品ごとの受注・製造数と受注日を管理します。商品名を押すと原材料発注一覧が開きます。カレンダー部分は表をドラッグして横スライドできます。</p>

<div class="order-board" data-order-date-url="<?= View::e(App::url('/sheets/order-date')) ?>" data-csrf="<?= View::e(Csrf::token()) ?>">
  <div class="order-board-left">
    <table class="table order-board-table">
      <thead>
        <tr>
          <th class="col-prod" rowspan="2">商品</th>
          <th class="col-odate" rowspan="2">受注日</th>
          <th class="num col-qty" rowspan="2">製造数</th>
          <th class="num col-ord" rowspan="2">材料の発注</th>
        </tr>
        <tr class="order-board-subhead"></tr>
      </thead>
      <tbody>
      <?php foreach ($sheets as $s): ?>
        <tr data-sheet-id="<?= (int)$s['id'] ?>">
          <td class="col-prod"><a href="<?= View::e(App::url('/sheets/show?id=' . (int)$s['id'])) ?>"><?= View::e($s['product_name']) ?></a></td>
          <td class="col-odate">
            <?php if ($canEdit): ?>
              <input type="date" class="js-order-date" data-sheet-id="<?= (int)$s['id'] ?>" value="<?= View::e($s['order_date'] ?? '') ?>" aria-label="受注日">
            <?php else: ?>
              <?= View::e(View::d($s['order_date'] ?? '')) ?>
            <?php endif; ?>
          </td>
          <td class="num col-qty"><?= View::e(View::num($s['qty'])) ?></td>
          <td class="num col-ord"><?= (int)$s['done_count'] ?>／<?= (int)$s['order_count'] ?> 件 済</td>
        </tr>
      <?php endforeach; ?>
      <?php if ($sheets === []): ?>
        <tr><td colspan="4" class="note">まだありません。下から作ってください。</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>

  <div class="order-board-cal sheet-wrap" aria-label="週単位カレンダー（ドラッグで横スライド）">
    <table class="table order-cal-table">
      <thead>
        <tr class="cal-month-row">
          <?php foreach ($months as $m): ?>
            <th colspan="<?= (int)$m['span'] ?>"><?= View::e($m['label']) ?></th>
          <?php endforeach; ?>
        </tr>
        <tr class="cal-week-row">
          <?php foreach ($weeks as $w): ?>
            <th class="<?= $w['is_current'] ? 'is-current' : '' ?>" title="<?= View::e($w['start'] . ' 〜 ' . $w['end']) ?>"><?= View::e($w['label']) ?>〜</th>
          <?php endforeach; ?>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($sheets as $s):
          $od = (string)($s['order_date'] ?? '');
      ?>
        <tr data-sheet-id="<?= (int)$s['id'] ?>">
          <?php foreach ($weeks as $w):
              $hit = $od !== '' && $od >= $w['start'] && $od <= $w['end'];
          ?>
            <td class="cal-cell<?= $w['is_current'] ? ' is-current' : '' ?><?= $hit ? ' has-mark' : '' ?>"
                data-week-start="<?= View::e($w['start']) ?>"
                data-week-end="<?= View::e($w['end']) ?>">
              <?php if ($hit): ?>
                <span class="cal-mark" title="受注日：<?= View::e(View::d($od)) ?>"><?= View::e($shortDate($od)) ?></span>
              <?php endif; ?>
            </td>
          <?php endforeach; ?>
        </tr>
      <?php endforeach; ?>
      <?php if ($sheets === []): ?>
        <tr><td colspan="<?= count($weeks) ?>" class="note">&nbsp;</td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php if ($canEdit): ?>
<h2 class="sec-title">新しく作る</h2>
<form method="post" action="<?= View::e(App::url('/sheets/create')) ?>" class="inline-form js-sheet-create-form">
  <?= Csrf::field() ?>
  商品名
  <input type="text" name="product_name" list="sheet-product-list" class="w-300" maxlength="100"
         placeholder="既存から選ぶか、新しい商品名を入力" autocomplete="off" required>
  <datalist id="sheet-product-list">
    <?php foreach ($products as $p): ?>
      <option value="<?= View::e($p['name']) ?>"></option>
    <?php endforeach; ?>
  </datalist>
  受注日 <input type="date" name="order_date" value="<?= View::e($today) ?>">
  製造数 <input type="number" name="qty" min="0" step="1" class="w-100" required>
  <button class="btn">作る</button>
</form>
<p class="note">登録済みの商品を選ぶと配合を引き継ぎます。新しい商品名をそのまま入力して「作る」を押すと商品マスタにも自動登録され、開いた画面から部位や原材料を追加できます。</p>
<h2 class="sec-title">Excelから取り込む</h2>
<form method="post" action="<?= View::e(App::url('/sheets/upload')) ?>" enctype="multipart/form-data" class="inline-form">
  <?= Csrf::field() ?>
  <input type="file" name="file" accept=".xlsx" required>
  <button class="btn">読み込む</button>
</form>
<p class="note">「原材料発注一覧」と同じ形のExcel（部位名・発注先・原材料名…の表、資材関連、製造数とB数）を読み込みます。登録する前に、内容を確かめる画面が出ます。</p>
<?php endif; ?>
