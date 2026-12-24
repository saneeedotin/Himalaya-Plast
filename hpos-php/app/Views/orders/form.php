<?php /** @var ?array $order @var array $row @var list<array> $lines @var array<string,string> $customers @var array<string,string> $items @var ?string $error */
$isNew = $order === null;
$submitPo = !empty($doc) || !empty($manual);
$line = static function (array $l, array $items): string {
    return '<div class="order-line">'
        . '<div>' . select_field('item_id[]', 'Item', $l['item_id'], $items, ['blank' => 'Choose...']) . '</div>'
        . '<div>' . field('qty[]', 'Quantity', $l['qty'], ['type' => 'number', 'step' => '0.001', 'min' => '0']) . '</div>'
        . '<div>' . field('rate[]', 'Rate', $l['rate'], ['type' => 'number', 'step' => '0.01', 'min' => '0.01']) . '</div>'
        . '<button class="btn btn-quiet" type="button" data-remove-row aria-label="Remove line">Remove</button>'
        . '</div>';
}; ?>
<div class="page-head">
  <h1><?= $isNew ? (!empty($doc) ? 'Review customer PO' : e($title)) : 'Edit ' . e($order['order_number']) ?></h1>
  <?php if ($isNew && empty($doc) && can('SalesOrders','update')): ?>
    <a class="btn" href="<?= e(url($submitPo ? '/orders/new' : '/orders/new?po=1')) ?>"><?= $submitPo ? 'New draft instead' : 'Enter customer PO' ?></a>
  <?php endif; ?>
</div>
<?php if (!empty($quotes)): ?>
  <section class="card">
    <h2>Was this PO based on a quotation?</h2>
    <p>Choose a sent quotation to keep its history, or continue below for a direct order.</p>
    <?php foreach ($quotes as $q): ?>
      <p><a href="<?= e(url('/quotations/' . $q['id'] . '?v=' . $q['revision'] . '&file=' . $doc['id'])) ?>"><?= e($q['quote_number'] . ' · ' . $q['customer'] . ' · Delivery ' . $q['delivery_date']) ?> →</a></p>
    <?php endforeach; ?>
  </section>
<?php endif; ?>
<?php if (!empty($doc)) require __DIR__ . '/document.php'; ?>
<section class="card">
  <?php if (!empty($error)): ?><div class="alert alert-error" role="alert"><?= e($error) ?></div><?php endif; ?>
  <form method="post" action="<?= e(url($isNew ? '/orders' : '/orders/' . $order['id'])) ?>">
    <?= App\Core\Csrf::field() ?>
    <?php if ($submitPo): ?>
      <?php if (!empty($doc)): ?>
        <input type="hidden" name="file_id" value="<?= e($doc['id']) ?>">
      <?php else: ?>
        <input type="hidden" name="manual_po" value="1">
      <?php endif; ?>
      <div class="grid-2">
        <div><?= field('reference', 'Customer PO number', $row['reference'] ?? '', ['required'=>true,'maxlength'=>100]) ?></div>
        <div><?= field('po_date', 'PO date', $row['po_date'] ?? '', ['type'=>'date','max'=>date('Y-m-d'),'required'=>true]) ?></div>
      </div>
      <?php if (!empty($doc)): ?><p class="muted">Check the customer, product codes and delivery date. Choose any unmatched items manually.</p><?php endif; ?>
    <?php endif; ?>
    <div class="grid-2">
      <div><?= select_field('customer_id', 'Customer', $row['customer_id'] ?? '', $customers, ['blank' => 'Choose...', 'required' => true, 'empty' => ['/customers/new', 'Add a customer']]) ?></div>
      <div><?= field('delivery_date', 'Delivery date', $row['delivery_date'] ?? '', ['type' => 'date', 'required' => true]) ?></div>
      <div><?= select_field('approval_method', 'Customer channel', $row['approval_method'] ?? 'WHATSAPP', App\Controllers\OrderController::APPROVAL) ?></div>
    </div>
    <?= textarea_field('notes', 'Notes', $row['notes'] ?? '', ['rows' => 2]) ?>

    <h2>Items</h2>
    <div id="order-lines">
      <?php foreach ($lines as $l) { echo $line($l, $items); } ?>
    </div>
    <template id="order-line-template"><?= $line(['item_id' => '', 'qty' => '', 'rate' => ''], $items) ?></template>
    <p><button class="btn" type="button" data-add-row="order-line-template" data-target="order-lines">Add item</button></p>

    <?php if (!empty($doc)): ?>
      <label><input type="checkbox" name="verified" value="1" required> I checked the original, resolved any discrepancies and verified the delivery commitment.</label>
    <?php endif; ?>
    <div class="form-actions">
      <button class="btn btn-primary" type="submit"><?= $submitPo ? 'Submit PO for approval' : 'Save order' ?></button>
      <a class="btn" href="<?= e(url($isNew ? '/orders' : '/orders/' . $order['id'])) ?>">Cancel</a>
    </div>
  </form>
</section>
