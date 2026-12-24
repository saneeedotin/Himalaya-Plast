<?php
$heading = static fn(string $key): string => ucfirst(str_replace('_',' ', $key));
$reportPath = url('/reports/'.$area);
?>
<div class="page-head">
  <h1><?= e($title) ?></h1>
  <?php if ($rows): ?><a class="btn" href="<?= e($reportPath.'?'.http_build_query(compact('from','to')+['format'=>'csv'])) ?>">Download CSV</a><?php endif; ?>
</div>
<nav class="tabs" aria-label="Factory reports">
  <?php foreach ($reports as $key=>[$name,$permission]): if (!can($permission)) continue; ?>
    <a href="<?= e(url('/reports/'.$key).'?'.http_build_query(compact('from','to'))) ?>" <?= $key===$area?'class="active" aria-current="page"':'' ?>><?= e($name) ?></a>
  <?php endforeach; ?>
</nav>
<form class="inline-form card" method="get" action="<?= e($reportPath) ?>">
  <?= field('from','From',$from,['type'=>'date','required'=>true]) ?>
  <?= field('to','To',$to,['type'=>'date','required'=>true]) ?>
  <button class="btn btn-primary">Show report</button>
</form>
<?php if ($rows): ?>
<p><?= fmt_num(count($rows),0) ?> records
<?php foreach ($sums as $name=>$total): ?> · <?= e($heading($name)) ?> <strong><?= e(trim_zeros(fmt_num($total,3))) ?></strong><?php endforeach; ?></p>
<div class="card flush">
  <table class="table">
    <thead><tr><?php foreach ($columns as $key): ?><th><?= e($heading($key)) ?></th><?php endforeach; ?></tr></thead>
    <tbody>
      <?php foreach ($rows as $row): ?><tr>
        <?php foreach ($row as $key=>$value): ?>
          <td><?= e($key==='recorded' ? fmt_dt($value) : (isset($sums[$key]) ? trim_zeros(fmt_num($value,3)) : ($value ?? '—'))) ?></td>
        <?php endforeach; ?>
      </tr><?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php else: ?><p>No records from <?= fmt_date($from) ?> to <?= fmt_date($to) ?>.</p><?php endif; ?>
