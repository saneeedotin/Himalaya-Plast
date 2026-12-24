<?php /** @var array $customer @var list<array> $orders @var ?array $ledger @var ?array $insight */ ?>
<div class="page-head">
  <h1><?= e($customer['name']) ?></h1>
  <div class="head-actions">
    <?php if (can('Customers', 'update')): ?><a class="btn" href="<?= e(url('/customers/' . $customer['id'] . '/edit')) ?>">Edit</a><?php endif; ?>
    <?php if (can('Customers', 'delete')): ?><?= action_form('/customers/' . $customer['id'] . '/delete', 'Delete', 'Delete this customer?', 'btn btn-danger') ?><?php endif; ?>
  </div>
</div>

<section class="card">
  <dl class="facts">
    <div><dt>GSTIN</dt><dd><?= e($customer['gstin'] ?: '-') ?></dd></div>
    <div><dt>Email</dt><dd><?= e($customer['email'] ?: '-') ?></dd></div>
    <div><dt>Phone</dt><dd><?= e($customer['phone'] ?: '-') ?></dd></div>
    <div><dt>Billing address</dt><dd><?= e($customer['billing_address'] ?: '—') ?></dd></div>
    <div><dt>Place of supply</dt><dd><?= e($customer['place_state'] ?: substr((string)$customer['gstin'],0,2) ?: '—') ?></dd></div>
    <div><dt>Payment terms</dt><dd><?= $customer['credit_days'] === null ? 'Company default' : ($customer['credit_days'] ? (int)$customer['credit_days'].' days' : 'Advance') ?></dd></div>
    <div><dt>Credit limit</dt><dd><?= $customer['credit_limit'] === null ? 'No limit' : '₹'.fmt_num($customer['credit_limit']) ?>
      <?php if ($customer['credit_limit'] !== null && ($ledger['outstanding'] ?? 0) > $customer['credit_limit']): ?><?= pill('Over limit','fail') ?><?php endif; ?>
    </dd></div>
    <?php if ($ledger): ?>
      <?php foreach ($ledger as $k => $v): if ($k === 'customer_id') { continue; } ?>
        <div><dt><?= e(ucwords(str_replace('_', ' ', $k))) ?></dt><dd><?= is_numeric($v) ? e(fmt_num($v)) : e($v) ?></dd></div>
      <?php endforeach; ?>
    <?php endif; ?>
  </dl>
</section>

<?php if ($insight && (int) $insight['order_count'] > 0): ?>
<section class="card">
  <h3>Ordering pattern <?= reorder_pill($insight['reorder_status']) ?></h3>
  <dl class="facts">
    <div><dt>Orders</dt><dd><?= (int) $insight['order_count'] ?></dd></div>
    <div><dt>Last order</dt><dd><?= e(fmt_date($insight['last_order'])) ?> <span class="muted">(<?= (int) $insight['days_since_last'] ?> days ago)</span></dd></div>
    <div><dt>Usual gap</dt><dd><?= $insight['usual_gap_days'] !== null ? e(trim_zeros($insight['usual_gap_days'])) . ' days' : '-' ?></dd></div>
    <div><dt>Expected next order</dt><dd><?= e($insight['expected_next'] ? fmt_date($insight['expected_next']) : '-') ?></dd></div>
    <div><dt>Total ordered</dt><dd><?= e(fmt_num($insight['lifetime_value'])) ?></dd></div>
  </dl>
</section>
<?php endif; ?>

<h2>Recent orders</h2>
<div class="card flush">
<table class="table">
  <thead><tr><th>Order</th><th>Date</th><th>Status</th><th class="num">Total</th></tr></thead>
  <tbody>
  <?php foreach ($orders as $o): ?>
    <tr><td><?= e($o['order_number']) ?></td><td><?= e(fmt_dt($o['transaction_date'])) ?></td><td><?= e($o['status']) ?></td><td class="num"><?= e(fmt_num($o['total_amount'])) ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$orders): ?><tr><td colspan="4" class="muted">No orders yet.</td></tr><?php endif; ?>
  </tbody>
</table>
</div>
