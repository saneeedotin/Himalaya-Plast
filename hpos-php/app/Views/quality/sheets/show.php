<?php /** @var array $s @var list<array> $rows @var array<string,array> $specs @var array<string,array<string,array>> $values @var list<array> $fields @var array<string,array> $labels @var App\Controllers\QcSheetController $ctl */
$id = $s['id'];
$open = $s['status'] === 'OPEN';
$daily = !empty($s['start_serial']);
$previousDay = $daily && $s['mfg_date'] !== $s['today'];
$serial = ($s['start_serial'] ?: 1) + count($rows);
$canAdd = $open && !$previousDay && can('QC', 'create');
$canUpdate = $open && can('QC', 'update');
$live = array_filter($rows, static fn (array $r): bool => (int) $r['is_void'] === 0);
$bad = array_filter($live, static fn (array $r): bool => (int) $r['out_of_range'] === 1);
$entry = array_filter($fields, static fn (array $f): bool => (int) $f['is_active'] === 1);
$limits = [];
foreach ($fields as $f) {
    if ($f['kind'] === 'NUMBER' && isset($specs[$f['code']])) {
        $limits[] = $f['label'] . ' ' . (trim_zeros($specs[$f['code']]['min_value'] ?? '') ?: '-') . ' to ' . (trim_zeros($specs[$f['code']]['max_value'] ?? '') ?: '-');
    }
}
$options = static function (array $f): array {
    $o = [];
    foreach (explode(';', (string) $f['choices']) as $pair) {
        [$v, $name] = array_pad(explode('=', $pair, 2), 2, '');
        if ($v !== '') {
            $o[$v] = $name;
        }
    }
    return $o;
}; ?>
<div class="page-head">
  <h1><?= e($s['sheet_number']) ?> <?= pill($open ? 'Open' : 'Closed', $open ? 'warn' : 'ok') ?></h1>
  <div class="head-actions">
    <a class="btn" href="<?= e(url("/quality/sheets/$id/print")) ?>" target="_blank" rel="noopener">Print</a>
    <a class="btn" href="<?= e(url("/quality/sheets/$id/csv")) ?>"><?= icon('download') ?>Download CSV</a>
    <?php if ($canUpdate && $live): ?><?= action_form("/quality/sheets/$id/close", 'Close sheet', 'Close this sheet? No more readings can be added.', 'btn btn-primary') ?><?php endif; ?>
    <a class="btn" href="<?= e(url('/quality/sheets')) ?>">All sheets</a>
  </div>
</div>
<section class="card">
  <div class="journey-head">
    <h2><?= e($s['item_name']) ?></h2>
    <?php if (can('QC','create')): ?>
      <div class="head-actions">
        <?php if ($previousDay): ?><a class="btn btn-primary" href="<?= e(url('/quality/sheets/new?job_card='.$s['job_card_id'])) ?>">Open today’s sheet</a><?php endif; ?>
        <a class="btn" href="<?= e(url('/quality/new?batch='.rawurlencode($s['batch_number']))) ?>">Inspect batch</a>
      </div>
    <?php endif; ?>
  </div>
  <?php require __DIR__.'/paper.php'; ?>
  <p class="hint">Started by <?= e($s['created_by_name']) ?><?= $open ? '' : ' · Closed by '.e($s['closed_by_name']).' on '.e(fmt_dt($s['closed_at'])) ?><?= $daily ? ' · Totals exclude voids and do not add to production.' : '' ?></p>
  <p class="muted"><?= $limits ? 'Product limits · ' . e(implode(' · ', $limits)) : 'No numeric limits are configured. Failing choices still trigger a hold.' ?></p>
</section>

<?php if ($bad): ?><div class="alert alert-error" role="status"><?= count($bad) ?> reading<?= count($bad) === 1 ? ' is' : 's are' ?> outside the limits.</div><?php endif; ?>

<?php if ($canAdd): ?>
<section class="card">
  <h3>Add reading <span class="muted"><?= ($daily ? 'R-' : 'L-').str_pad((string)$serial,2,'0',STR_PAD_LEFT) ?></span></h3>
  <form method="post" action="<?= e(url("/quality/sheets/$id/rows")) ?>" class="reading-form">
    <?= App\Core\Csrf::field() ?>
    <?php foreach (App\Controllers\QcSheetController::columns($entry) as $f): if (!$f): ?>
      <div><?= field('measured_at',$labels['DATE_TIME']['label'],'',['type'=>'datetime-local','hint'=>'Blank uses the current time.']) ?></div>
    <?php continue; endif; $name = 'v[' . $f['code'] . ']'; $label = $f['label'] . ($f['unit'] ? ' (' . $f['unit'] . ')' : ''); ?>
      <div>
        <?php if ($f['kind'] === 'NUMBER'): ?><?= field($name, $label, '', ['type' => 'number', 'step' => '0.001', 'min' => '0', 'autocomplete' => 'off']) ?>
        <?php elseif ($f['kind'] === 'CHOICE'): ?><?= select_field($name, $label, $f['colour_key'] ?? '', $options($f), ['blank' => 'Not checked']) ?>
        <?php else: ?><?= field($name, $label, '', ['maxlength' => 100, 'autocomplete' => 'off']) ?><?php endif; ?>
      </div>
    <?php endforeach; ?>
    <?php if ($daily): ?>
      <input type="hidden" name="serial" value="<?= $serial ?>">
      <div><?= field('supervisor','Authorised by (supervisor)',$rows[array_key_last($rows)]['supervisor'] ?? $s['supervisor'],['maxlength'=>100,'required'=>true]) ?></div>
      <?php if ($cartons): ?>
        <div><?= select_field('carton','Link carton','',array_column($cartons,'serial','serial'),['blank'=>'No carton linked']) ?></div>
      <?php endif; ?>
    <?php endif; ?>
    <div><button class="btn btn-primary" type="submit">Add reading</button></div>
  </form>
  <p class="hint">Your login is recorded separately. To correct a reading, void it with a reason and enter it again.</p>
</section>
<?php endif; ?>

<?php if ($rows): ?>
<div class="card flush">
<table class="table">
  <thead><tr><th>Serial</th><th>Carton</th><th>Recorded by</th><th>Actions</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $r): $void=$r['is_void']; ?>
    <tr>
      <td><?= e(App\Controllers\QcSheetController::serial($r)) ?></td>
      <td><?= e($r['carton_serial'] ?: '—') ?></td>
      <td><?= e($r['authorised_name']) ?></td>
      <td class="actions">
        <?php if (!$void && can('QC','create')): ?><a class="btn" href="<?= e(url('/quality/new?batch='.rawurlencode($s['batch_number']).'&row='.$r['id'])) ?>">Inspect</a><?php endif; ?>
        <?php if ($void): ?><span class="muted">Void: <?= e($r['void_reason']) ?></span>
        <?php elseif ($canUpdate): ?>
          <form method="post" action="<?= e(url("/quality/sheets/$id/rows/" . $r['id'] . '/void')) ?>" class="inline void-form" data-confirm="Void this reading?">
            <?= App\Core\Csrf::field() ?>
            <input name="reason" type="text" maxlength="200" placeholder="Reason" required aria-label="Reason for voiding">
            <button class="btn btn-quiet" type="submit">Void</button>
          </form>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<p class="muted">Readings in red are outside the product's limits. Voided readings stay on the sheet, struck through, so the record is complete.</p>
<?php endif; ?>
