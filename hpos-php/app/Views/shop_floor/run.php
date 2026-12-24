<?php
$id = $job['job_card_id'];
$runPath = "/job-cards/$id/run";
$stockPath = "/machine-stock/jobs/$id";
$back = $store ? $stockPath : $runPath;
$scheduled = !empty($job['line_id']);
$active = $job['status']==='ACTIVE';
$complete = $job['status']==='COMPLETED';
$left = round((float)$job['good_qty'] - (float)$job['boxed'] - (float)$job['retained'],3);
$remaining = max(0,round((float)$job['planned_qty'] - (float)$job['produced_qty'],3));
$number = static fn($v) => trim_zeros(fmt_num($v,3));
$canMove = can('Stock','create');
$canLog = !$store && can('Production','create');
$decimal = ['type'=>'number','step'=>'0.001','min'=>'0.001','required'=>true];
$csrf = App\Core\Csrf::field();
?>
<div class="page-head">
  <h1><?= $store ? 'Issue material' : 'Production run' ?></h1>
  <div class="head-actions">
    <?php if ($job['sales_order_id'] && can('SalesOrders')): ?><a class="btn" href="<?= e(url('/orders/'.$job['sales_order_id'])) ?>"><?= e($job['order_number']) ?></a><?php endif; ?>
    <?php if ($store && can('Production')): ?><a class="btn" href="<?= e(url($runPath)) ?>">Production run</a><?php endif; ?>
    <a class="btn" href="<?= e(url($store ? '/machine-stock' : '/shop-floor')) ?>"><?= $store ? 'Machine stock' : 'Shop floor' ?></a>
  </div>
</div>
<section class="card run-summary">
  <div class="journey-head">
    <div><small><?= e($job['work_order_number'].' · '.$job['fg_code']) ?></small>
      <h2><?= e($job['workstation_code'].' · '.$job['fg_name']) ?></h2></div>
    <?= status_pill($job['status']) ?>
  </div>
  <p class="muted"><?= e($job['operator_name'] ?: 'Operator unassigned') ?> · <?= e($job['die_code'] ?: 'No die assigned') ?> · <?= e($job['fg_batch_number'] ?: 'Batch created on first output') ?>
    <?php if ($job['planned_start']): ?> · <?= e($job['planned_start'].' – '.$job['planned_end']) ?><?php endif; ?></p>
  <progress class="meter" value="<?= e($job['produced_qty']) ?>" max="<?= e($job['planned_qty']) ?>" aria-label="Work order production"></progress>
  <dl class="run-metrics">
    <div><dt>Work order</dt><dd><?= $number($job['produced_qty']).' / '.$number($job['planned_qty']) ?> m</dd></div>
    <div><dt>Run output</dt><dd><?= $number($job['good_qty']) ?> m</dd></div>
    <div><dt>Scrap</dt><dd><?= $number($job['scrap_qty']) ?> kg</dd></div>
    <?php if (!$store): ?>
      <div><dt>Cartons</dt><dd data-carton-count="<?= (int)$job['cartons'] ?>" data-weight="<?= e($job['weight_kg']) ?>"><?= (int)$job['cartons'] ?> · <?= $number($job['weight_kg']) ?> kg</dd></div>
      <?php if (!$job['cartons_locked']): ?><div><dt>Unboxed</dt><dd data-unboxed><?= $number($left) ?> m</dd></div><?php endif; ?>
    <?php endif; ?>
  </dl>
  <?php if (!$store): ?>
    <div class="form-actions">
      <?php if ($scheduled): ?><a class="btn" href="#materials">Materials<?= $job['missing'] ? ' · '.(int)$job['missing'].' to issue' : '' ?></a><?php endif; ?>
      <a class="btn" href="<?= e(url("/job-cards/$id/checklist")) ?>">Checklist <?= (int)$job['steps'] ?>/8</a>
      <a class="btn" href="#cartons">Cartons</a>
      <?php if ($job['sales_order_id'] && can('Dispatch')): ?><a class="btn" href="<?= e(url('/packing/'.$job['sales_order_id'])) ?>">Dispatch readiness</a><?php endif; ?>
      <?php if (!$scheduled && can('Stock')): ?><a class="btn" href="<?= e(url('/machine-stock?machine='.$job['workstation_id'].'#general-issue')) ?>">Machine stock</a><?php endif; ?>
      <?php if (can('Production','update') && !$complete && (!$active || !$scheduled || !$remaining)): ?>
        <form method="post" action="<?= e(url("/job-cards/$id/status")) ?>" data-confirm="<?= $active ? 'Complete this production run?' : 'Start this job on the displayed machine?' ?>">
          <?= $csrf ?><input type="hidden" name="back" value="<?= e($back) ?>">
          <input type="hidden" name="status" value="<?= $active ? 'COMPLETED' : 'ACTIVE' ?>">
          <button class="btn btn-primary"><?= $active ? 'Complete run' : 'Start job' ?></button>
        </form>
      <?php endif; ?>
      <?php if ($job['batch_id'] && can('QC','create')): ?><a class="btn" href="<?= e(url('/quality/new?batch='.rawurlencode($job['fg_batch_number']))) ?>">Inspect batch</a><?php endif; ?>
    </div>
    <?php if ($active && !$remaining && $left>0): ?>
      <p role="alert" data-unboxed-warning><a href="#cartons">Box or store the unboxed metres</a> before completing this run.</p>
    <?php endif; ?>
    <?php if (!$complete && !can('Production','update')): ?>
      <p class="muted"><?= $active ? 'A production supervisor can complete the run.' : 'A production supervisor starts the machine after setup.' ?></p>
    <?php endif; ?>
    <?php if ($scheduled && !$complete && (int)$job['steps']<8): ?>
      <p class="muted"><?= $active ? 'Finish the trial and first quality checks before logging good metres.' : 'Issue each ingredient and complete the first five setup checks before starting.' ?></p>
    <?php endif; ?>
  <?php endif; ?>
