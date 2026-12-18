<?php foreach ($reworks as $rw): ?>
<section class="card">
  <div class="journey-head"><h2>Rework <?= e($rw['run_number']) ?></h2><?= qc_badge($rw['state']) ?></div>
  <p><?= e($rw['rework_notes']) ?> · <a href="<?= e(url('/quality/'.$rw['report_id'])) ?>"><?= e($rw['report_number']) ?></a></p>
  <?php if ($rw['started_at']): ?><p class="muted">Started by <?= e($rw['starter'].' · '.fmt_dt($rw['started_at'])) ?></p><?php endif; ?>
  <?php if ($rw['finished_at']): ?>
    <p><strong><?= e(trim_zeros($rw['corrected_m'])) ?> m corrected</strong> · <?= e($rw['correction']) ?></p>
    <p class="muted"><?= e($rw['finisher'].' · '.fmt_dt($rw['finished_at'])) ?></p>
  <?php endif; ?>
  <?php if ($rw['result_id']): ?><a href="<?= e(url('/quality/'.$rw['result_id'])) ?>">Reinspection <?= e($rw['result_number']) ?></a> <?= qc_badge($rw['result_status']) ?><?php endif; ?>
</section>
<?php endforeach; ?>
