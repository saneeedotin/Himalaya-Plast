<?php /** @var list<array> $reports @var ?string $status */
$statuses = App\Controllers\QualityController::STATUSES; ?>
<div class="page-head">
  <h1>Quality control</h1>
  <?php if (can('QC', 'create')): ?><a class="btn btn-primary" href="<?= e(url('/quality/new')) ?>">New inspection</a><?php endif; ?>
</div>
<?php if ($status===null): ?>
<section class="card">
  <div class="journey-head"><h2>Production batches</h2>
    <a class="btn" href="<?= e(url('/quality/sheets')) ?>">QC sheets</a></div>
  <?php if (!$queue): ?><p class="muted">No production stock is awaiting a decision.</p><?php endif; ?>
  <?php foreach ($queue as $b): ?>
    <div class="qc-queue">
      <div><strong><?= e($b['name']) ?></strong><small><?= e($b['batch_number'].' · '.($b['order_number'] ?: $b['work_order_number'])) ?></small></div>
      <div><?= e(trim_zeros(fmt_num($b['quantity'],3))) ?> m<small><?= (int)$b['cartons'] ?> cartons</small></div>
      <div><?= qc_badge($b['verdict']) ?><?php if ($b['run_number']): ?><small><?= e($b['run_number']) ?></small><?php endif; ?></div>
      <?php if (can('QC','create')): ?>
        <a class="btn <?= in_array($b['verdict'],['WAITING','RECHECK'],true) ? 'btn-primary' : '' ?>" href="<?= e(url('/quality/new?batch='.rawurlencode($b['batch_number']))) ?>"><?= match($b['verdict']) {'WAITING'=>'Inspect','RECHECK'=>'Reinspect',default=>'Review'} ?></a>
      <?php elseif ($b['previous_id']): ?><a class="btn" href="<?= e(url('/quality/'.$b['previous_id'])) ?>">Report</a><?php endif; ?>
    </div>
  <?php endforeach; ?>
</section>
<?php endif; ?>
<h2>Inspection reports</h2>
<nav class="tabs" aria-label="Result">
  <a href="<?= e(url('/quality')) ?>"<?= $status === null ? ' class="active" aria-current="page"' : '' ?>>All</a>
  <?php foreach ($statuses as $k => $label): ?>
    <a href="<?= e(url('/quality?status=' . $k)) ?>"<?= $status === $k ? ' class="active" aria-current="page"' : '' ?>><?= e($label) ?></a>
  <?php endforeach; ?>
</nav>
<div class="card flush">
<table class="table">
  <thead><tr><th>Report</th><th>Batch</th><th>Result</th><th class="num">Sample</th><th>Inspector</th><th>When</th><th class="row-tools">Actions</th></tr></thead>
  <tbody>
  <?php foreach ($reports as $r): ?>
    <tr>
      <td><a href="<?= e(url('/quality/' . $r['id'])) ?>"><?= e($r['report_number']) ?></a></td>
      <td><?= e($r['batch_number']) ?></td>
      <td><?= qc_badge($r['status']) ?></td>
      <td class="num"><?= (int) $r['sample_size'] ?></td>
      <td><?= e($r['inspector_name']) ?></td>
      <td><?= e(fmt_dt($r['inspected_at'])) ?></td>
      <td class="row-tools"><?= row_actions('/quality/' . $r['id'], 'QC', $r['report_number'], false, false) ?></td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$reports): ?><tr><td colspan="7" class="muted">No inspections<?= $status ? ' with this result' : ' yet' ?>.</td></tr><?php endif; ?>
  </tbody>
</table>
</div>
