<?php
$money = static fn($v) => $v === null ? '—' : '₹'.fmt_num($v);
$filters = ['all'=>'All','missing'=>'Missing invoice','unknown'=>'Unverified','due'=>'Due today','late'=>'Overdue','partial'=>'Part paid','paid'=>'Paid'];
$filter = !$order && isset($filters[$_GET['view'] ?? '']) ? $_GET['view'] : 'all';
$groups = array_fill_keys(array_keys($filters), []);
$open = $late = 0;
foreach ($rows as $r) {
    $groups['all'][]=$r;
    $state = array_search($r['state'],$filters,true);
    if ($state) $groups[$state][]=$r;
    if ($r['days_late'] !== null && $r['days_late'] >= 0) {
        $groups[$r['days_late'] > 0 ? 'late' : 'due'][]=$r;
    }
    $open += (float)$r['balance'];
    if ($r['days_late']>0) $late += (float)$r['balance'];
}
?>
<div class="page-head">
  <h1><?= $order ? e($rows[0]['order_number']).' · Collections' : 'BookKeeper follow-up' ?></h1>
  <div class="head-actions">
    <?php if ($order): ?><a class="btn" href="<?= e(url('/collections')) ?>">All collections</a><?php endif; ?>
    <?php if ($editable && $rows): ?><a class="btn" href="<?= e(url('/collections/review?order='.$order)) ?>">Enter manually</a><?php endif; ?>
  </div>
</div>
<div class="stats">
  <?php foreach (['Verified outstanding'=>$money($open),'Verified overdue'=>$money($late),'Payment unverified'=>count($groups['unknown']),'Missing invoice'=>count($groups['missing'])] as $label=>$v): ?>
    <div class="card"><div class="muted"><?= e($label) ?></div><h2><?= e($v) ?></h2></div>
  <?php endforeach; ?>
</div>
<?php if ($editable): ?>
<section class="card">
  <h2>Upload a BookKeeper invoice or receipt</h2>
  <p class="muted">Choose one invoice at a time. Review the suggested order and figures before saving.</p>
  <form method="post" enctype="multipart/form-data" action="<?= e(url('/collections/upload')) ?>">
    <?= App\Core\Csrf::field() ?>
    <label for="document">PDF, JPEG, PNG or WebP · Up to 2 MiB</label>
    <div class="form-actions"><input type="file" name="document" id="document" accept="application/pdf,image/jpeg,image/png,image/webp" required>
    <button class="btn btn-primary">Read document</button></div>
  </form>
  <?php if ($pending): ?><h3>Awaiting review</h3>
  <?php foreach ($pending as $f): ?><p><a href="<?= e(url('/collections/review?file='.$f['id'])) ?>"><?= e($f['filename']) ?> · Review</a></p><?php endforeach; endif; ?>
</section>
<?php endif; ?>
<h2><?= $order ? e($rows[0]['customer_name']) : 'Payment queue' ?></h2>
<?php if (!$order): ?><nav class="tabs" aria-label="Filter collections">
  <?php foreach ($filters as $key=>$name): ?><a class="<?= $filter===$key?'active':'' ?>" href="<?= e(url('/collections?view='.$key)) ?>"><?= e($name) ?> (<?= count($groups[$key]) ?>)</a><?php endforeach; ?>
</nav><?php endif; ?>
<div class="card flush qc-measurements">
<table class="table">
  <thead><tr><th>Order / customer</th><th>Invoice</th><th>Due date</th><th class="num">Billed</th><th class="num">Received</th><th class="num">Balance</th><th>Status</th><th>Next step</th></tr></thead>
  <tbody>
  <?php foreach ($groups[$filter] as $r): ?>
    <tr>
      <td><a href="<?= e(url('/collections?order='.$r['id'])) ?>"><?= e($r['order_number']) ?></a><br><?= e($r['customer_name']) ?></td>
      <td><?= e($r['invoice_no'] ?: '—') ?></td>
      <td><?= e($r['due_date'] ?: '—') ?><?php if ($r['days_late'] !== null && $r['days_late']>=0): ?><br><?= pill($r['days_late'] ? $r['days_late'].' days late':'Due today','fail') ?><?php endif; ?></td>
      <td class="num"><?= $money($r['total']) ?></td><td class="num"><?= $money($r['received']) ?></td><td class="num"><?= $money($r['balance']) ?></td>
      <td><?= pill($r['state'],$r['state']==='Paid'?'ok':'neutral') ?></td>
      <td><?php if ($editable): ?><a class="btn" href="<?= e(url('/collections/review?order='.$r['id'].'&entry='.$r['entry_id'])) ?>"><?= $r['entry_id'] ? 'Update' : 'Add invoice' ?></a>
      <?php else: ?><a href="<?= e(url('/collections?order='.$r['id'])) ?>">History</a><?php endif; ?></td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$groups[$filter]): ?><tr><td colspan="8" class="muted"><?= $rows ? 'No matching invoices.' : 'Dispatched orders will appear here.' ?></td></tr><?php endif; ?>
  </tbody>
</table>
</div>
<p class="muted">Totals exclude missing invoices and unverified payments. Paid status applies to each invoice. BookKeeper remains the accounting record.</p>
<?php if ($order): ?>
<h2>Review history</h2>
<section class="card">
  <?php foreach ($history as $h): ?>
  <p><strong><?= e($h['invoice_no']) ?><?= $h['voided'] ? ' · Voided' : '' ?></strong> · <?= e($h['author']) ?> · <?= e(fmt_dt($h['created_at'])) ?><br>
    Billed <?= $money($h['total']) ?> · Received <?= $h['received']===null?'unverified':$money($h['received']) ?> · Due <?= e($h['due_date']) ?>
    <?= e(implode(' · ',array_filter([$h['received_on'],$h['reference_no']]))) ?><br><?= e($h['reason']) ?>
    <?php if ($h['file_id']): ?> · <a href="<?= e(url('/collections/'.$h['file_id'].'/original')) ?>"><?= e($h['filename']) ?></a><?php endif; ?>
  </p>
  <?php endforeach; ?>
  <?php if (!$history): ?><p>No payment evidence recorded yet.</p><?php endif; ?>
  <?php if (can('SalesOrders')): ?><a class="btn" href="<?= e(url('/orders/'.$order)) ?>">View sales order</a><?php endif; ?>
</section>
<?php endif; ?>