</section>

<?php if ($active && $canLog): ?>
<section class="card">
  <div class="journey-head"><h2>Record production</h2><span class="muted"><?= $number($remaining) ?> m remaining on work order</span></div>
  <?php if ($job['workstation_status']==='MAINTENANCE'): ?>
    <p>Resolve the machine stop on the shop floor before logging output.</p>
  <?php else: ?>
    <div class="run-output">
    <?php foreach (['METERS'=>['Good metres','Record metres','good_qty'],'SCRAP'=>['Scrap in kg','Record scrap','scrap_qty']] as $type=>[$label,$button,$key]): ?>
      <form class="run-form" method="post" action="<?= e(url("/job-cards/$id/output")) ?>">
        <?= $csrf ?>
        <input type="hidden" name="previous" value="<?= e($job[$key]) ?>">
        <input type="hidden" name="type" value="<?= $type ?>">
        <label><?= $label ?><input type="number" name="amount" step="0.001" min="0.001" inputmode="decimal" required<?= $scheduled && $type==='METERS' ? ' max="'.e($remaining).'"' : '' ?>></label>
        <button class="btn <?= $type==='METERS' ? 'btn-primary' : '' ?>"<?= $type==='METERS' && $scheduled && (!$remaining || $job['steps']<8) ? ' disabled' : '' ?>><?= $button ?></button>
      </form>
    <?php endforeach; ?>
    </div>
    <p class="muted"><?= $scheduled ? 'Good metres consume issued lots in issue order. Scrap is tracked separately.' : 'This earlier job uses the original machine and store balances. Lot assignments are unavailable.' ?></p>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($scheduled): ?>
