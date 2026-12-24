<?php /** @var list<array> $days @var list<array> $rows @var list<array> $unplanned @var string $from @var string $prev @var string $next @var string $thisWeek @var string $today */
$canPlan = can('WorkOrders', 'update');
$cls = static fn (array $j): string => $j['status'] === 'COMPLETED' ? 'plan-done' : ($j['late'] ? 'plan-late' : ($j['status'] === 'ACTIVE' ? 'plan-active' : 'plan-queued')); ?>
<div class="page-head">
  <h1>Planning board</h1>
  <div class="head-actions">
    <a class="btn" href="<?= e(url('/planning?from=' . $prev)) ?>" aria-label="Previous week">&larr; Week</a>
    <a class="btn<?= $from === $thisWeek ? ' btn-quiet' : '' ?>" href="<?= e(url('/planning')) ?>">This week</a>
    <a class="btn" href="<?= e(url('/planning?from=' . $next)) ?>" aria-label="Next week">Week &rarr;</a>
    <a class="btn" href="<?= e(url('/work-orders')) ?>">Work orders</a>
  </div>
</div>
<?php if (can('SalesOrders','read')): ?>
<div class="journey-head"><h2>Orders awaiting release</h2><span class="po-number"><?= count($queue) ?></span>
  <a href="<?= e(url('/orders')) ?>">Sales orders →</a></div>
<section class="card flush planning-queue">
  <?php foreach ($queue as $q):
    $path = '/planning/orders/' . $q['id'];
    $late = ($q['finish'] ?: date('Y-m-d')) > $q['due'];
    $material = match (true) {
      (bool)$q['missing']=>'Missing recipe', (bool)$q['changed']=>'Recipe changed',
      (bool)$q['buy_count']=>$q['buy_count'] . ' to buy', (bool)$q['short_count']=>'Awaiting supply',
      default=>'Covered from stock',
    };
  ?>
    <div class="queue-order">
      <div><a href="<?= e(url('/orders/' . $q['id'])) ?>"><?= e($q['order_number']) ?></a>
        <small><?= e($q['customer_name']) ?></small></div>
      <div><b><?= e(trim_zeros(fmt_num($q['qty'],3))) ?> m</b><small><?= e($q['priority'] ?? 'Set priority') ?></small></div>
      <div>Due <?= e($q['due']) ?><small><?= $q['finish'] ? 'Finish ' . e($q['finish']) : 'No slot yet' ?> <?= $late ? pill('Late','fail') : '' ?></small></div>
      <div><?= pill($material,$q['missing'] || $q['changed'] || $q['short_count'] ? 'warn' : 'ok') ?></div>
      <div class="row-actions">
        <a class="btn" href="<?= e(url('/orders/' . $q['id'])) ?>">View</a>
        <a class="btn btn-primary" href="<?= e(url($path)) ?>"><?= can('WorkOrders','create') ? ($q['finish'] ? 'Edit plan' : 'Plan order') : 'Check stock' ?></a>
      </div>
    </div>
  <?php endforeach; ?>
  <?php if (!$queue): ?><p class="po-task muted">No orders waiting. Approved POs appear here automatically.</p><?php endif; ?>
</section>
<?php endif; ?>
<h2>Machine schedule</h2>
<details class="card">
  <summary>Factory calendar · Sundays closed · <?= count($holidays) ?> holidays</summary>
  <p class="muted">Reservations pause on closed dates. Recheck existing plans after changing the calendar.</p>
  <?php foreach ($holidays as $date=>$reason): ?>
    <div class="run-line">
      <span><?= e(fmt_date($date).' · '.$reason) ?></span>
      <?php if ($canEditCalendar && $date>=$today): ?>
        <form method="post" action="<?= e(url('/planning/calendar')) ?>">
          <?= App\Core\Csrf::field() ?><input type="hidden" name="day" value="<?= e($date) ?>">
          <button type="submit" class="btn" name="remove" value="1">Remove holiday</button>
        </form>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
  <?php if ($canEditCalendar): ?>
    <form class="inline-form" method="post" action="<?= e(url('/planning/calendar')) ?>">
      <?= App\Core\Csrf::field() ?>
      <div><?= field('day','Closed date','',['type'=>'date','required'=>true,'min'=>$today]) ?></div>
      <div><?= field('reason','Holiday name','',['maxlength'=>100,'required'=>true]) ?></div>
      <button class="btn">Save holiday</button>
    </form>
  <?php endif; ?>
