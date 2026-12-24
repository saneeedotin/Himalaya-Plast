<?php $num=static fn($v)=>trim_zeros(fmt_num($v,3)); ?>
<div class="page-head">
  <h1>Finished goods and packing</h1>
  <a class="btn" href="<?= e(url('/dispatch')) ?>">Delivery notes</a>
</div>
<h2>Open orders</h2>
<div class="card flush">
  <table class="table">
    <thead><tr><th>Order / customer</th><th>Delivery</th><th class="num">Made / ordered (m)</th>
      <th class="num">To ship / cartons</th><th class="num">Loose (m)</th><th>Next step</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($orders as $o):
        $path=url('/packing/'.$o['id']);
        $status=match(true) {
            !empty($o['draft_id'])=>pill('Delivery note ready','ok'),
            !(float)$o['made_m']=>pill('Await production','neutral'),
            (bool)$o['blocked']=>pill('Review QC','warn'),
            (bool)$o['unchecked']=>pill('Check exceptions','warn'),
            !(float)$o['difference_m']=>pill('Ready to dispatch','ok'),
            default=>pill('Review balance','warn')
        }; ?>
      <tr>
        <td><a href="<?= e($path) ?>"><?= e($o['order_number']) ?></a><br><?= e($o['customer_name']) ?></td>
        <td><?= e(fmt_date($o['delivery_date'])) ?></td>
        <td class="num"><?= $num($o['made_m']) ?> / <?= $num($o['ordered_m']) ?></td>
        <td class="num"><?= (int)$o['ready_count'] ?> / <?= (int)$o['boxes'] ?></td>
        <td class="num"><?= $num($o['loose_m']) ?></td><td><?= $status ?></td>
        <td><a class="btn" href="<?= e($path) ?>">Review</a></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$orders): ?><tr><td colspan="7">No open orders to pack.</td></tr><?php endif; ?>
    </tbody>
  </table>
</div>
<h2>Recent packing records</h2>
<section class="card">
  <?php if (!$history): ?><p class="muted">Confirmed packs will appear here with the delivery note and leftover stock.</p><?php endif; ?>
  <?php foreach ($history as $h): ?>
    <div class="run-line">
      <div><a href="<?= e(url('/packing/'.$h['sales_order_id'])) ?>"><?= e($h['order_number']) ?></a>
        <small><?= e($h['customer_name'].' · '.$h['packer'].' · '.fmt_dt($h['packed_at'])) ?></small></div>
      <span><?= (int)$h['carton_count'] ?> cartons · <?= $num($h['metres']) ?> m · <?= $num($h['weight_kg']) ?> kg</span>
      <span><?= $num($h['leftover_m']) ?> m left</span>
      <a class="btn" href="<?= e(url('/dispatch/'.$h['note_id'])) ?>"><?= e($h['dn_number']) ?></a>
    </div>
  <?php endforeach; ?>
</section>
