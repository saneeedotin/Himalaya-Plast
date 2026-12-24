<?php /** @var array $user @var ?array $kpi @var list<array> $alerts @var list<array> $todo */
$tile = static function (string $label, mixed $value, ?string $href = null, string $tone = ''): string {
    $inner = '<span class="tile-label">' . e($label) . '</span><span class="tile-value">' . e($value) . '</span>';
    $cls = 'tile' . ($tone !== '' ? ' tile-' . $tone : '');
    return $href !== null ? '<a class="' . $cls . '" href="' . e(url($href)) . '">' . $inner . '</a>' : '<div class="' . $cls . '">' . $inner . '</div>';
};
$shortcuts = array_values(array_filter([
    ['New sales order', 'Create a proforma', '/orders/new', 'shopping-cart', 'green', ['SalesOrders', 'create']],
    ['Production floor', 'Log metres', '/shop-floor', 'cpu', 'purple', ['Production', 'read']],
    ['Batch inspections', 'Inspect a batch', '/quality', 'shield-check', 'blue', ['QC', 'read']],
    ['Dispatch', 'Load cartons', '/dispatch', 'truck', 'amber', ['Dispatch', 'read']],
    ['Receive materials', 'Record incoming materials', '/stock/receive', 'scan-line', 'teal', can('Stock', 'create') ? ['Stock', 'create'] : ['PurchaseOrders', 'read']],
    ['Accounting exports', 'Book Keeper, Tally', '/exports', 'download', 'rose', ['Accounts', 'read']],
], static fn (array $s): bool => can($s[5][0], $s[5][1])));
?>
<div class="page-head">
  <h1>Today at the factory</h1>
  <div class="head-actions">
    <?php if (can('SalesOrders','create')): ?>
      <a class="btn" href="<?= e(url('/enquiries/new')) ?>">New enquiry</a>
      <a class="btn btn-primary" href="<?= e(url('/customer-pos/new')) ?>">Upload customer PO</a>
    <?php endif; ?>
  </div>
</div>
<?php if ($kpi && !empty($kpi['gst_missing']) && (can('Accounts') || can('users'))): ?>
  <div class="alert alert-error" role="alert">Company GSTIN is missing. Automatic GST invoicing is paused.
    <?php if (can('users')): ?><a href="<?= e(url('/settings')) ?>">Complete company settings</a><?php endif; ?>
  </div>
<?php endif; ?>
<?php if ($kpi && can('SalesOrders')): ?>
  <div class="booking-summary">
    <a href="<?= e(url('/orders?booked=today')) ?>"><strong><?= (int)$kpi['booked_count'] ?> orders booked today</strong></a>
    <strong>₹<?= fmt_num($kpi['booked_today']) ?></strong>
    <span>Order value before tax. Sales below reflect posted invoices and returns.</span>
  </div>
<?php endif; ?>

<?php if ($reminders && array_sum($reminders)): ?>
<section class="card">
  <div class="journey-head">
    <h2>Collections</h2>
    <a href="<?= e(url('/collections')) ?>">All collections</a>
  </div>
  <div class="form-actions">
    <?php foreach (['late'=>['overdue','overdue'],'due'=>['today_count','due today'],'missing'=>['missing_count','awaiting invoice']] as $filter=>[$key,$label]): ?>
      <?php if ($reminders[$key]): ?><a class="btn" href="<?= e(url('/collections?view='.$filter)) ?>"><?= (int)$reminders[$key] ?> <?= e($label) ?></a><?php endif; ?>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<?php if ($queue): ?>
<div class="page-head">
  <h2>Orders awaiting action</h2>
  <a href="<?= e(url('/orders')) ?>">All orders →</a>
</div>
<div class="card flush">
  <?php foreach ($queue as $task):
    $action = match ($task['status']) {
      'PENDING_APPROVAL' => $task['is_owner'] ? 'Review PO' : 'Awaiting ' . ($task['owner_name'] ?: 'owner'),
      'PO_APPROVED' => 'Plan production',
      'PLANNED' => $task['shortage'] ? 'Resolve shortage' : 'Check for release',
      default => 'Correct PO',
    }; ?>
    <a class="po-task" href="<?= e(url('/orders/' . $task['id'])) ?>">
      <span class="po-number"><?= e($task['po_number']) ?></span>
      <span><b><?= e($task['customer_name']) ?></b><small><?= e($task['order_number']) ?> · Due <?= e(fmt_date($task['delivery_date'])) ?></small></span>
      <strong><?= e($action) ?> →</strong>
    </a>
  <?php endforeach; ?>