</details>
<p class="plan-legend"><span class="plan-key plan-proposed">Proposed</span> <span class="plan-key plan-queued">Planned</span> <span class="plan-key plan-active">Running</span> <span class="plan-key plan-done">Done</span> <span class="plan-key plan-late">Late</span> <span class="muted">Two weeks from <?= e(date('j M', strtotime($from))) ?>. Click a bar to change its dates or machine.</span></p>
<div class="card flush">
<table class="table plan-board">
  <thead>
    <tr><th class="plan-ws">Machine</th>
    <?php foreach ($days as $d): ?><th class="plan-day<?= $d['closed'] ? ' plan-weekend' : '' ?><?= $d['today'] ? ' plan-today' : '' ?>"><?= e($d['dow']) ?><br><?= e($d['day']) ?><?php if ($d['closed']): ?><br><small title="<?= e($d['closed']) ?>">Off</small><?php endif; ?></th><?php endforeach; ?>
    </tr>
  </thead>
  <?php foreach ($rows as $r): $ws = $r['ws']; ?>
  <tbody class="plan-machine">
    <?php foreach ($r['lanes'] as $li => $cells): ?>
    <tr>
      <?php if ($li === 0): ?><th scope="row" class="plan-ws" rowspan="<?= count($r['lanes']) ?>"><?= e($ws['code']) ?> <span class="muted"><?= e($ws['name']) ?></span><?= in_array($ws['status'],['STOPPED','MAINTENANCE'],true) ? '<br>' . pill(ucfirst(strtolower($ws['status'])), 'warn') : '' ?></th><?php endif; ?>
      <?php foreach ($cells as $c): ?>
        <?php if ($c[0] === 'gap'): ?>
          <td colspan="<?= (int) $c[1] ?>" class="plan-gap"></td>
        <?php else: $j = $c[2]; ?>
          <td colspan="<?= (int) $c[1] ?>" class="plan-bar <?= isset($j['proposal_id']) ? 'plan-proposed' : e($cls($j)) ?><?= $c[3] ? ' plan-cut-l' : '' ?><?= $c[4] ? ' plan-cut-r' : '' ?>">
            <a href="<?= e(url(isset($j['proposal_id']) ? '/planning/orders/' . $j['proposal_id'] : '/job-cards/' . $j['job_card_id'] . '/plan')) ?>" title="<?= e($j['work_order_number'] . ' · ' . $j['fg_name'] . ' · ' . fmt_num($j['planned_qty'], 0) . ' m · ' . substr((string) $j['planned_start'], 0, 10) . ' to ' . substr((string) $j['planned_end'], 0, 10)) ?>">
              <?= e($j['work_order_number']) ?> <span class="plan-sub"><?= e($j['fg_code']) ?> · <?= e(fmt_num($j['planned_qty'], 0)) ?> m</span>
            </a>
          </td>
        <?php endif; ?>
      <?php endforeach; ?>
    </tr>
    <?php endforeach; ?>
  </tbody>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tbody><tr><td colspan="15" class="muted">No machines yet. Add them under Workstations.</td></tr></tbody><?php endif; ?>
</table>
</div>

<h2>Not planned yet</h2>
<div class="card flush">
<table class="table">
  <thead><tr><th>Work order</th><th>Product</th><th>Machine</th><th class="num">Metres</th><th>Needed by</th><th>Status</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($unplanned as $u): ?>
    <tr>
      <td><a href="<?= e(url('/work-orders/' . ($u['work_order_id'] ?? ''))) ?>"><?= e($u['work_order_number']) ?></a></td>
      <td><?= e($u['fg_code']) ?> <span class="muted"><?= e($u['fg_name']) ?></span></td>
      <td><?= e($u['workstation_code']) ?></td>
      <td class="num"><?= e(fmt_num($u['planned_qty'], 0)) ?></td>
      <td><?= e($u['delivery_date'] ? fmt_date($u['delivery_date']) : '-') ?></td>
      <td><?= status_pill($u['status']) ?></td>
      <td class="actions"><?php if ($canPlan): ?><a href="<?= e(url('/job-cards/' . $u['job_card_id'] . '/plan')) ?>">Plan</a><?php endif; ?></td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$unplanned): ?><tr><td colspan="7" class="muted">Every queued and running job has a plan.</td></tr><?php endif; ?>
  </tbody>
</table>
</div>
<p class="muted">Plan an approved order above. Release creates a job card for each scheduled product. You can also plan existing job cards individually.</p>

<?php if ($progress): ?>
<h2>Quality and dispatch progress</h2>
<div class="card flush">
<table class="table">
  <thead><tr><th>Machine</th><th>Job</th><?php if ($canQuality): ?><th>Quality</th><?php endif; ?><?php if ($canDispatch): ?><th>Dispatch for sales order</th><?php endif; ?></tr></thead>
  <tbody>
  <?php foreach ($progress as $p): ?>
    <tr>
      <td><?= e($p['workstation_code']) ?></td>
      <td><?= e($p['work_order_number']) ?></td>
      <?php if ($canQuality): ?>
        <td>
          <?php if ($p['inspection_id']): ?>
            <a href="<?= e(url('/quality/' . $p['inspection_id'])) ?>"><?= $p['quality_status'] === 'REINSPECT' ? pill('Reinspection needed', 'warn') : status_pill($p['quality_status']) ?></a>
          <?php endif; ?>
          <?php if ($p['qc_sheet_id']): ?>
            <a href="<?= e(url('/quality/sheets/' . $p['qc_sheet_id'])) ?>"><?= $p['qc_sheet_status'] === 'OPEN' ? 'Open QC sheet' : 'Closed QC sheet' ?></a>
          <?php elseif (!$p['inspection_id']): ?>
            <a href="<?= e(url('/quality/sheets?machine=' . $p['workstation_id'])) ?>">No QC recorded</a>
          <?php endif; ?>
        </td>
      <?php endif; ?>
      <?php if ($canDispatch): ?>
        <td>
          <?php if ($p['sales_order_id']): ?>
            <a href="<?= e(url('/dispatch?order=' . $p['sales_order_id'])) ?>">
              <?= (int) $p['notes_total'] === 0 ? 'No delivery notes' : (int) $p['notes_sent'] . ' of ' . (int) $p['notes_total'] . ' delivery notes sent' ?>
            </a>
          <?php else: ?>—<?php endif; ?>
        </td>
      <?php endif; ?>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>
