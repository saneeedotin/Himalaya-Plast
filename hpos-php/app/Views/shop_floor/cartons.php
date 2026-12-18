<div class="page-head">
  <h1>Production cartons</h1>
  <a class="btn btn-primary" href="<?= e(url('/shop-floor')) ?>">Shop floor</a>
</div>
<form class="card run-form" method="get" action="<?= e(url('/production/cartons')) ?>">
  <label>Serial, batch, order or product code
    <input type="search" name="q" value="<?= e($query) ?>" maxlength="100" placeholder="Search HPOS or printed serial">
  </label>
  <button class="btn btn-primary">Search</button>
  <?php if ($query !== ''): ?><a class="btn" href="<?= e(url('/production/cartons')) ?>">Clear</a><?php endif; ?>
</form>
<?php if (count($rows)>100): ?><p>Showing the latest 100 matches. Narrow the search to see older cartons.</p><?php endif; ?>
<?php if (!$rows): ?>
  <section class="card">
    <h2><?= $query !== '' ? 'No matching cartons' : 'No production cartons yet' ?></h2>
    <p><?= $query !== '' ? 'Try the batch or sales order number.' : 'Open a run on the shop floor and enter the measured length and weight of each carton. Earlier dispatch labels remain in Dispatch.' ?></p>
  </section>
<?php else: ?>
  <div class="card flush">
    <table class="table">
      <thead><tr><th>Carton</th><th>Order and batch</th><th>Machine</th><th class="num">Length (m)</th><th class="num">Weight (kg)</th><th>Recorded by</th><th class="row-tools">Actions</th></tr></thead>
      <tbody>
      <?php foreach (array_slice($rows,0,100) as $r): ?>
        <tr>
          <td><strong><?= e($r['serial']) ?></strong><br><?= e($r['printed_ref']) ?> <?= $r['void_at'] ? pill('Voided','warn') : '' ?>
            <?php if ($r['carton_code']): ?><br><?= e($r['carton_code']) ?><?php endif; ?>
          </td>
          <td><?= e($r['order_number'] ?: $r['work_order_number']) ?><br><small><?= e($r['batch_number']) ?></small></td>
          <td><?= e($r['workstation_code']) ?><br><small><?= e($r['fg_code']) ?></small></td>
          <td class="num"><?= e(trim_zeros($r['metres'])) ?></td>
          <td class="num"><?= e(trim_zeros($r['weight_kg'])) ?></td>
          <td><?= e($r['name']) ?><br><small><?= e(fmt_dt($r['created_at'])) ?></small></td>
          <td class="row-tools"><a class="btn" href="<?= e(url('/job-cards/'.$r['job_id'].'/run#'.$r['serial'])) ?>">View run</a>
            <?php if (can('Dispatch') && $r['sales_order_id']): ?><a class="btn" href="<?= e(url('/packing/'.$r['sales_order_id'])) ?>">Packing</a><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
