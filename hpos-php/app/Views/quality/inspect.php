<?php
$batchNo = $batch['batch_number'];
$path = '/quality/new?batch='.rawurlencode($batchNo);
$blocked = in_array($batch['rework_state'],['OPEN','RUNNING'],true);
$jobsById = [];
foreach ($jobs as $j) $jobsById[$j['job_card_id']] = $j['workstation_code'].' · '.trim_zeros(fmt_num($j['good_qty'],3)).' m'.($j['die_code'] ? ' · '.$j['die_code'] : '');
$jobId = $source['job_card_id'] ?? $post['job'] ?? array_key_first($jobsById);
$serials = [];
foreach ($cartons as $c) $serials[$c['serial']] = $c['serial'].($c['printed_ref'] ? ' / '.$c['printed_ref'] : '').' · '.trim_zeros($c['metres']).' m';
$results = ['PASS'=>'Approve batch','PENDING'=>'Place on hold','REJECT'=>'Reject','REWORK'=>'Send for rework','SCRAP'=>'Scrap whole batch'];
$release = in_array($batch['last_result'], ['PENDING','REWORK'], true);
if ($release && !$batch['supervisor_access']) unset($results['PASS']);
if ($batch['last_result']==='REJECT') unset($results['PASS'],$results['PENDING'],$results['REJECT']);
if ($batch['packed_stock']>0 || (float)$batch['physical_stock']!==(float)$batch['quantity']) unset($results['SCRAP']);
?>
<div class="page-head">
  <h1>Batch inspection</h1>
  <div class="head-actions">
    <?php if ($batch['sales_order_id'] && can('SalesOrders')): ?><a class="btn" href="<?= e(url('/orders/'.$batch['sales_order_id'])) ?>"><?= e($batch['order_number']) ?></a><?php endif; ?>
    <a class="btn" href="<?= e(url('/quality')) ?>">All inspections</a>
  </div>
</div>
<section class="card">
  <div class="journey-head">
    <div><small><?= e($batch['work_order_number'].' · '.$batch['code']) ?></small><h2><?= e($batch['name']) ?></h2></div>
    <?= qc_badge($batch['verdict']) ?>
  </div>
  <dl class="run-metrics">
    <div><dt>Batch</dt><dd><?= e($batchNo) ?></dd></div>
    <?php if ($batch['colour']): ?><div><dt>Expected colour</dt><dd><?= e($batch['colour']) ?></dd></div><?php endif; ?>
    <div><dt>Produced</dt><dd><?= e(trim_zeros(fmt_num($batch['quantity'],3))) ?> m</dd></div>
    <div><dt>Production cartons</dt><dd><?= (int)$batch['cartons'] ?></dd></div>
    <div><dt>Run</dt><dd><?= e(implode(', ',array_column($jobs,'workstation_code'))) ?></dd></div>
  </dl>
  <?php if ($batch['rework_notes']): ?><p><?= e($batch['report_number'].' · '.$batch['rework_notes']) ?></p><?php endif; ?>
  <?php if ($batch['verdict']==='RECHECK'): ?>
    <p><?= e($batch['run_number'] ? 'Rework completed. Review the correction and enter fresh measurements.' : 'More metres were produced after approval. Inspect the new total.') ?></p>
  <?php elseif ($batch['verdict']==='REJECT'): ?><p>This batch is blocked. Choose rework or scrap to resolve the rejection.</p><?php endif; ?>
</section>
<?php require __DIR__.'/rework_history.php'; ?>
<?php if (!empty($error)): ?><p role="alert" class="alert alert-error"><?= e($error) ?></p><?php endif; ?>
<?php if (!$batch['available'] || !$jobs): ?>
  <p class="card">No production stock is available for inspection.</p>
<?php elseif ($blocked): ?>
  <section class="card"><h2>Waiting for production</h2><p>Complete the rework on the shop floor before inspecting again. Packing remains blocked.</p>
    <?php if (can('Production')): ?><a class="btn" href="<?= e(url('/shop-floor#rework')) ?>">Open rework</a><?php endif; ?>
  </section>
<?php else: ?>
<?php if ($sheets): ?>
<details class="card"<?= $source ? ' open' : '' ?>>
  <summary>Signed QC readings · <?= count($sheets) ?> recent</summary>
  <?php foreach ($sheets as $s): ?>
    <div class="run-line">
      <div><a href="<?= e(url('/quality/sheets/'.$s['sheet_id'])) ?>"><?= e($s['sheet_number'].' / '.App\Controllers\QcSheetController::serial($s)) ?></a>
        <small><?= e(fmt_dt($s['measured_at']).' · '.($s['supervisor'] ?: $s['authorised_name'])) ?></small></div>
      <?= $s['out_of_range'] ? pill($s['out_params'] ?: 'Out of range','fail') : '' ?>
      <a class="btn" href="<?= e(url($path.'&row='.$s['id'])) ?>">Use reading</a>
    </div>
  <?php endforeach; ?>
