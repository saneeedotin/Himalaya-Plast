<h1>Receive materials</h1>
<?php if ($canReadOrders && can('PurchaseOrders', 'update')): ?>
<section class="card card-narrow">
  <h2>From a purchase order</h2>
  <?php if ($orders): ?>
    <form method="post" action="<?= e(url('/receipts')) ?>" enctype="multipart/form-data" data-confirm="Receive all quantities on this purchase order?">
      <?= App\Core\Csrf::field() ?>
      <?= select_field('purchase_order_id', 'Purchase order', $order, $orders, ['blank' => 'Choose…', 'required' => true]) ?>
      <label for="receipt-photos">Receipt photos</label>
      <input id="receipt-photos" name="photos[]" type="file" accept="image/jpeg,image/png,image/webp" aria-describedby="receipt-photo-help" multiple required>
      <p class="hint" id="receipt-photo-help">Add 1 to 3 photos, up to 2 MB each. Submit after confirming that the full order arrived.</p>
      <button class="btn btn-primary" type="submit">Save photos and receive stock</button>
    </form>
  <?php else: ?>
    <p class="muted">No submitted purchase orders are waiting to be received.</p>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php if ($canReceive): ?>
<section class="card card-narrow">
  <h2>Without a purchase order</h2>
  <p class="muted">Each entry creates a traceable raw-material lot.</p>
  <form method="post" action="<?= e(url('/stock/receive')) ?>">
    <?= App\Core\Csrf::field() ?>
    <?= select_field('item_code', 'Raw material', $item, $items, ['blank' => 'Choose...', 'required' => true, 'empty' => ['/items/new', 'Add a raw-material item']]) ?>
    <?= field('bags', 'Number of bags', '1', ['type' => 'number', 'step' => '1', 'min' => '1', 'max' => '1000', 'required' => true]) ?>
    <?= field('qty', 'Weight of one bag', '25', ['type' => 'number', 'step' => '0.001', 'min' => '0', 'required' => true, 'hint' => 'In the item\'s unit, usually kg.']) ?>
    <?= field('lot', 'Lot or bill number (optional)', '', ['maxlength' => 60, 'autocomplete' => 'off', 'hint' => 'The supplier\'s lot or invoice number, to find it later. Leave empty and HPOS numbers the lot for you.']) ?>
    <button class="btn btn-primary btn-lg btn-block" type="submit">Receive</button>
  </form>
</section>
<?php endif; ?>
<?php if ($canReadOrders): ?>
<h2>Receipt history</h2>
<div class="card flush">
<table class="table">
  <thead><tr><th>Receipt</th><th>Purchase order</th><th>Supplier</th><th>Date</th><th>Status</th></tr></thead>
  <tbody>
  <?php foreach ($receipts as $r): ?>
    <tr>
      <td><a href="<?= e(url('/receipts/' . $r['id'])) ?>"><?= e($r['receipt_number']) ?></a></td>
      <td><a href="<?= e(url('/purchase-orders/' . $r['purchase_order_id'])) ?>"><?= e($r['po_number']) ?></a></td>
      <td><?= e($r['supplier_name']) ?></td>
      <td><?= e(fmt_dt($r['receipt_date'])) ?></td>
      <td><?= status_pill($r['status']) ?></td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$receipts): ?><tr><td colspan="5" class="muted">No goods receipts yet.</td></tr><?php endif; ?>
  </tbody>
</table>
</div>
<?php endif; ?>
