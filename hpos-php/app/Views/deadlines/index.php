<?php /** @var list<array> $rows @var array<string,int> $count @var string $show */ ?>
<div class="page-head">
  <h1>Deadlines</h1>
  <div class="head-actions">
    <a class="btn" href="<?= e(url('/planning')) ?>">Planning board</a>
    <a class="btn" href="<?= e(url('/orders')) ?>">Orders</a>
  </div>
</div>
<details class="card">
  <summary>How deadline estimates work</summary>
  <p>HPOS uses planned job dates when available. Otherwise, it estimates how long the remaining metres will take using past production rates, machine and material availability, and the configured buffer. Until there is enough production history, it uses the default rate from Settings. The delivery date stays as entered on the order.</p>
  <p><strong>On track</strong> means production is expected to finish before delivery is due. <strong>No slack</strong> means it finishes on the delivery date. <strong>Will miss the date</strong> means it finishes after delivery is due. <strong>Made</strong> means there are no metres left to produce.</p>
</details>
<div class="tiles">
  <div class="tile<?= $count['LATE'] > 0 ? ' tile-bad' : '' ?>"><span class="tile-label">Will miss the date</span><span class="tile-value"><?= (int) $count['LATE'] ?></span></div>
  <div class="tile<?= $count['AT_RISK'] > 0 ? ' tile-warn' : '' ?>"><span class="tile-label">No slack</span><span class="tile-value"><?= (int) $count['AT_RISK'] ?></span></div>
  <div class="tile"><span class="tile-label">On track</span><span class="tile-value"><?= (int) $count['ON_TRACK'] ?></span></div>
  <div class="tile"><span class="tile-label">Made</span><span class="tile-value"><?= (int) $count['READY'] ?></span></div>
</div>
<nav class="tabs" aria-label="Show">
  <a href="<?= e(url('/deadlines')) ?>"<?= $show === 'act' ? ' class="active" aria-current="page"' : '' ?>>Needs attention</a>
  <a href="<?= e(url('/deadlines?show=all')) ?>"<?= $show === 'all' ? ' class="active" aria-current="page"' : '' ?>>All open orders</a>
</nav>
<div class="card flush">
<table class="table">
  <thead><tr><th>Order</th><th>Customer</th><th>Status</th><th>Delivery by</th><th>Can finish</th><th class="num">Spare days</th><th>Check</th><th class="num">Made</th><th>Why</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $r): ?>
    <tr>
      <td><a href="<?= e(url('/orders/' . $r['order_id'])) ?>"><?= e($r['order_number']) ?></a></td>
      <td><?= e($r['customer_name']) ?></td>
      <td><?= status_pill($r['status']) ?></td>
      <td><?= e(substr((string) $r['delivery_date'], 0, 10)) ?></td>
      <td><?= $r['basis'] === 'DONE' ? '-' : e(substr((string) $r['projected_finish'], 0, 10)) ?></td>
      <td class="num"><?= $r['basis'] === 'DONE' ? '-' : (int) $r['slack_days'] ?></td>
      <td><?= health_pill($r['health']) ?></td>
      <td class="num"><?= $r['percent_made'] !== null ? (int) $r['percent_made'] . '%' : '-' ?></td>
      <td class="muted"><?= e(projection_reason($r)) ?><?= (int) $r['not_confirmed'] === 1 ? ' Not confirmed by the client yet.' : '' ?></td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="9" class="muted"><?= $show === 'all' ? 'No open orders.' : 'No order is late or short of slack.' ?></td></tr><?php endif; ?>
  </tbody>
</table>
</div>
