<?php /** @var array $inv @var list<array> $lines @var list<array> $payments */
$id = $inv['id'];
$open = in_array($inv['status'], ['UNPAID', 'PARTIAL'], true); ?>
<div class="page-head">
  <h1><?= e($inv['invoice_number']) ?> <?= status_pill($inv['status']) ?></h1>
  <div class="head-actions">
    <a class="btn" href="<?= e(url("/invoices/$id/print")) ?>" target="_blank" rel="noopener">Print invoice</a>
    <?php if ($open && can('Accounts', 'create')): ?><a class="btn btn-primary" href="<?= e(url('/payments/new?sales_invoice=' . $id)) ?>">Record payment</a><?php endif; ?>
    <?php if (in_array($inv['status'], ['UNPAID', 'PARTIAL', 'PAID'], true) && can('Accounts', 'create')): ?><a class="btn" href="<?= e(url('/credit-notes/new?kind=SALES&invoice=' . $id)) ?>">Credit note</a><?php endif; ?>
    <a class="btn" href="<?= e(url('/invoices')) ?>">Invoice history</a>
  </div>
</div>

<section class="card">
  <dl class="facts">
    <div><dt>Customer</dt><dd><a href="<?= e(url('/customers/' . $inv['customer_id'])) ?>"><?= e($inv['customer_name']) ?></a></dd></div>
    <div><dt>GSTIN</dt><dd><?= e($inv['customer_gstin'] ?: 'Unregistered') ?></dd></div>
    <div><dt>Order</dt><dd><?php if ($inv['sales_order_id']): ?><a href="<?= e(url('/orders/' . $inv['sales_order_id'])) ?>"><?= e($inv['order_number']) ?></a><?php else: ?>-<?php endif; ?></dd></div>
    <div><dt>Invoice date</dt><dd><?= e(fmt_date($inv['invoice_date'])) ?></dd></div>
    <div><dt>Due</dt><dd><?= e(fmt_date($inv['due_date'])) ?></dd></div>
    <div><dt>IRN</dt><dd><?= e($inv['irn'] ?: '-') ?></dd></div>
    <div><dt>E-way bill</dt><dd><?= e($inv['eway_bill_number'] ?: '-') ?></dd></div>
  </dl>
</section>

<?php if ($inv['delivery_note_id'] && $inv['status']!=='CANCELLED' && can('Accounts','update') && (!$inv['irn'] || !$inv['eway_bill_number'])): ?>
<details class="record-group">
  <summary>Add issued e-way bill or IRN</summary>
  <form method="post" class="inline-form" action="<?= e(url("/invoices/$id/references")) ?>">
    <?= App\Core\Csrf::field() ?>
    <?php if (!$inv['eway_bill_number']): ?><?= field('eway','E-way bill number','',['maxlength'=>12]) ?><?php endif; ?>
    <?php if (!$inv['irn']): ?><?= field('irn','Invoice reference number','',['maxlength'=>64]) ?><?php endif; ?>
    <button class="btn">Attach references</button>
  </form>
</details>
<?php endif; ?>
<h2>Lines</h2>
<div class="card flush">
<table class="table">
  <thead><tr><th>Item</th><th>HSN</th><th class="num">Quantity</th><th class="num">Rate</th><th class="num">Amount</th><th class="num">GST %</th><th class="num">GST</th><th class="num">Total</th></tr></thead>
  <tbody>
  <?php foreach ($lines as $l): ?>
    <tr><td><?= e($l['code']) ?> <?= e($l['name']) ?></td><td><?= e($l['hsn_code']) ?></td><td class="num"><?= e(fmt_num($l['qty'], 3)) ?> <?= e($l['uom']) ?></td><td class="num"><?= e(fmt_num($l['rate'])) ?></td><td class="num"><?= e(fmt_num($l['amount'])) ?></td><td class="num"><?= e(trim_zeros($l['tax_rate'])) ?></td><td class="num"><?= e(fmt_num($l['tax_amount'])) ?></td><td class="num"><?= e(fmt_num($l['total_amount'])) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>

<section class="card totals">
  <dl class="facts">
    <div><dt>Subtotal</dt><dd><?= e(fmt_num($inv['subtotal_amount'])) ?></dd></div>
    <?php if ((float) $inv['igst_amount'] > 0): ?>
      <div><dt>IGST</dt><dd><?= e(fmt_num($inv['igst_amount'])) ?></dd></div>
    <?php else: ?>
      <div><dt>CGST</dt><dd><?= e(fmt_num($inv['cgst_amount'])) ?></dd></div>
      <div><dt>SGST</dt><dd><?= e(fmt_num($inv['sgst_amount'])) ?></dd></div>
    <?php endif; ?>
    <div><dt>Total</dt><dd><strong><?= e(fmt_num($inv['total_amount'])) ?></strong></dd></div>
    <div><dt>Outstanding</dt><dd><strong><?= e(fmt_num($inv['outstanding'])) ?></strong></dd></div>
  </dl>
  <p class="muted"><?= e(amount_in_words($inv['total_amount'])) ?></p>
</section>

<?php if ($payments): ?>
<h2>Payments</h2>
<div class="card flush">
<table class="table">
  <thead><tr><th>Payment</th><th>Date</th><th>Mode</th><th>Reference</th><th>Status</th><th class="num">Amount</th></tr></thead>
  <tbody>
  <?php foreach ($payments as $p): ?>
    <tr><td><?= e($p['payment_number']) ?></td><td><?= e(fmt_date($p['payment_date'])) ?></td><td><?= e(App\Controllers\PaymentController::MODES[$p['mode_of_payment']] ?? $p['mode_of_payment']) ?></td><td><?= e($p['reference_number']) ?></td><td><?= status_pill($p['status']) ?></td><td class="num"><?= e(fmt_num($p['amount'])) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>
