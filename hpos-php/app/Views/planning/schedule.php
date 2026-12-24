<?php
$machineOptions = [];
$dieOptions = [];
$machineCodes = array_column($machines,'code','id');
foreach ($machines as $w) {
    if (!$w['stopped'] && $w['status'] !== 'MAINTENANCE') $machineOptions[$w['id']] = $w['code'] . ' · ' . $w['name'];
}
foreach ($dies as $die) $dieOptions[$die['id']] = $die['code'] . ' · ' . $die['name'] . ($die['service_due'] ? ' · Service due' : '');
$finish = $values ? max(array_column($values,'end')) : null;
$editable = can('WorkOrders','create') && ($plan['status']==='PO_APPROVED' || can('WorkOrders','update'));
?>
<div class="page-head"><h1>Production plan</h1>
  <div class="head-actions"><a class="btn" href="<?= e(url('/planning')) ?>">Planning board</a>
    <a class="btn" href="<?= e(url("/orders/$id")) ?>">View order</a></div>
</div>
<section class="card">
  <div class="journey-head">
    <div><small><?= e($plan['order_number']) ?> · <?= e($plan['customer_name']) ?></small>
    <h2>Delivery by <?= e(fmt_date($plan['due'])) ?></h2></div>
    <?= $finish && $finish>$plan['due'] ? pill('Late finish','fail') : '' ?>
    <a href="#coverage"><?= (int)$plan['short_count'] ?> materials short ↓</a>
  </div>
  <p class="muted">Suggested slots use <?= e(fmt_num($plan['speed'],0)) ?> m per machine per working day. Sundays and holidays are excluded. Check product compatibility and select a die if required.</p>
  <?php if ($holidays): ?><details><summary>Factory holidays</summary>
    <?php foreach ($holidays as $date=>$reason): ?><p><?= e(fmt_date($date).' · '.$reason) ?></p><?php endforeach; ?>
  </details><?php endif; ?>
  <?php if ($plan['changed']): ?><p class="alert alert-error">The recipe changed. Check quantities and save the plan again.</p><?php endif; ?>
  <?php if (!empty($error)): ?><p class="alert alert-error" role="alert"><?= e($error) ?></p><?php endif; ?>
  <form method="post" action="<?= e(url("/planning/orders/$id")) ?>">
    <?= App\Core\Csrf::field() ?>
    <input type="hidden" name="version" value="<?= (int)$plan['plan_version'] ?>">
    <input type="hidden" name="revision" value="<?= (int)$plan['revision'] ?>">
    <div class="journey-head">
      <div><?= select_field('priority','Production priority',$priority,['Normal'=>'Normal','Urgent'=>'Urgent']) ?></div>
      <?php if ($plan['finish']): ?><a href="<?= e(url("/planning/orders/$id?suggest=1")) ?>">Suggest new slots</a><?php endif; ?>
    </div>
    <?php foreach ($lines as $n=>$line): $key=$line['id']; $v=$values[$key] ?? []; ?>
      <div class="slot-product">
        <b><?= $n+1 ?>. <?= e($line['code']) ?> · <?= e($line['name']) ?></b>
        <span class="po-number"><?= e(trim_zeros(fmt_num($line['qty'],3)) . ' ' . $line['uom']) ?></span>
        <?php if ($line['missing']): ?><?= pill('Missing recipe','fail') ?><?php endif; ?>
        <?php if (!$v || !isset($machineOptions[$v['machine']])): ?><p class="alert alert-error">No available machine selected. Review the machine load below.</p><?php endif; ?>
      </div>
      <div class="slot-fields">
        <div><?= select_field("machine[$key]",'Machine',$v['machine'] ?? '',$machineOptions,['blank'=>'Choose machine','required'=>true]) ?></div>
        <div><?= select_field("die[$key]",'Die',$v['die'] ?? '',$dieOptions,['blank'=>'No die']) ?></div>
        <div><?= field("start[$key]",'Start',$v['start'] ?? '',['type'=>'date','min'=>date('Y-m-d'),'required'=>true]) ?></div>
        <div><?= field("end[$key]",'Expected finish',$v['end'] ?? '',['type'=>'date','min'=>date('Y-m-d'),'required'=>true]) ?></div>
      </div>
    <?php endforeach; ?>
    <?php if ($editable): ?>
      <div class="form-actions">
        <?php $canRelease = can('SalesOrders','update') && !$plan['missing'] && !$plan['short_count'] && count($values)===count($lines); ?>
        <button class="btn <?= $canRelease ? '' : 'btn-primary' ?>">Save plan and check materials</button>
        <?php if ($canRelease): ?><button class="btn btn-primary" name="next" value="release">Save plan and release to production</button><?php endif; ?>
        <span class="muted">Saving holds machine dates. Stock is reserved at release.</span></div>
    <?php endif; ?>
  </form>
</section>
<h2 id="coverage">Material availability</h2>
<p class="muted">Unreserved stock is shared across approved POs. Earlier plans use it first, ordered by priority and delivery. Incoming and draft quantities reduce what to buy.</p>
<?php if ($plan['missing']): ?><p class="alert alert-error">Materials exclude products without a recipe. Complete the missing recipes before release.</p><?php endif; ?>
<?php if ($materials): ?>
<div class="card flush"><table class="table">
  <thead><tr><th>Material</th><th class="num">Needed</th><th class="num">Unreserved</th><th class="num">Earlier plans</th><th class="num">Short now</th><th class="num">Incoming</th><th class="num">Draft POs</th><th class="num">To buy</th></tr></thead>
  <tbody><?php foreach ($materials as $m): ?>
    <tr><td><?= e($m['rm_code']) ?> · <?= e($m['rm_name']) ?><br><small><?= e($m['rm_uom']) ?></small></td>
      <?php foreach (['required_qty','available_stock','ahead','short_qty','incoming_qty','draft_qty','buy_qty'] as $col): ?>
        <td class="num<?= in_array($col,['short_qty','buy_qty'],true) && (float)$m[$col]>0 ? ' out' : '' ?>"><?= e(trim_zeros(fmt_num($m[$col],3))) ?></td>
      <?php endforeach; ?>
    </tr>
  <?php endforeach; ?></tbody>
</table></div>
<?php endif; ?>
<?php foreach ($purchases as $purchase): ?>
  <p><a href="<?= e(url('/purchase-orders/' . $purchase['id'])) ?>"><?= e($purchase['po_number']) ?></a> <?= status_pill($purchase['status']) ?></p>
<?php endforeach; ?>
<h2>Machine load</h2>
<div class="card">
  <?php foreach ($machines as $w): ?>
    <div class="machine-load"><strong><?= e($w['code']) ?></strong>
      <?= status_pill($w['stopped'] ? 'STOPPED' : $w['status']) ?>
      <?php if ($w['unplanned']): ?><span><?= (int)$w['unplanned'] ?> queued without dates</span><?php endif; ?>
      <?php foreach ($busy as $b): if ($b['machine_id'] !== $w['id']) continue; ?>
        <span><?= e($b['ref']) ?> · <?= $b['end_day']==='9999-12-31' ? 'Running without a finish date' : e($b['start_day'].' – '.$b['end_day']) ?>
        <?= $b['die_id'] ? e(' · '.($dieOptions[$b['die_id']] ?? 'Die assigned')) : '' ?></span>
      <?php endforeach; ?>
    </div>
  <?php endforeach; ?>
  <?php if (!$machines): ?>Add a workstation to start scheduling.<?php endif; ?>
</div>
