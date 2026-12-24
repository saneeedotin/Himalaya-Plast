<?php /** @var list<array> $cards @var list<array> $workstations @var array<string,array> $openStops @var array<string,string> $reasons */
$canLog = can('Production', 'create');
$canUpdate = can('Production', 'update'); ?>
<div class="page-head">
  <h1>Shop floor</h1>
  <div class="head-actions">
    <a class="btn" href="<?= e(url('/production/cartons')) ?>">Production cartons</a>
    <?php if (can('Stock')): ?><a class="btn" href="<?= e(url('/machine-stock')) ?>">Machine stock</a><?php endif; ?>
    <?php if (can('Stock', 'create')): ?><a class="btn" href="<?= e(url('/stock/receive')) ?>">Receive materials</a><?php endif; ?>
    <a class="btn" href="<?= e(url('/handovers')) ?>">Handovers</a>
  </div>
</div>

<?php if ($reworks): ?>
<h2 id="rework">Rework</h2>
<?php foreach ($reworks as $r): ?>
<section class="card">
  <div class="journey-head">
    <div><small><?= e($r['run_number'].' · '.$r['order_number'].' · '.$r['work_order_number']) ?></small>
      <h3><?= e($r['workstation_code'].' · '.$r['fg_name']) ?></h3></div>
    <?= qc_badge($r['state']) ?>
  </div>
  <p><?= e($r['batch_number'].' · '.trim_zeros(fmt_num($r['batch_output_qty'],3)).' m'.($r['carton_serial'] ? ' · '.$r['carton_serial'] : '')) ?></p>
  <p><strong><?= e($r['report_number']) ?></strong> · <?= e($r['rework_notes']) ?></p>
  <?php if ($r['state']==='RECHECK'): ?>
    <p><?= e(trim_zeros($r['corrected_m']).' m corrected · '.$r['correction']) ?>. Awaiting QC.</p>
    <?php if (can('QC','create')): ?><a class="btn btn-primary" href="<?= e(url('/quality/new?batch='.rawurlencode($r['batch_number']))) ?>">Reinspect batch</a><?php endif; ?>
  <?php elseif ($canLog): ?>
    <form method="post" class="run-form" action="<?= e(url('/shop-floor/rework/'.$r['report_id'])) ?>">
      <?= App\Core\Csrf::field() ?>
      <?php if ($r['state']==='OPEN'): ?>
        <button class="btn btn-primary" name="action" value="START">Start rework</button>
      <?php else: ?>
        <label>Metres corrected<input name="metres" type="number" min="0.001" step="0.001" max="<?= e($r['batch_output_qty']) ?>" required></label>
        <label>Work performed<input name="notes" maxlength="500" required></label>
        <button class="btn btn-primary" name="action" value="FINISH">Return to QC</button>
      <?php endif; ?>
    </form>
    <p class="muted">Corrections keep the original stock quantity. The whole batch stays blocked until QC approves it.</p>
  <?php endif; ?>
  <a href="<?= e(url('/job-cards/'.$r['job_card_id'].'/run')) ?>">Original production run</a>