<h2 id="materials">Job materials</h2>
<?php if ($canMove && !$complete && $issuePlan): ?>
<section class="card">
  <h3>Issue remaining materials</h3>
  <p>Check the lots going to <?= e($job['workstation_code']) ?>. To change a lot or issue less, use the individual forms below.</p>
  <ul>
    <?php foreach ($issuePlan as $line): ?>
      <li><?= e($line['code'].' · '.$line['lot'].' · '.$number($line['qty']).' '.$line['unit']) ?></li>
    <?php endforeach; ?>
  </ul>
  <form method="post" action="<?= e(url($stockPath)) ?>" data-confirm="Confirm these lots and quantities were issued to the machine?">
    <?= $csrf ?><input type="hidden" name="back" value="<?= e($back) ?>">
    <input type="hidden" name="kind" value="ISSUE_ALL">
    <input type="hidden" name="plan" value="<?= e(json_encode($issuePlan, JSON_THROW_ON_ERROR)) ?>">
    <button class="btn btn-primary">Issue all to <?= e($job['workstation_code']) ?></button>
  </form>
</section>
<?php endif; ?>
<?php foreach ($needs as $n):
    $item = $n['item_id'];
    $unit = e($n['uom']);
    $options = [];
    foreach ($lots[$item] ?? [] as $l) {
        $options[$l['batch_id'] ?? 'unbatched'] = $l['batch_number'].' · '.$number(min($l['remaining'],$n['in_store'])).' '.$n['uom'];
    }
    $fields = $csrf . '<input type="hidden" name="back" value="'.e($back).'"><input type="hidden" name="item" value="'.e($item).'"><input type="hidden" name="revision" value="'.(int)$n['moves'].'">';
?>
<section class="card">
  <div class="journey-head"><h3><?= e($n['code'].' · '.$n['name']) ?></h3>
    <?= $n['to_issue']>0 ? pill($number($n['to_issue']).' '.$n['uom'].' to issue','warn') : pill('Covered','ok') ?></div>
  <dl class="run-metrics">
    <?php foreach (['target'=>'Required','in_store'=>'In store','held'=>'At machine','used_qty'=>'Consumed'] as $key=>$label): ?>
      <div><dt><?= $label ?></dt><dd><?= $number($n[$key]) ?> <?= $unit ?></dd></div>
    <?php endforeach; ?>
  </dl>
  <?php if ($n['prior_requirement']>$n['used_qty']): ?>
    <p class="muted">Earlier output has no recorded lot breakdown. The issue balance covers only remaining metres.</p>
  <?php endif; ?>
  <?php if ($canMove && !$complete && $n['to_issue']>0): ?>
    <?php if ($options && $n['in_store']>0):
        $max = min($n['in_store'],$n['to_issue']);
        $first = min($max,$lots[$item][0]['remaining']); ?>
      <form method="post" action="<?= e(url($stockPath)) ?>" class="run-form" data-confirm="Confirm this lot and quantity were issued to the machine?">
        <?= $fields ?><input type="hidden" name="kind" value="ISSUE">
        <label>Store lot<select name="batch" required><?php foreach ($options as $key=>$label): ?><option value="<?= e($key) ?>"><?= e($label) ?></option><?php endforeach; ?></select></label>
        <label>Issue (<?= $unit ?>)<input name="qty" type="number" required min="0.001" step="0.001" max="<?= e($max) ?>" value="<?= e(trim_zeros($first)) ?>"></label>
        <button class="btn btn-primary">Issue to <?= e($job['workstation_code']) ?></button>
      </form>
    <?php else: ?><p class="muted">No store balance available. Check receipts and material already held at machines.</p><?php endif; ?>
  <?php endif; ?>
  <?php foreach ($held[$item] ?? [] as $h): ?>
    <div class="journey-head">
      <span><?= e($h['batch_number'] ?: 'Unbatched stock') ?> · <?= $number($h['held']) ?> <?= $unit ?> at machine</span>
      <?php if ($canMove): ?>
        <form method="post" action="<?= e(url($stockPath)) ?>" class="run-form" data-confirm="Return this unused material to Stores?">
          <?= $fields ?><input type="hidden" name="kind" value="RETURN"><input type="hidden" name="batch" value="<?= e($h['batch_id'] ?? 'unbatched') ?>">
          <label>Return (<?= $unit ?>)<input name="qty" type="number" required min="0.001" step="0.001" max="<?= e($h['held']) ?>"></label>
          <button class="btn">Return to store</button>
        </form>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