</details>
<?php endif; ?>
<form method="post" action="<?= e(url('/quality/decision')) ?>" data-inspection>
  <?= App\Core\Csrf::field() ?>
  <input type="hidden" name="batch_number" value="<?= e($batchNo) ?>">
  <input type="hidden" name="revision" value="<?= e($post['revision'] ?? $batch['revision']) ?>">
  <section class="card">
    <div class="journey-head"><h2>Measurements</h2>
      <?php if ($jobId): ?><a class="btn" href="<?= e(url('/quality/sheets/new?job_card='.$jobId)) ?>">Start QC sheet</a><?php endif; ?>
    </div>
    <?php if ($source): ?>
      <input type="hidden" name="row_id" value="<?= e($source['id']) ?>">
      <p>Sheet reading <?= e($source['sheet_number'].' / '.App\Controllers\QcSheetController::serial($source).' · '.($source['supervisor'] ?: $source['authorised_name'])) ?>. <a href="<?= e(url($path)) ?>">Enter fresh readings</a></p>
    <?php endif; ?>
    <div class="qc-inputs">
      <div><?= select_field('job','Production run',$jobId,$jobsById,['required'=>true]) ?></div>
      <div><?= field('sample_size','Sample size',$post['sample_size'] ?? '5',['type'=>'number','min'=>1,'max'=>1000000,'required'=>true]) ?></div>
      <div><?= select_field('serial','Sample carton',$source['carton_serial'] ?? $post['serial'] ?? '',$serials,['blank'=>'Batch sample']) ?></div>
    </div>
    <p class="muted">Approval covers the entire recorded batch. Check readings marked for manual review against the agreed specification.</p>
    <?php foreach ($fields as $f):
      $code=$f['code']; $lo=$f['min_value']; $hi=$f['max_value'];
      $val=$values[$code] ?? (!$source && $f['kind']==='CHOICE' ? ($f['colour_key'] ?? '') : ''); $choices=[];
      if ($f['kind']==='CHOICE') foreach (explode(';',(string)$f['choices']) as $pair) {
          [$k,$label] = array_pad(explode('=',$pair,2),2,''); $choices[$k]=$label;
      }
      $range = $lo!==null || $hi!==null;
      $guide = $range ? ($lo===null ? 'Up to '.trim_zeros($hi) : ($hi===null ? 'At least '.trim_zeros($lo) : trim_zeros($lo).' – '.trim_zeros($hi))) :
          ($f['bad_values'] ? 'Check fitting or choice' : 'Manual review');
    ?>
      <div class="qc-reading" data-low="<?= e($lo) ?>" data-high="<?= e($hi) ?>" data-bad="<?= e($f['bad_values']) ?>">
        <label for="reading-<?= e($code) ?>"><?= e($f['label'].($f['unit'] ? ' ('.$f['unit'].')' : '')) ?>
          <small><?= e($guide) ?></small></label>
        <?php if ($choices): ?>
          <select name="reading[<?= e($code) ?>]" id="reading-<?= e($code) ?>"<?= $source ? ' disabled' : '' ?>>
            <option value="">Choose…</option>
            <?php foreach ($choices as $k=>$label): ?><option value="<?= e($k) ?>"<?= (string)$k===(string)$val ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
          </select>
        <?php else: ?>
          <input name="reading[<?= e($code) ?>]" id="reading-<?= e($code) ?>" value="<?= e($val) ?>" <?= $f['kind']==='NUMBER' ? 'type="number" min="0" step="0.0001" inputmode="decimal"' : 'maxlength="100"' ?><?= $source ? ' readonly' : '' ?>>
        <?php endif; ?>
        <span class="muted" aria-live="polite"></span>
      </div>
    <?php endforeach; ?>
    <?php if (!$fields): ?><p>Enable measurement fields in QC setup before approving a batch.</p><?php endif; ?>
  </section>
  <section class="card">
    <h2>Inspection decision</h2>
    <p class="muted" data-verdict-hint aria-live="polite">Complete all readings for approval. Other decisions require a reason.</p>
    <?= select_field('result','Decision',$post['result'] ?? '',$results,['blank'=>'Choose a decision','required'=>true]) ?>
    <?php if ($release && !$batch['supervisor_access']): ?>
      <p class="alert alert-error">Release needs an administrator or a manager with QC access. You can still record a defect.</p>
    <?php endif; ?>
    <?= textarea_field('notes','Findings and next action',$post['notes'] ?? '',['rows'=>2,'maxlength'=>500]) ?>
    <?php if ($release && $batch['supervisor_access']): ?>
      <div data-capa>
        <h3>Supervisor release</h3>
        <p>Explain the release in the findings above. Record how the defect was corrected and how it will be prevented.</p>
        <?= textarea_field('corrective','Corrective action',$post['corrective'] ?? '',['rows'=>2,'maxlength'=>500]) ?>
        <?= textarea_field('preventive','Preventive action',$post['preventive'] ?? '',['rows'=>2,'maxlength'=>500]) ?>
      </div>
    <?php endif; ?>
    <?php if (isset($results['SCRAP'])): ?><label class="check" data-scrap-confirm><input type="checkbox" name="write_off" value="1"> Confirm scrap of <?= e(trim_zeros($batch['quantity'])) ?> m and deduct the whole batch from stock</label><?php endif; ?>
    <div class="form-actions"><button class="btn btn-primary">Save decision</button>
      <a class="btn" href="<?= e(url($path)) ?>">Reload batch</a></div>
  </section>
</form>
<?php endif; ?>
<?php if ($history): ?>
<section class="card">
  <h2>Inspection history</h2>
  <?php foreach ($history as $h): ?>
    <div class="run-line"><div><a href="<?= e(url('/quality/'.$h['id'])) ?>"><?= e($h['report_number']) ?></a>
      <small><?= e(fmt_dt($h['inspected_at']).' · '.$h['inspector_name']) ?></small></div>
      <span><?= e(trim_zeros(fmt_num($h['batch_output_qty'],3))) ?> m</span><?= qc_badge($h['status']) ?>
    </div>
  <?php endforeach; ?>
</section>
<?php endif; ?>
