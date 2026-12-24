<?php /** @var array $dn @var list<array> $cartons */
$id = $dn['id'];
$scanned = (int)$dn['scanned_cartons'];
$total = (int)$dn['total_cartons'];
$qty = $dn['total_qty'];
$draft = $dn['status'] === 'DRAFT'; ?>
<div class="page-head">
  <h1><?= e($dn['dn_number']) ?> <?= status_pill($dn['status']) ?></h1>
  <div class="head-actions">
    <a class="btn" href="<?= e(url("/dispatch/$id/labels")) ?>" target="_blank" rel="noopener">Print labels</a>
    <a class="btn" href="<?= e(url("/dispatch/$id/print")) ?>" target="_blank" rel="noopener">Print delivery note</a>
    <a class="btn" href="<?= e(url('/dispatch')) ?>">All delivery notes</a>
  </div>
</div>
<?php if ($dn['gst_missing'] && !$dn['invoice_id']): ?>
<p class="alert alert-error" role="alert">Company GSTIN missing. Automatic billing is paused. Ask an administrator to update Settings before dispatch.</p>
<?php endif; ?>
<?php if (!$draft && !$dn['invoice_id'] && can('Accounts','update')): ?>
<form method="post" action="<?= e(url("/dispatch/$id/bill")) ?>"><?= App\Core\Csrf::field() ?>
  <button class="btn btn-primary">Issue missing GST invoice</button>
</form>
<?php endif; ?>
<section class="card">
  <dl class="facts">
    <div><dt>Customer GSTIN</dt><dd><?= e($dn['customer_gstin'] ?: 'Unregistered') ?></dd></div>
    <div><dt>Invoice</dt><dd><?php if ($dn['invoice_id'] && can('Accounts')): ?><a href="<?= e(url('/invoices/'.$dn['invoice_id'])) ?>"><?= e($dn['invoice_number']) ?></a><?php else: ?><?= e($dn['invoice_number'] ?: 'Pending') ?><?php endif; ?></dd></div>
    <div><dt>E-way bill</dt><dd><?= e($dn['eway_bill_number'] ?: '—') ?></dd></div>
    <div><dt>Freight</dt><dd><?= $dn['freight']===null ? '—' : '₹'.fmt_num($dn['freight']) ?></dd></div>
    <div><dt>Proof of delivery (POD)</dt><dd><?= e($dn['pod'] ?: 'Pending') ?></dd></div>
    <div><dt>Order</dt><dd><a href="<?= e(url('/orders/' . $dn['sales_order_id'])) ?>"><?= e($dn['order_number']) ?></a></dd></div>
    <div><dt>Customer</dt><dd><?= e($dn['customer_name']) ?></dd></div>
    <div><dt>Cartons loaded</dt><dd><?= $scanned ?> / <?= $total ?></dd></div>
    <div><dt>Total quantity</dt><dd><?= e(trim_zeros(fmt_num($qty,3))) ?> m</dd></div>
    <?php if ($dn['weight_kg']!==null): ?>
      <div><dt>Verified weight</dt><dd><?= e(trim_zeros(fmt_num($dn['weight_kg'],3))) ?> kg</dd></div>
      <div><dt>Packing</dt><dd><a href="<?= e(url('/packing/'.$dn['sales_order_id'])) ?>">View checks and leftovers</a></dd></div>
    <?php endif; ?>
    <div><dt>Transporter</dt><dd><?= e($dn['transporter_name'] ?: '-') ?></dd></div>
    <div><dt>Vehicle</dt><dd><?= e($dn['vehicle_number'] ?: '-') ?></dd></div>
    <div><dt>LR number</dt><dd><?= e($dn['lr_number'] ?: '-') ?></dd></div>
    <?php if ($dn['dispatched_at']): ?><div><dt>Dispatched</dt><dd><?= e(fmt_dt($dn['dispatched_at'])) ?></dd></div><?php endif; ?>
  </dl>
</section>

