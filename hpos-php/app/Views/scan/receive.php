<h1>Receive materials</h1>
<?php if ($canReadOrders && can('PurchaseOrders', 'update')): ?>
<section class="card card-narrow">
  <h2>From a purchase order</h2>
  <?php if ($orders): ?>
    <form method="get" action="<?= e(url('/stock/receive')) ?>">
      <?= select_field('po','Purchase order',$order,$orders,['blank'=>'Choose…','required'=>true]) ?>
      <button class="btn">Load remaining quantities</button>
    </form>
    <?php if ($balance): ?>
    <form method="post" action="<?= e(url('/receipts')) ?>" enctype="multipart/form-data" data-confirm="Book the accepted quantities into stock?">
      <?= App\Core\Csrf::field() ?>
      <input type="hidden" name="purchase_order_id" value="<?= e($order) ?>">
      <input type="hidden" name="previous" value="<?= (int)$balance[0]['receipt_count'] ?>">
      <h3><?= e($orders[$order]) ?></h3>
      <p class="muted">Only accepted quantities enter stock. Rejected or undelivered quantities stay open for replacement.</p>
      <?php foreach ($balance as $b):
        $key=$b['id'];
        $options=['type'=>'number','step'=>'0.001','min'=>'0','max'=>$b['remaining'],'required'=>true]; ?>
        <p><b><?= e($b['code'].' · '.$b['name']) ?></b> · <?= e(trim_zeros($b['remaining']).' '.$b['uom']) ?> remaining</p>
        <div class="grid-2">
          <div><?= field("accepted[$key]",'Accepted',trim_zeros($b['remaining']),$options) ?></div>
          <div><?= field("rejected[$key]",'Rejected','0',$options) ?></div>
        </div>
      <?php endforeach; ?>
      <label for="receipt-photos">Receipt photos</label>
      <input id="receipt-photos" name="photos[]" type="file" accept="image/jpeg,image/png,image/webp" aria-describedby="receipt-photo-help" multiple required>
      <p class="hint" id="receipt-photo-help">Add 1 to 3 photos, up to 2 MB each. Verify the quantities against this delivery.</p>
      <button class="btn btn-primary" type="submit">Save photos and receive stock</button>
    </form>
    <?php endif; ?>
  <?php else: ?>
    <p class="muted">No submitted purchase orders are waiting to be received.</p>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php if ($canReceive): ?>
<section class="card card-narrow">
  <h2>Without a purchase order</h2>
  <p class="muted">Each receipt creates a traceable lot. For carton boxes, enter the box count and 1 unit per box.</p>
  <form method="post" action="<?= e(url('/stock/receive')) ?>">
    <?= App\Core\Csrf::field() ?>
    <?= select_field('item_code', 'Raw material or packaging', $item, $items, ['blank' => 'Choose...', 'required' => true, 'empty' => ['/items/new', 'Add an item']]) ?>
    <?= field('bags', 'Number of bags or units', '1', ['type' => 'number', 'step' => '1', 'min' => '1', 'max' => '1000000', 'required' => true]) ?>
    <?= field('qty', 'Quantity per bag or unit', '', ['type' => 'number', 'step' => '0.001', 'min' => '0', 'required' => true, 'hint' => 'Use the stock unit shown with the item.']) ?>
    <?= field('lot', 'Lot or bill number (optional)', '', ['maxlength' => 60, 'autocomplete' => 'off', 'hint' => 'The supplier\'s lot or invoice number, to find it later. Leave empty and HPOS numbers the lot for you.']) ?>
    <button class="btn btn-primary btn-lg btn-block" type="submit">Receive</button>
  </form>
</section>
<?php endif; ?>
<?php if ($canReadOrders): ?>
<h2>Receipt history</h2>
<div class="card flush">
<table class="table">
  <thead><tr><th>Receipt</th><th>Purchase order</th><th>Supplier</th><th>Date</th><th>Status</th><th class="row-tools">Actions</th></tr></thead>
  <tbody>
  <?php foreach ($receipts as $r): ?>
    <tr>
      <td><a href="<?= e(url('/receipts/' . $r['id'])) ?>"><?= e($r['receipt_number']) ?></a></td>
      <td><a href="<?= e(url('/purchase-orders/' . $r['purchase_order_id'])) ?>"><?= e($r['po_number']) ?></a></td>
      <td><?= e($r['supplier_name']) ?></td>
      <td><?= e(fmt_dt($r['receipt_date'])) ?></td>
      <td><?= status_pill($r['status']) ?></td>
      <td class="row-tools"><?= row_actions('/receipts/' . $r['id'], 'PurchaseOrders', $r['receipt_number'], false, false) ?></td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$receipts): ?><tr><td colspan="6" class="muted">No goods receipts yet.</td></tr><?php endif; ?>
  </tbody>
</table>
</div>
<?php endif; ?>