</section>
<?php endforeach; endif; ?>
<div class="floor-grid">
<?php foreach ($cards as $c):
    $planned = (float) $c['planned_qty'];
    $done = (float) $c['produced_qty'];
    $pct = $planned > 0 ? min(100, round(100 * $done / $planned)) : 0; ?>
  <section class="card floor-card">
    <div class="floor-head">
      <h2><?= e($c['workstation_code']) ?> <small><?= e($c['workstation_name']) ?></small></h2>
      <?= status_pill($c['status']) ?>
    </div>
    <p class="floor-job"><a href="<?= e(url('/work-orders/' . $c['work_order_id'])) ?>"><?= e($c['work_order_number']) ?></a> &middot; <?= e($c['fg_name']) ?>
      <?php if ($c['operator_name']): ?><span class="muted"> &middot; <?= e($c['operator_name']) ?></span><?php endif; ?></p>
    <progress class="meter" max="100" value="<?= (int) $pct ?>" aria-label="<?= (int) $pct ?> percent of the work order made"><?= (int) $pct ?>%</progress>
    <p class="floor-numbers"><strong><?= e(fmt_num($done, 0)) ?></strong> of <?= e(fmt_num($planned, 0)) ?> m
      <span class="muted">&middot; this card <?= e(fmt_num($c['good_qty'], 0)) ?> m good, <?= e(fmt_num($c['scrap_qty'], 1)) ?> kg scrap</span></p>

    <?php if (!empty($atMachine[$c['workstation_id']])): ?>
      <p class="floor-material">
        <?php foreach ($atMachine[$c['workstation_id']] as $l): ?>
          <span class="chip<?= $l['status'] === 'LOW' ? ' chip-low' : '' ?>"><?= e($l['item_code']) ?> <?= e(fmt_num($l['on_machine'], 0)) ?> <?= e($l['uom']) ?><?= $l['hours_left'] !== null ? ', about ' . e(trim_zeros($l['hours_left'])) . ' h left' : '' ?><?= $l['status'] === 'LOW' ? ' (low)' : '' ?></span>
        <?php endforeach; ?>
      </p>
    <?php endif; ?>
    <div class="run-line">
      <div><b><?= e($c['order_number'] ?: $c['fg_code']) ?></b>
        <small><?= (int)$c['cartons'] ?> cartons · <?= e(trim_zeros(fmt_num($c['good_qty']-$c['boxed'],3))) ?> m unboxed</small>
        <?php if ($c['line_id'] && $c['missing']): ?><small><?= (int)$c['missing'] ?> materials awaiting issue</small><?php endif; ?>
      </div>
      <a class="btn btn-primary" href="<?= e(url('/job-cards/'.$c['job_card_id'].'/run')) ?>">Production &amp; cartons</a>
    </div>
    <?php if (!$c['line_id'] && $c['status'] === 'QUEUED' && $canUpdate): ?>
      <form method="post" action="<?= e(url('/job-cards/' . $c['job_card_id'] . '/status')) ?>">
        <?= App\Core\Csrf::field() ?><input type="hidden" name="status" value="ACTIVE"><input type="hidden" name="back" value="/shop-floor">
        <button class="btn btn-primary btn-lg btn-block" type="submit">Start this job</button>
      </form>
    <?php endif; ?>

    <?php if (!$c['line_id'] && $canLog && $c['status'] === 'ACTIVE'): ?>
      <div class="preset-row">
        <?php foreach ([100, 500, 1000] as $m): ?>
          <form method="post" action="<?= e(url('/production/log')) ?>">
            <?= App\Core\Csrf::field() ?><input type="hidden" name="job_card_id" value="<?= e($c['job_card_id']) ?>"><input type="hidden" name="type" value="METERS"><input type="hidden" name="amount" value="<?= $m ?>"><input type="hidden" name="back" value="/shop-floor">
            <button class="btn btn-primary btn-lg" type="submit">+<?= fmt_num($m,0) ?> m</button>
          </form>
        <?php endforeach; ?>
      </div>
      <form method="post" action="<?= e(url('/production/log')) ?>" class="log-row">
        <?= App\Core\Csrf::field() ?><input type="hidden" name="job_card_id" value="<?= e($c['job_card_id']) ?>"><input type="hidden" name="type" value="METERS"><input type="hidden" name="back" value="/shop-floor">
        <input name="amount" type="number" step="0.001" min="0" inputmode="decimal" placeholder="Metres" aria-label="Metres made">
        <button class="btn btn-lg" type="submit">Add metres</button>
      </form>
      <form method="post" action="<?= e(url('/production/log')) ?>" class="log-row">
        <?= App\Core\Csrf::field() ?><input type="hidden" name="job_card_id" value="<?= e($c['job_card_id']) ?>"><input type="hidden" name="type" value="SCRAP"><input type="hidden" name="back" value="/shop-floor">
        <input name="amount" type="number" step="0.001" min="0" inputmode="decimal" placeholder="Scrap kg" aria-label="Scrap in kilograms">
        <button class="btn btn-lg" type="submit">Add scrap</button>
      </form>
    <?php endif; ?>

    <div class="form-actions">
      <?php $nDone = $stepsDone[$c['job_card_id']] ?? 0; ?>
      <a class="btn" href="<?= e(url('/job-cards/' . $c['job_card_id'] . '/checklist')) ?>">Checklist <?= $nDone ?>/<?= count(App\Controllers\JobChecklistController::STEPS) ?></a>
      <?php if (!$c['line_id'] && $canUpdate && $c['status'] === 'ACTIVE'): ?>
        <form method="post" action="<?= e(url('/job-cards/' . $c['job_card_id'] . '/status')) ?>" class="inline" data-confirm="Mark this job card complete?">
          <?= App\Core\Csrf::field() ?><input type="hidden" name="status" value="COMPLETED"><input type="hidden" name="back" value="/shop-floor">
          <button class="btn" type="submit">Complete</button>
        </form>
      <?php endif; ?>
    </div>
  </section>
<?php endforeach; ?>
<?php if (!$cards): ?><section class="card"><p class="muted">No job cards are queued or running. Create one from a <a href="<?= e(url('/work-orders')) ?>">work order</a>.</p></section><?php endif; ?>
</div>

<h2>Machines</h2>
<div class="floor-grid">
<?php foreach ($workstations as $w): $stop = $openStops[$w['id']] ?? null; ?>
  <section class="card floor-card">
    <div class="floor-head">
      <h3><?= e($w['code']) ?> <small><?= e($w['name']) ?></small></h3>
      <?= $stop ? pill('Stopped','fail') : pill(ucfirst(strtolower($w['status'])), $w['status'] === 'RUNNING' ? 'ok' : ($w['status'] === 'MAINTENANCE' ? 'fail' : 'neutral')) ?>
    </div>
    <?php if ($stop): ?>
      <p>Stopped since <?= e(fmt_dt($stop['start_time'])) ?>: <?= e($reasons[$stop['reason_code']] ?? $stop['reason_code']) ?></p>
      <?php if ($canUpdate): ?>
        <form method="post" action="<?= e(url('/downtime/' . $stop['id'] . '/end')) ?>">
          <?= App\Core\Csrf::field() ?><input type="hidden" name="back" value="/shop-floor">
          <button class="btn btn-primary btn-lg btn-block" type="submit">Back in service</button>
        </form>
      <?php endif; ?>
    <?php elseif ($canLog): ?>
      <form method="post" action="<?= e(url('/downtime/start')) ?>" class="log-row">
        <?= App\Core\Csrf::field() ?><input type="hidden" name="workstation_id" value="<?= e($w['id']) ?>"><input type="hidden" name="back" value="/shop-floor">
        <select name="reason_code" aria-label="Reason for the stop" required>
          <option value="">Reason for stop...</option>
          <?php foreach ($reasons as $k => $label): ?><option value="<?= e($k) ?>"><?= e($label) ?></option><?php endforeach; ?>
        </select>
        <button class="btn btn-lg" type="submit">Report stop</button>
      </form>
    <?php endif; ?>
  </section>
<?php endforeach; ?>
</div>
