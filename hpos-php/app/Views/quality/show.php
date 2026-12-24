<?php /** @var array $report @var array $readings */ ?>
<div class="page-head">
  <h1><?= e($report['report_number']) ?> <?= qc_badge($report['status']) ?></h1>
  <a class="btn" href="<?= e(url('/quality')) ?>">All inspections</a>
</div>
<section class="card">
  <dl class="facts">
    <div><dt>Batch</dt><dd><?= e($report['batch_number']) ?></dd></div>
    <?php if ($report['work_order_number']): ?>
      <div><dt>Production</dt><dd><?= e($report['work_order_number'].' · '.$report['workstation_code']) ?></dd></div>
      <div><dt>Inspected output</dt><dd><?= e(trim_zeros(fmt_num($report['batch_output_qty'],3))) ?> m</dd></div>
    <?php endif; ?>
    <?php if ($report['carton_serial']): ?><div><dt>Sample carton</dt><dd><?= e($report['carton_serial'].' '.$report['printed_ref']) ?></dd></div><?php endif; ?>
    <?php if ($report['sheet_id']): ?><div><dt>Sheet reading</dt><dd><a href="<?= e(url('/quality/sheets/'.$report['sheet_id'])) ?>"><?= e($report['sheet_number'].' / '.App\Controllers\QcSheetController::serial($report)) ?></a> <?= e($report['supervisor']) ?><?= $report['is_void'] ? ' · Voided' : '' ?></dd></div><?php endif; ?>
    <div><dt>Sample size</dt><dd><?= (int) $report['sample_size'] ?></dd></div>
    <div><dt>Inspector</dt><dd><?= e($report['inspector_name']) ?></dd></div>
    <div><dt>When</dt><dd><?= e(fmt_dt($report['inspected_at'])) ?></dd></div>
  </dl>
  <?php if ($report['rework_notes']): ?><p class="notes"><?= nl2br(e($report['rework_notes'])) ?></p><?php endif; ?>
  <?php if (!empty($report['corrective_action'])): ?>
    <h2>Supervisor release</h2>
    <p><strong>Corrective action</strong> <?= e($report['corrective_action']) ?></p>
    <p><strong>Preventive action</strong> <?= e($report['preventive_action']) ?></p>
  <?php endif; ?>
  <?php if (!empty($report['replacement_number'])): ?>
    <p>Replacement work order <?= e($report['replacement_number']) ?></p>
  <?php elseif ($report['status']==='SCRAP' && !empty($report['scheduled']) && $report['is_owner'] && can('WorkOrders','create')): ?>
    <form method="post" action="<?= e(url('/quality/'.$report['id'].'/replace')) ?>">
      <?= App\Core\Csrf::field() ?>
      <h2>Replace scrapped batch</h2>
      <p>Return unused material first. This closes the scrapped run and reserves material for the original line quantity on the same machine and die.</p>
      <?= field('start','Start date',date('Y-m-d'),['type'=>'date','required'=>true]) ?>
      <?= field('end','End date',date('Y-m-d'),['type'=>'date','required'=>true]) ?>
      <button class="btn btn-primary">Approve replacement run</button>
    </form>
  <?php endif; ?>
  <div class="form-actions">
    <?php if ($report['order_id'] && can('Dispatch')): ?><a class="btn" href="<?= e(url('/packing/'.$report['order_id'])) ?>">Review packing</a><?php endif; ?>
    <?php if ($report['job_card_id'] && can('QC','create')): ?><a class="btn" href="<?= e(url('/quality/new?batch='.rawurlencode($report['batch_number']))) ?>">Review batch</a><?php endif; ?>
    <?php if ($report['previous_id']): ?><a class="btn" href="<?= e(url('/quality/'.$report['previous_id'])) ?>">Previous <?= e($report['previous_number']) ?></a><?php endif; ?>
    <?php if ($report['order_id'] && can('SalesOrders')): ?><a class="btn" href="<?= e(url('/orders/'.$report['order_id'])) ?>"><?= e($report['order_number']) ?></a><?php endif; ?>
    <?php if ($report['job_card_id'] && can('Production')): ?><a class="btn" href="<?= e(url('/job-cards/'.$report['job_card_id'].'/run')) ?>">Production run</a><?php endif; ?>
  </div>
</section>
<?php require __DIR__.'/rework_history.php'; ?>
<h2>Measurements</h2>
<div class="card flush qc-measurements">
<table class="table">
  <?php if ($measurements): ?>
  <thead><tr><th>Measurement</th><th>Reading</th><th>Limits at inspection</th><th>Result</th></tr></thead>
  <tbody>
    <?php foreach ($measurements as $m):
      $range = $m['min']!==null || $m['max']!==null;
      $value = $m['reading'];
      if ($m['kind']==='CHOICE') foreach (explode(';',(string)$m['choices']) as $pair) {
          [$code,$label]=array_pad(explode('=',$pair,2),2,''); if ($code===$value) $value=$label;
      }
    ?>
    <tr><td><?= e($m['label']) ?></td><td><?= $value===null ? '—' : e($value.' '.$m['unit']) ?></td>
      <td><?= $range ? e(($m['min']??'—').' – '.($m['max']??'—')) : '—' ?></td>
      <td><?= $value===null ? 'No reading' : ($m['bad'] ? pill('Outside specification','fail') : (($range || $m['kind']==='CHOICE') ? pill('Within specification','ok') : 'Manual review')) ?></td></tr>
    <?php endforeach; ?>
  <?php else: ?>
  <thead><tr><th>Measurement</th><th>Reading</th></tr></thead>
  <tbody>
  <?php foreach ($readings as [$label,$value]): ?>
    <tr><td><?= e($label) ?></td><td><?= e($value) ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$readings): ?><tr><td colspan="2" class="muted">No measurements recorded.</td></tr><?php endif; ?>
  <?php endif; ?>
  </tbody>
</table>
</div>
