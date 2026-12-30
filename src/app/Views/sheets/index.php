<?php
use App\Core\App;
use App\Core\Clock;
use App\Core\Csrf;
use App\Core\View;
$title = '原材料発注一覧';
?>
<h1 class="page-title">原材料発注一覧</h1>
<p class="page-lead">商品と製造数ごとに1枚ずつ作ります。開くとExcelの「原材料発注一覧」と同じ並びで入力できます。</p>

<table class="table">
  <thead><tr><th>商品</th><th class="num">製造数</th><th class="num">材料の発注</th><th>メモ</th><th>更新</th></tr></thead>
  <tbody>
  <?php foreach ($sheets as $s): ?>
    <tr>
      <td><a href="<?= View::e(App::url('/sheets/show?id=' . (int)$s['id'])) ?>"><?= View::e($s['product_name']) ?></a></td>
      <td class="num"><?= View::e(View::num($s['qty'])) ?></td>
      <td class="num"><?= (int)$s['done_count'] ?>／<?= (int)$s['order_count'] ?> 件 済</td>
      <td><?= View::e($s['note']) ?></td>
      <td><?= View::e(Clock::dt($s['updated_at'])) ?></td>
    </tr>
  <?php endforeach; ?>
  <?php if ($sheets === []): ?>
    <tr><td colspan="5" class="note">まだありません。下から作ってください。</td></tr>
  <?php endif; ?>
  </tbody>
</table>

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
