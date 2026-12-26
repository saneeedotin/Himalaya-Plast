<?php /** @var array $dn @var list<array> $cartons */
$byBatch = [];
foreach ($cartons as $c) {
    $k = $c['batch_number'];
    $byBatch[$k] ??= ['item' => $c['item_name'], 'cartons' => 0, 'qty' => 0.0];
    $byBatch[$k]['cartons']++;
    $byBatch[$k]['qty'] += (float) $c['quantity'];
} ?>
<div class="no-print"><p><button class="btn btn-primary" type="button" data-print>Print</button> <a href="<?= e(url('/dispatch/' . $dn['id'])) ?>">Back</a></p></div>
<article class="paper">
  <header class="document-head">
    <?php require __DIR__ . '/../layouts/document_logo.php'; ?>
    <div><h1>Delivery note</h1><?= e($dn['dn_number']) ?></div>
  </header>
  <dl class="facts">
    <div><dt>Customer GSTIN</dt><dd><?= e($dn['customer_gstin'] ?: 'Unregistered') ?></dd></div>
    <div><dt>Invoice</dt><dd><?php if ($dn['invoice_id'] && can('Accounts')): ?><a href="<?= e(url('/invoices/'.$dn['invoice_id'])) ?>"><?= e($dn['invoice_number']) ?></a><?php else: ?><?= e($dn['invoice_number'] ?: 'Pending') ?><?php endif; ?></dd></div>
    <div><dt>E-way bill</dt><dd><?= e($dn['eway_bill_number'] ?: '—') ?></dd></div>
    <div><dt>Freight</dt><dd><?= $dn['freight']===null ? '—' : '₹'.fmt_num($dn['freight']) ?></dd></div>
    <div><dt>Proof of delivery (POD)</dt><dd><?= e($dn['pod'] ?: 'Pending') ?></dd></div>
    <div><dt>Customer</dt><dd><?= e($dn['customer_name']) ?></dd></div>
    <?php if ($dn['weight_kg']!==null): ?><div><dt>Verified weight</dt><dd><?= e(trim_zeros(fmt_num($dn['weight_kg'],3))) ?> kg</dd></div><?php endif; ?>
    <div><dt>Order</dt><dd><?= e($dn['order_number']) ?></dd></div>
    <div><dt>Date</dt><dd><?= e(fmt_date($dn['dispatched_at'] ?: $dn['created_at'])) ?></dd></div>
    <div><dt>Transporter</dt><dd><?= e($dn['transporter_name'] ?: '') ?></dd></div>
    <div><dt>Vehicle</dt><dd><?= e($dn['vehicle_number'] ?: '') ?></dd></div>
    <div><dt>LR number</dt><dd><?= e($dn['lr_number'] ?: '') ?></dd></div>
  </dl>
  <table class="table">
    <thead><tr><th>Item</th><th>Batch</th><th class="num">Cartons</th><th class="num">Metres</th></tr></thead>
    <tbody>
    <?php foreach ($byBatch as $batch => $b): ?>
      <tr><td><?= e($b['item']) ?></td><td><?= e($batch) ?></td><td class="num"><?= (int) $b['cartons'] ?></td><td class="num"><?= e(trim_zeros(fmt_num($b['qty'],3))) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr><td colspan="2">Total</td><td class="num"><?= count($cartons) ?></td><td class="num"><?= e(trim_zeros(fmt_num(array_sum(array_column($byBatch, 'qty')),3))) ?></td></tr></tfoot>
  </table>
  <div class="signatures"><span>Dispatched by</span><span>Received by</span></div>
</article>
