<?php
$id=$order['id'];
$path='/packing/'.$id;
$num=static fn($v)=>trim_zeros(fmt_num($v,3));
$sum=static fn($key)=>array_sum(array_column($lines,$key));
$editable=can('Dispatch','create') && !$order['draft_id'] && in_array($order['status'],['APPROVED','CONFIRMED','IN_PRODUCTION','READY_TO_DISPATCH','DISPATCH_PREP'],true);
$unchecked=array_sum(array_column($batches,'unchecked_m'));
$short=$unchecked>0 || (bool)array_filter($lines,static fn($l)=>(float)$l['remaining_m']>0);
$left=round($unchecked+$sum('loose_m')+$sum('kept_m'),3);
$csrf=App\Core\Csrf::field();
?>
<div class="page-head">
  <h1>Pack <?= e($order['order_number']) ?></h1>
  <div class="head-actions">
    <?php if (can('SalesOrders')): ?><a class="btn" href="<?= e(url('/orders/'.$id)) ?>">Sales order</a><?php endif; ?>
    <a class="btn" href="<?= e(url('/packing')) ?>">All orders</a>
  </div>
</div>
<?php if (!empty($error)): ?><div class="alert alert-error" role="alert"><?= e($error) ?></div><?php endif; ?>
<section class="card">
  <div class="journey-head">
    <h2><?= e($order['customer_name']) ?></h2>
    <span>Delivery <?= e(fmt_date($order['delivery_date'])) ?></span>
  </div>
  <dl class="run-metrics">
    <div><dt>Made / ordered</dt><dd><?= $num($sum('made_m')) ?> / <?= $num($sum('ordered_m')) ?> m</dd></div>
    <div><dt>Exceptions</dt><dd><?= (int)$sum('unchecked') ?></dd></div>
    <div><dt>Ready to dispatch</dt><dd><?= (int)$sum('ready_count') ?> · <?= $num($sum('ready_m')) ?> m</dd></div>
    <div><dt>Shipment weight</dt><dd><?= $num($sum('ready_kg')) ?> kg</dd></div>
    <div><dt>Loose production</dt><dd><?= $num($sum('loose_m')) ?> m</dd></div>
    <div><dt>Set aside</dt><dd><?= $num($sum('kept_m')) ?> m</dd></div>
  </dl>
  <?php foreach ($lines as $l): ?>
    <div class="run-line"><div><strong><?= e($l['name']) ?></strong><small><?= e($l['code']) ?></small></div>
      <span><?= $num($l['ordered_m']) ?> m ordered</span>
      <span><?= $num($l['allocated_m']) ?> m on delivery notes</span>
      <?= pill($num($l['remaining_m']).' m to pack',(float)$l['remaining_m']?'warn':'ok') ?>
    </div>
  <?php endforeach; ?>
</section>
<?php foreach ($notes as $n): ?>
<section class="card">
  <div class="journey-head"><h2><?= e($n['dn_number']) ?> <?= status_pill($n['status']) ?></h2>
    <a class="btn btn-primary" href="<?= e(url('/dispatch/'.$n['id'])) ?>">Open delivery note</a></div>
  <?php if ($n['packer']): ?>
    <p><?= (int)$n['carton_count'] ?> cartons · <?= $num($n['metres']) ?> m · <?= $num($n['weight_kg']) ?> kg · Packed by <?= e($n['packer'].' · '.fmt_dt($n['packed_at'])) ?></p>
    <?php if ($n['split_reason']): ?><p>Split approved by <?= e($n['packer'].' · '.$n['split_reason']) ?></p><?php endif; ?>
    <?php if ((float)$n['leftover_m']): ?>
      <p><strong><?= $num($n['leftover_m']) ?> m retained</strong> · <?= e($n['storage_note']) ?></p>
      <?php foreach (json_decode($n['balances'],true) as $b): ?>
        <p class="hint"><?= e($b['batch']) ?> · <?= $num($b['loose']) ?> m loose · <?= $num($b['kept']) ?> m set aside · <?= $num($b['unchecked'] ?? 0) ?> m unchecked</p>
      <?php endforeach; ?>
    <?php endif; ?>
  <?php endif; ?>
</section>
<?php endforeach; ?>
<section class="card">
  <h2>Production and QC</h2>
  <?php if (!$batches): ?><p class="muted">Waiting for finished output from production.</p><?php endif; ?>
  <?php foreach ($batches as $b): ?>
    <div class="run-line">
      <div><strong><?= e($b['batch_number']) ?></strong><small><?= e($b['name'].' · '.$b['work_order_number']) ?></small></div>
      <span><?= $num($b['quantity']) ?> m produced</span>
      <?= qc_badge($b['verdict']) ?>
      <?php if (can('QC','create')): ?><a class="btn" href="<?= e(url('/quality/new?batch='.rawurlencode($b['batch_number']))) ?>">Review QC</a><?php endif; ?>
    </div>
  <?php endforeach; ?>
  <?php foreach ($jobs as $j): ?>
    <div class="run-line">
      <div><strong><?= e($j['workstation_code']) ?></strong><small><?= e($j['fg_name']) ?></small></div>
      <span><?= $num($j['boxed']) ?> m boxed</span>
      <?php if (!$j['cartons_locked']): ?><span><?= $num($j['good_qty']-$j['boxed']) ?> m unboxed</span><?php endif; ?>
      <?php if (can('Production')): ?><a class="btn" href="<?= e(url('/job-cards/'.$j['job_card_id'].'/run#cartons')) ?>"><?= $j['cartons_locked'] ? 'View production' : 'Record cartons' ?></a><?php endif; ?>
    </div>
  <?php endforeach; ?>