</section>
<?php endforeach; endif; ?>

<?php if (!$store): ?>
<section class="card" id="cartons">
  <div class="journey-head"><h2>Production cartons</h2><strong data-boxed="<?= e($job['boxed']) ?>"><?= $number($job['boxed']) ?> m boxed</strong></div>
  <?php foreach ($retained as $lot): ?>
    <div class="run-line">
      <strong><?= e(ucfirst(strtolower($lot['kind'])).' · '.$number($lot['metres']).' m') ?></strong>
      <span><?= e($lot['location'].' · '.fmt_dt($lot['stored_at'])) ?></span>
      <?php if (!$job['cartons_locked'] && can('Production','update')): ?>
        <form method="post" action="<?= e(url("/job-cards/$id/retained")) ?>">
          <?= $csrf ?><input type="hidden" name="revision" value="<?= (int)$job['revision'] ?>">
          <button class="btn" name="release" value="<?= (int)$lot['id'] ?>">Return for boxing</button>
        </form>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
  <?php if ($job['cartons_locked']): ?>
    <p>This batch is closed for production carton changes. See the order for dispatch records.</p>
  <?php elseif (!$job['batch_id'] || (float)$job['good_qty']===0.0): ?>
    <p>Record good metres to create the batch and add cartons.</p>
  <?php elseif ($canLog && $left>0): ?>
    <?php
      $cap = (float)($job['max_m'] ?? 900);
      $standard = (float)($job['max_m'] ?? $previousBox['metres'] ?? 0);
      $weight = $job['standard_kg'] ?? $previousBox['weight_kg'] ?? '';
      $length = $standard && $standard<=$cap ? trim_zeros(min($left,$standard)) : '';
      $next = '';
      if (preg_match('/^(.*?)([0-9]{1,12})$/D', $previousBox['printed_ref'] ?? '', $match) && !preg_match('/[0-9]$/D',$match[1])) {
          $next = $match[1].str_pad((string)((int)$match[2]+1),strlen($match[2]),'0',STR_PAD_LEFT);
          if (mb_strlen($next)>60) $next='';
      }
    ?>
    <?php if (!$job['uses_packaging']): ?>
      <p class="alert alert-warn">No packaging assigned. Boxes will not be deducted.
        <?php if (can('Items','update')): ?><a href="<?= e(url('/items/'.$job['fg_item_id'].'#packaging')) ?>">Set up packaging</a><?php endif; ?>
      </p>
    <?php endif; ?>
    <p class="hint">HPOS assigns the serial. Confirm or correct the suggested values against the carton. Maximum <?= $number($cap) ?> m.</p>
    <form method="post" class="run-form" action="<?= e(url("/job-cards/$id/cartons")) ?>"
          data-add-carton data-cap="<?= e($cap) ?>" data-length="<?= e($standard) ?>" data-kg="<?= e($weight) ?>">
      <?= $csrf ?><input type="hidden" name="revision" value="<?= (int)$job['revision'] ?>">
      <div><?= field('printed','Printed serial (optional)',$next,['maxlength'=>60]) ?></div>
      <div><?= field('metres','Length (m)',$length,$decimal+['max'=>min($left,$cap)]) ?></div>
      <div><?= field('weight','Weight (kg)',$length==$standard ? trim_zeros($weight) : '',$decimal+['max'=>'999999999.999']) ?></div>
      <button class="btn btn-primary">Add carton</button>
    </form>
    <p role="status" aria-live="polite" data-carton-message></p>
    <a data-refresh-cartons hidden href="<?= e(url($runPath.'?page=1#cartons')) ?>">View all cartons and corrections</a>
    <script src="<?= e(asset('js/cartons.js')) ?>" defer></script>
  <?php elseif ($left<=0): ?><p>All recorded metres are boxed or stored.</p><?php endif; ?>
  <?php if (!$job['cartons_locked'] && $left>0 && can('Production','update')): ?>
    <details data-retain>
      <summary>Store surplus or a remnant</summary>
      <p class="hint">Keep these metres in the original batch until they return for boxing. This does not add stock.</p>
      <form class="run-form" method="post" action="<?= e(url("/job-cards/$id/retained")) ?>">
        <?= $csrf ?><input type="hidden" name="revision" value="<?= (int)$job['revision'] ?>">
        <label>Type<select name="kind"><option value="REMNANT">Remnant</option><option value="SURPLUS">Surplus</option></select></label>
        <div><?= field('stored_m','Metres to store',trim_zeros($left),$decimal+['max'=>$left]) ?></div>
        <div><?= field('location','Storage location','',['required'=>true,'maxlength'=>150]) ?></div>
        <button class="btn">Record storage</button>
      </form>
    </details>
  <?php endif; ?>
  <?php if ($serial): ?><a class="btn" href="<?= e(url($runPath.'#cartons')) ?>">All cartons on this run</a><?php endif; ?>
  <div data-carton-history>
  <?= register_pages($runPath,$page,$boxes,'#cartons') ?>
  <?php foreach (array_slice($boxes,0,100) as $b): ?>
    <div class="run-line" id="<?= e($b['serial']) ?>">
      <div><strong><?= e($b['serial']) ?></strong><?= $b['printed_ref'] ? ' · '.e($b['printed_ref']) : '' ?>
        <small><?= e(fmt_dt($b['created_at']).' · '.$b['name']) ?></small></div>
      <div><?= $number($b['metres']) ?> m · <?= $number($b['weight_kg']) ?> kg</div>
      <?php if ($b['void_at']): ?><span><?= pill('Voided','warn') ?> <?= e($b['void_reason'].' · '.$b['void_name']) ?></span>
      <?php elseif (!$job['cartons_locked'] && $canLog && can('Production','update')): ?>
        <details><summary>Correct carton</summary>
          <form method="post" action="<?= e(url("/job-cards/$id/cartons")) ?>" data-confirm="Void this carton and return its length to the unboxed balance?">
            <?= $csrf ?><input type="hidden" name="revision" value="<?= (int)$job['revision'] ?>">
            <input type="hidden" name="void_serial" value="<?= e($b['serial']) ?>">
            <label>Correction reason<input name="reason" required maxlength="200"></label>
            <button class="btn btn-danger">Void carton</button>
          </form>
        </details>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<?php if ($entries): ?>
<details class="card">
  <summary>Production log</summary>
  <?php foreach ($entries as $r): ?>
    <div class="run-line"><span><?= e(fmt_dt($r['logged_at'])) ?></span>
    <b><?= $number($r['amount']).($r['kind']==='METERS' ? ' m good' : ' kg scrap') ?></b><span><?= e($r['name']) ?></span></div>
  <?php endforeach; ?>
</details>
<?php endif; ?>
<?php if ($moves): ?>
<details class="card">
  <summary>Material movements</summary>
  <?php foreach ($moves as $m): ?>
    <div class="run-line">
      <div><?= e($m['code'].' · '.($m['batch_number'] ?: 'Unbatched stock')) ?><small><?= e(fmt_dt($m['created_at']).' · '.$m['by_name']) ?></small></div>
      <strong><?= e(ucfirst(strtolower($m['kind'])).' · '.$number($m['qty']).' '.$m['uom']) ?></strong>
    </div>
  <?php endforeach; ?>
</details>
<?php endif; ?>
