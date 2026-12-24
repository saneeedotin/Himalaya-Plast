<?php
$money = static fn($v) => $v === null ? '—' : '₹'.fmt_num($v);
$filters = ['all'=>'All','missing'=>'Missing invoice','unknown'=>'Unverified','due'=>'Due today','late'=>'Overdue','partial'=>'Part paid','paid'=>'Paid'];
$filter = !$order && isset($filters[$filter]) ? $filter : 'all';
$counts = $summary ? array_combine(array_keys($filters),[$summary['total_rows'],$summary['missing'],$summary['unverified'],$summary['due'],$summary['late'],$summary['partial_count'],$summary['paid_count']]) : [
    'missing'=>count(array_filter($rows,fn($r)=>!$r['entry_id'] && !$r['invoice_id'])),
    'unknown'=>count(array_filter($rows,fn($r)=>$r['state']==='Unverified'))];
$posted = array_filter($rows,fn($r)=>$r['invoice_id']);
$open = $summary['ledger_open'] ?? array_sum(array_column($posted,'balance'));
$late = $summary['ledger_late'] ?? array_sum(array_column(array_filter($posted,fn($r)=>$r['days_late']>0),'balance'));
$external = $summary['external_open'] ?? array_sum(array_column(array_filter($rows,fn($r)=>$r['entry_id']),'balance'));
?>
<div class="page-head">
  <h1><?= $order ? e($rows[0]['order_number']).' · Collections' : 'BookKeeper follow-up' ?></h1>
  <div class="head-actions">
    <?php if ($order): ?><a class="btn" href="<?= e(url('/collections')) ?>">All collections</a><?php endif; ?>
    <?php if ($editable && ($order ? empty($rows[0]['invoice_id']) : $summary['total_rows'])): ?><a class="btn" href="<?= e(url('/collections/review?order='.$order)) ?>">Enter manually</a><?php endif; ?>
  </div>
</div>
<div class="stats">
  <?php foreach (['HPOS outstanding'=>$money($open),'HPOS overdue'=>$money($late),'Payment unverified'=>$counts['unknown'],'Missing invoice'=>$counts['missing']] as $label=>$v): ?>
    <div class="card"><div class="muted"><?= e($label) ?></div><h2><?= e($v) ?></h2></div>
  <?php endforeach; ?>
</div>
<?php if ($external>0): ?>
<p class="muted">BookKeeper follow-up has a further <?= e($money($external)) ?> in recorded balances outside the HPOS ledger. Unverified payments are excluded.</p>
<?php endif; ?>
<?php if ($editable && (!$order || empty($rows[0]['invoice_id']))): ?>
<details class="record-group" <?= $archive || $filePage>1 ? 'open' : '' ?>>
  <summary>Upload a BookKeeper invoice or receipt</summary>
  <p class="muted">Choose one invoice at a time. Review the suggested order and figures before saving.</p>
  <form method="post" enctype="multipart/form-data" action="<?= e(url('/collections/upload')) ?>">
    <?= App\Core\Csrf::field() ?>
    <label for="document">PDF, JPEG, PNG or WebP · Up to 2 MiB</label>
    <div class="form-actions"><input type="file" name="document" id="document" accept="application/pdf,image/jpeg,image/png,image/webp" required>
    <button class="btn btn-primary">Read document</button></div>
  </form>
  <?php if (!$order): ?>
  <h3><?= $archive ? 'Archived uploads' : 'Awaiting review' ?></h3>
  <p class="muted">Document tables use approximately <?= fmt_num($storage/1048576) ?> MiB. Archiving keeps the original. Review unused uploads after 30 days.</p>
  <a href="<?= e(url('/collections?archive='.(int)!$archive)) ?>"><?= $archive ? 'Pending uploads' : 'Archived uploads' ?></a>
  <?php foreach (array_slice($pending,0,20) as $f): ?>
  <form method="post" class="form-actions" action="<?= e(url('/collections/'.$f['id'].'/archive')) ?>">
    <?= App\Core\Csrf::field() ?><input type="hidden" name="hide" value="<?= (int)!$archive ?>">
    <a href="<?= e(url('/collections/review?file='.$f['id'])) ?>"><?= e($f['filename']) ?> · Review</a>
    <?= e(fmt_dt($f['created_at'])) ?> · <?= fmt_num($f['bytes']/1024) ?> KiB
    <button class="btn"><?= $archive ? 'Restore' : 'Archive' ?></button>
  </form>
  <?php endforeach; ?>
  <?php foreach (['Previous uploads'=>$filePage-1,'More uploads'=>$filePage+1] as $label=>$n): if ($n>0 && ($n<$filePage || count($pending)>20)): ?>
    <a class="btn" href="<?= e(url('/collections?archive='.(int)$archive.'&files='.$n)) ?>"><?= e($label) ?></a>
  <?php endif; endforeach; endif; ?>
