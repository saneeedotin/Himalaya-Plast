<div class="page-head"><h1>Daily QC sheet</h1><a class="btn" href="<?= e(url('/quality/sheets')) ?>">All sheets</a></div>
<section class="card">
  <?php if (!empty($error)): ?><div class="alert alert-error" role="alert"><?= e($error) ?></div><?php endif; ?>
  <form method="post" action="<?= e(url('/quality/sheets')) ?>" data-sheet-form>
    <?= App\Core\Csrf::field() ?>
    <label for="f_job_card_id">Job card</label>
    <select id="f_job_card_id" name="job_card_id" required>
      <option value="">Choose a job with recorded output</option>
      <?php foreach ($jobCards as $j): ?>
        <option value="<?= e($j['job_card_id']) ?>"<?= $row['job_card_id']===$j['job_card_id'] ? ' selected' : '' ?><?= !$j['batch_number'] ? ' disabled' : '' ?>><?= e(implode(' · ',array_filter([$j['order_number'],$j['workstation_code'],$j['item_code'],$j['item_name'],$j['batch_number'] ?: 'No output yet']))) ?></option>
      <?php endforeach; ?>
    </select>
    <?php if (!empty($job['today_sheet'])): ?>
      <a class="btn btn-primary" href="<?= e(url('/quality/sheets/'.$job['today_sheet'])) ?>">Continue today’s sheet</a>
    <?php else: ?>
    <div class="reading-form">
      <div><?= field('first','First serial (R-)',$row['first'],['type'=>'number','min'=>1,'max'=>999999,'required'=>true]) ?></div>
      <div><?= field('metres','Metres per serial',$row['metres'],['type'=>'number','step'=>'0.001','min'=>'0.001','required'=>true]) ?></div>
      <?php foreach (['COLOUR','M_NO','X1','X2','X3'] as $k): if (!$labels[$k]['visible']) continue; $name=strtolower($k); ?>
        <div><?= field($name,$k==='M_NO' ? 'Machine no.' : $labels[$k]['label'],$row[$name] ?? '',['maxlength'=>['COLOUR'=>40,'M_NO'=>20][$k] ?? 80]) ?></div>
      <?php endforeach; ?>
      <div><?= field('supervisor','Supervisor name',$row['supervisor'],['maxlength'=>100,'required'=>true]) ?></div>
    </div>
    <div class="head-actions">
      <button class="btn btn-primary" type="submit">Start sheet</button>
      <span class="hint">MANF is today’s date. DTD stays fixed at the order’s first production date.</span>
    </div>
    <?php endif; ?>
  </form>
</section>
<?php if (empty($job['today_sheet'])):
  $preview=true;
  $s=['mfg_date'=>$job['manufacturing_day'] ?? date('Y-m-d')]+$row+$job;
  $rows=[]; $count=0; ?>
<section class="card">
  <h3>Sheet preview</h3>
  <?php require __DIR__.'/paper.php'; ?>
</section>
<?php endif; ?>