</div>
<?php endif; ?>
<h2>Today’s priorities</h2>
<div class="card flush">
<?php if ($todo): ?>
<ul class="today-list">
  <?php foreach ($todo as $t): ?>
    <li>
      <span class="bullet bullet-<?= e($t['tone']) ?>" aria-hidden="true"></span>
      <span class="today-text">
        <a href="<?= e(url($t['url'])) ?>"><?= e($t['headline']) ?></a>
        <?php if ($t['detail']): ?><span class="muted"><?= e($t['detail']) ?></span><?php endif; ?>
      </span>
    </li>
  <?php endforeach; ?>
</ul>
<?php else: ?>
<p class="today-empty muted">Nothing needs doing right now.</p>
<?php endif; ?>
</div>
<p class="muted">These are suggestions worked out from your orders, stock, machines and quality sheets. Nothing is ordered or sent until a person does it.</p>

<?php if ($kpi): ?>
<h2>Factory overview</h2>
<div class="tiles">
  <?= $tile('Open orders', (int) $kpi['open_orders'], '/orders') ?>
  <?= $tile('In production', (int) $kpi['orders_in_production'], '/orders?status=IN_PRODUCTION') ?>
  <?= $tile('Overdue orders', (int) $kpi['overdue_orders'], '/orders', (int) $kpi['overdue_orders'] > 0 ? 'bad' : '') ?>
  <?= $tile('Sales this month', fmt_num($kpi['sales_this_month']), can('Accounts') ? '/books' : null) ?>
  <?= $tile('Metres made today', fmt_num($kpi['meters_today'], 0), '/shop-floor') ?>
  <?= $tile('Machines running', (int) $kpi['machines_running'], '/shop-floor') ?>
  <?= $tile('Machines down', (int) $kpi['machines_down'], '/downtime', (int) $kpi['machines_down'] > 0 ? 'bad' : '') ?>
  <?= $tile('Low-stock items', (int) $kpi['low_stock_items'], '/stock?low=1', (int) $kpi['low_stock_items'] > 0 ? 'warn' : '') ?>
  <?= $tile('Inspections pending', (int) $kpi['qc_pending'], '/quality?status=PENDING', (int) $kpi['qc_pending'] > 0 ? 'warn' : '') ?>
  <?= $tile('Customer balances due', fmt_num($kpi['receivables']), can('Accounts', 'read') ? '/books' : null) ?>
  <?= $tile('Supplier balances due', fmt_num($kpi['payables']), can('Accounts', 'read') ? '/books' : null) ?>
  <?= $tile('Unread alerts', (int) $kpi['unread_notifications'], '/notifications', (int) $kpi['unread_notifications'] > 0 ? 'warn' : '') ?>
</div>
<?php endif; ?>

<?php if ($alerts): ?>
<h2>Needs your attention</h2>
<div class="card flush">
<ul class="alert-list">
  <?php foreach ($alerts as $n): ?>
    <li>
      <?= pill(ucfirst(strtolower(str_replace('_', ' ', $n['priority']))), $n['priority'] === 'CRITICAL' ? 'fail' : 'warn') ?>
      <?php if ($n['action_url']): ?><a href="<?= e(url($n['action_url'])) ?>"><?= e($n['title']) ?></a><?php else: ?><?= e($n['title']) ?><?php endif; ?>
      <span class="muted"><?= e($n['message']) ?></span>
    </li>
  <?php endforeach; ?>
</ul>
</div>
<p><a href="<?= e(url('/notifications')) ?>">All notifications</a></p>
<?php endif; ?>

<details class="record-group"><summary>Quick actions</summary>
<?php if ($shortcuts): ?>
<div class="shortcuts">
  <?php foreach ($shortcuts as [$label, $sub, $path, $ico, $tone]): ?>
    <a class="shortcut" href="<?= e(url($path)) ?>"><span class="ico ico-<?= e($tone) ?>"><?= icon($ico) ?></span><span><b><?= e($label) ?></b><small class="muted"><?= e($sub) ?></small></span></a>
  <?php endforeach; ?>
</div>
<?php endif; ?>

</details>