</details>
<?php endif; ?>
<h2><?= $order ? e($rows[0]['customer_name']) : 'Payment queue' ?></h2>
<?php if (!$order): ?><nav class="tabs" aria-label="Filter collections">
  <?php foreach ($filters as $key=>$name): ?><a class="<?= $filter===$key?'active':'' ?>" href="<?= e(url('/collections?view='.$key)) ?>"><?= e($name) ?> (<?= $counts[$key] ?>)</a><?php endforeach; ?>
</nav><?php endif; ?>
<div class="card flush qc-measurements">
<table class="table">
  <thead><tr><th>Order / customer</th><th>Invoice</th><th>Due date</th><th class="num">Billed</th><th class="num">Settled</th><th class="num">Balance</th><th>Status</th><th>Next step</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $r): ?>
    <tr>
      <td><a href="<?= e(url('/collections?order='.$r['id'])) ?>"><?= e($r['order_number']) ?></a><br><?= e($r['customer_name']) ?>
        <?php if ($r['note_id'] && can('Dispatch')): ?><br><a href="<?= e(url('/dispatch/'.$r['note_id'])) ?>">Delivery note</a><?php endif; ?></td>
      <td><?= e($r['invoice_no'] ?: '—') ?></td>
      <td><?= e(fmt_date($r['due_date']) ?: '—') ?><?php if ($r['days_late'] !== null && $r['days_late']>=0): ?><br><?= pill($r['days_late'] ? $r['days_late'].' days late':'Due today','fail') ?><?php endif; ?></td>
      <td class="num"><?= $money($r['total']) ?></td><td class="num"><?= $money($r['received']) ?></td><td class="num"><?= $money($r['balance']) ?></td>
      <td><?= pill($r['state'],$r['state']==='Paid'?'ok':'neutral') ?></td>
      <td><?php if ($r['invoice_id']): ?><a class="btn" href="<?= e(url('/invoices/'.$r['invoice_id'])) ?>">View invoice</a>
        <?php if ($r['balance']>0 && can('Accounts','create')): ?><a href="<?= e(url('/payments/new?sales_invoice='.$r['invoice_id'])) ?>">Record payment</a><?php endif; ?>
      <?php elseif ($r['note_id'] && can('Accounts','update')): ?>
        <form method="post" action="<?= e(url('/dispatch/'.$r['note_id'].'/bill')) ?>" data-confirm="Post the shipped quantities as a GST invoice? Check that no external invoice exists.">
          <?= App\Core\Csrf::field() ?><button class="btn">Issue GST invoice</button>
        </form>
      <?php elseif ($editable): ?><a class="btn" href="<?= e(url('/collections/review?order='.$r['id'].'&entry='.$r['entry_id'])) ?>"><?= $r['entry_id'] ? 'Update' : 'Add invoice' ?></a>
      <?php else: ?><a href="<?= e(url('/collections?order='.$r['id'])) ?>">History</a><?php endif; ?></td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="8" class="muted"><?= !empty($summary['total_rows']) ? 'No matching invoices.' : 'Dispatched orders will appear here.' ?></td></tr><?php endif; ?>
  </tbody>
</table>
</div>
<?php if (!$order): foreach (['Previous'=>$page-1,'Next'=>$page+1] as $label=>$n): if ($n>0 && ($n<$page || $page*50<$counts[$filter])): ?>
  <a class="btn" href="<?= e(url('/collections?view='.$filter.'&page='.$n)) ?>"><?= e($label) ?></a>
<?php endif; endforeach; endif; ?>
<p class="muted">Totals exclude missing invoices and unverified payments. Paid status applies to each invoice. Posted HPOS invoices use ledger balances. BookKeeper observations appear for orders without a posted invoice.</p>
<?php if ($order): ?>
<h2>Review history</h2>
<section class="card">
  <?php foreach ($history as $h): ?>
  <p><strong><?= e($h['invoice_no']) ?><?= $h['voided'] ? ' · Voided' : '' ?></strong> · <?= e($h['author']) ?> · <?= e(fmt_dt($h['created_at'])) ?><br>
    Billed <?= $money($h['total']) ?> · Received <?= $h['received']===null?'unverified':$money($h['received']) ?> · Due <?= e(fmt_date($h['due_date'])) ?>
    <?= e(implode(' · ',array_filter([$h['received_on'],$h['reference_no']]))) ?><br><?= e($h['reason']) ?>
    <?php if ($h['file_id']): ?> · <a href="<?= e(url('/collections/'.$h['file_id'].'/original')) ?>"><?= e($h['filename']) ?></a><?php endif; ?>
  </p>
  <?php endforeach; ?>
  <?php if (!$history): ?><p>No payment evidence recorded yet.</p><?php endif; ?>
  <?php if (can('SalesOrders')): ?><a class="btn" href="<?= e(url('/orders/'.$order)) ?>">View sales order</a><?php endif; ?>
</section>
<?php endif; ?>
