<section class="card po-document">
  <div class="journey-head">
    <h2>Customer purchase order</h2>
    <a href="<?= e(url('/customer-pos/' . $doc['id'] . '/original')) ?>">Download original ↓</a>
  </div>
  <p><?= e($doc['original_name']) ?></p>
  <?php if (!empty($doc['data']['terms'])): ?><p>PO terms · <?= e($doc['data']['terms']) ?></p><?php endif; ?>
  <?php if (!empty($doc['data']['schedule'])): ?>
    <p>Requested delivery schedule</p>
    <ul><?php foreach ($doc['data']['schedule'] as $entry): ?><li><?= e($entry) ?></li><?php endforeach; ?></ul>
  <?php endif; ?>
  <?php foreach ($doc['data']['warnings'] ?? [] as $warning): ?>
    <p class="alert alert-error"><?= e($warning) ?></p>
  <?php endforeach; ?>
  <?php if (!empty($doc['data']['lines'])): ?>
  <ol>
    <?php foreach ($doc['data']['lines'] as $li): ?>
      <li><?= e(trim($li['code'] . ' ' . $li['description'])) ?> · <b><?= e($li['qty'] ?: 'Check quantity') ?> m × ₹<?= e($li['rate']) ?></b></li>
    <?php endforeach; ?>
  </ol>
  <?php endif; ?>
  <?php foreach ($doc['data']['pages'] ?? [] as $n => $page): ?>
    <details><summary>Read extracted text · Page <?= $n+1 ?></summary><pre><?= e($page) ?></pre></details>
  <?php endforeach; ?>
</section>