</section>
<div id="check"></div>
<?php if ($editable && $sum('ready_count')): ?>
<section class="card">
  <h2>Confirm shipment</h2>
  <p><?= (int)$sum('ready_count') ?> cartons · <?= $num($sum('ready_m')) ?> m · <?= $num($sum('ready_kg')) ?> kg</p>
  <p>QC-approved cartons are included automatically. Use Ship later in the register for exceptions.</p>
  <?php if (array_filter($batches,static fn($b)=>$b['ready_count'] && $b['verdict']!=='PASS')): ?><p>QC must release all selected batches before packing.</p>
  <?php elseif ($short && !$order['is_owner']): ?><p>The order is short. Only the assigned owner can approve a split shipment.</p>
  <?php else: ?>
    <form method="post" action="<?= e(url($path.'/finish')) ?>" data-confirm="Create a delivery note for these cartons?">
      <?= $csrf ?>
      <?php if ($unchecked>0): ?>
        <label><input type="checkbox" name="partial" value="1" required> Ship only released cartons. Leave <?= (int)$sum('unchecked') ?> unreleased cartons (<?= $num($unchecked) ?> m) in stores.</label>
      <?php endif; ?>
      <?= field('count','Cartons to ship',(int)$sum('ready_count'),['type'=>'number','min'=>1,'max'=>(int)$sum('ready_count'),'required'=>true]) ?>
      <?php if ($left>0): ?><?= field('storage','Storage location for '.$num($left).' m remaining',$input['storage'] ?? '',['maxlength'=>240,'required'=>true]) ?><?php endif; ?>
      <?php if ($short): ?><?= field('split','Owner approval reason for shipping a partial order',$input['split'] ?? '',['maxlength'=>240,'required'=>true]) ?><?php endif; ?>
      <p class="hint">Stock leaves only when the cartons are loaded.</p>
      <button class="btn btn-primary"><?= $short ? 'Approve split and create delivery note' : 'Create delivery note' ?></button>
    </form>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($cartons): ?>
<details id="register" class="card"<?= $page>1 || $sum('unchecked') || $sum('kept_m') ? ' open' : '' ?>>
<summary>Carton register · <?= (int)$sum('boxes') ?> awaiting dispatch</summary>
<?= register_pages($path,$page,$cartons,'#register') ?>
<div class="card flush">
<table class="table">
  <thead><tr><th>Serial / printed</th><th>Batch</th><th class="num">Length (m)</th><th class="num">Weight (kg)</th><th>Check</th><th>Selection</th><th>Dispatch / action</th></tr></thead>
  <tbody>
  <?php foreach (array_slice($cartons,0,100) as $c): ?>
    <tr data-pc="<?= e($c['serial']) ?>" data-printed="<?= e($c['printed_ref']) ?>"
        data-length="<?= e($c['metres']) ?>" data-kg="<?= e($c['weight_kg']) ?>" data-checked="<?= e($c['disposition']) ?>">
      <td><?= e($c['serial']) ?><br><small><?= e($c['printed_ref']) ?></small></td><td><?= e($c['batch_number']) ?></td>
      <td class="num"><?= $num($c['metres']) ?></td><td class="num"><?= $num($c['weight_kg']) ?></td>
      <td><?= $c['label_id'] ? pill($c['scanned']?'Loaded':'Packed','ok') : match($c['effective']){
          'KEEP'=>pill('Set aside','neutral'),'PACK'=>pill('Ready','ok'),default=>pill($c['oversize']?'Oversized':'Awaiting QC','warn')} ?></td>
      <td><?= e($c['checker'] ?: ($c['effective']==='PACK' ? 'Automatic' : '—')) ?><br><small><?= e(fmt_dt($c['checked_at'])) ?></small></td>
      <td><?php if ($c['label_id']): ?><a href="<?= e(url('/dispatch/'.$c['delivery_note_id'])) ?>"><?= e($c['carton_code']) ?></a>
        <?php elseif ($editable && ($c['effective'] || $c['disposition'])): ?>
          <form method="post" action="<?= e(url($path.'/check')) ?>">
            <?= $csrf ?><input type="hidden" name="serial" value="<?= e($c['serial']) ?>">
            <?php if ($c['effective']==='PACK'): ?>
              <button class="btn" name="action" value="DEFER">Ship later</button>
            <?php else: ?>
              <button class="btn" name="action" value="INCLUDE">Ship now</button>
            <?php endif; ?>
          </form>
          <?php if ($c['disposition']): ?><details><summary>Reset selection</summary>
            <form method="post" action="<?= e(url($path.'/check')) ?>">
              <?= $csrf ?><input type="hidden" name="serial" value="<?= e($c['serial']) ?>">
              <input name="reason" aria-label="Correction reason" placeholder="Reason" maxlength="200" required>
              <button class="btn" name="action" value="RESET">Reset to automatic</button>
            </form>
          </details><?php endif; ?>
        <?php elseif ($c['oversize'] && can('Production')): ?><a href="<?= e(url('/job-cards/'.$c['job_id'].'/run#cartons')) ?>">Correct carton</a><?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
</details>
<?php endif; ?>