<?php if ($label): ?><a href="<?= e(url('/dispatch/'.$id)) ?>">View all cartons</a><?php endif; ?>
<?= register_pages('/dispatch/'.$id,$page,$cartons) ?>
<?php $canLoad = can('Dispatch', 'scan') && $scanned < $total; ?>
<?php if ($canLoad): ?><form method="post" action="<?= e(url("/dispatch/$id/load")) ?>"><?= App\Core\Csrf::field() ?><?php endif; ?>
<div class="card flush">
<table class="table">
  <thead><tr><?php if ($canLoad): ?><th>Load</th><?php endif; ?><th>Carton</th><th>Batch</th><th>Item</th><th class="num">Metres</th><th>Loaded</th></tr></thead>
  <tbody>
  <?php foreach (array_slice($cartons,0,100) as $c): $isLoaded = (int) $c['scanned'] === 1; ?>
    <tr>
      <?php if ($canLoad): ?><td><?php if (!$isLoaded): ?><input type="checkbox" name="cartons[]" value="<?= e($c['carton_code']) ?>" aria-label="Load carton <?= e($c['carton_code']) ?>"><?php endif; ?></td><?php endif; ?>
      <td><?= e($c['carton_code']) ?></td><td><?= e($c['batch_number']) ?>
        <?php if ($c['serial']): ?><br><small><?= e($c['serial'].($c['printed_ref']?' / '.$c['printed_ref']:'').' · '.trim_zeros($c['checked_kg']).' kg') ?></small><?php endif; ?>
      </td><td><?= e($c['item_name']) ?></td>
      <td class="num"><?= e(fmt_num($c['quantity'], 3)) ?></td>
      <td><?= $isLoaded ? e(fmt_dt($c['scanned_at'])) . ((int) $c['dispatch_override'] === 1 ? ' ' . pill('Re-scan', 'warn') : '') : pill('Not yet', 'neutral') ?></td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$cartons): ?><tr><td colspan="6" class="muted">No cartons yet.</td></tr><?php endif; ?>
  </tbody>
</table>
</div>
<?php if ($canLoad): ?>
  <div class="form-actions">
    <button class="btn btn-primary" type="submit">Mark ticked cartons as loaded</button>
    <?php if (!$label): ?><button class="btn" type="submit" name="all" value="1">Mark all as loaded<?= $total>100 ? ' (entire delivery note)' : '' ?></button><?php endif; ?>
  </div>
  <p class="hint">Loading a carton takes its metres out of stock. The last scan closes this delivery note. A partially shipped order stays open for the next shipment.</p>
</form>
<?php endif; ?>

<?php if ($draft && !$dn['manufactured'] && can('Dispatch', 'create')): ?>
<section class="card">
  <h3>Add one carton</h3>
  <form method="post" action="<?= e(url("/dispatch/$id/cartons")) ?>" class="inline-form">
    <?= App\Core\Csrf::field() ?>
    <div><?= field('quantity', 'Metres', '', ['type' => 'number', 'step' => '0.001', 'min' => '0', 'required' => true]) ?></div>
    <div><?= field('carton_code', 'Carton code (optional)', '', ['maxlength' => 80, 'hint' => 'Leave empty for the next serial number.']) ?></div>
    <button class="btn" type="submit">Add carton</button>
  </form>
</section>
<?php endif; ?>
<?php if ($draft && can('Dispatch', 'create')): ?>
<section class="card">
  <h3>Transport</h3>
  <form method="post" action="<?= e(url("/dispatch/$id/transport")) ?>" class="inline-form">
    <?= App\Core\Csrf::field() ?>
    <div><?= field('transporter', 'Transporter', $dn['transporter_name'] ?? '', ['maxlength' => 190]) ?></div>
    <div><?= field('vehicle', 'Vehicle number', $dn['vehicle_number'] ?? '', ['maxlength' => 40]) ?></div>
    <div><?= field('lr', 'LR number', $dn['lr_number'] ?? '', ['maxlength' => 60]) ?></div>
    <button class="btn" type="submit">Save</button>
  </form>
</section>
<?php endif; ?>
<?php if (can('Dispatch','create')): ?>
<form method="post" class="card inline-form" action="<?= e(url("/dispatch/$id/details")) ?>">
  <?= App\Core\Csrf::field() ?>
  <?php if ($draft): ?>
    <?= field('freight','Freight (₹)',$dn['freight'],['type'=>'number','min'=>'0','step'=>'0.01']) ?>
  <?php else: ?>
    <?= field('pod','Proof of delivery reference',$dn['pod'],['maxlength'=>160,'required'=>true]) ?>
  <?php endif; ?>
  <button class="btn"><?= $draft ? 'Save freight' : 'Record delivery proof' ?></button>
</form>
<?php endif; ?>
