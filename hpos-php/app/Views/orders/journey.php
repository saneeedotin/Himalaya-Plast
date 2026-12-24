<?php
$stages = require HPOS_ROOT . '/app/order_stages.php';
$status = $order['status'];
$stage = match ($status) {
    'CANCELLED' => 0,
    'DRAFT' => $po['revision'] ? 3 : 1,
    'PROFORMA_SENT' => 2,
    'PENDING_APPROVAL' => 3,
    'PO_APPROVED' => 4,
    'PLANNED' => 5,
    'DISPATCHED', 'COMPLETED' => 10,
    default => $workOrders && (float)$order['produced_qty'] >= (float)$order['planned_qty']
        ? ($po['batches_released'] ? ($cartons ? 9 : 8) : 7) : 6,
};
$stepFields = App\Core\Csrf::field() . '<input type="hidden" name="revision" value="' . (int)$po['revision'] . '">';
$stepUrl = e(url("/orders/$id/step"));
$owner = $po['owner_name'] ?: 'the designated owner';
?>
<section class="card">
  <div class="journey-head">
    <div><small><?= $stage ? 'Stage ' . $stage . ' of 10' : 'Closed' ?> · Order journey</small>
      <h2><?= e($stages[$stage] ?? 'Cancelled') ?></h2></div>
    <?php if ($po['po_number']): ?><span class="po-number">PO <?= e($po['po_number']) ?> · v<?= (int)$po['revision'] ?></span><?php endif; ?>
    <a href="#order-history">View history ↓</a>
  </div>
  <ol class="journey">
    <?php foreach ($stages as $n => $label): ?>
      <li<?= $n === $stage ? ' aria-current="step"' : ($n < $stage ? ' class="passed"' : '') ?>><span><?= sprintf('%02d', $n) ?></span><?= e($label) ?></li>
    <?php endforeach; ?>
  </ol>
  <?php if ($sourceQuote): ?>
    <p>Based on <a href="<?= e(url('/enquiries/' . $sourceQuote['id'])) ?>"><?= e($sourceQuote['enquiry_number']) ?></a>
      → <a href="<?= e(url('/quotations/' . $sourceQuote['id'])) ?>"><?= e($sourceQuote['quote_number']) ?> · v<?= (int)$sourceQuote['revision'] ?></a></p>
    <details<?= $status === 'PENDING_APPROVAL' ? ' open' : '' ?>>
      <summary>Quoted specifications and terms</summary>
      <p><?= e($sourceQuote['customer_name']) ?> · Delivery <?= e(fmt_date($sourceQuote['delivery_date'])) ?></p>
      <ul>
        <?php foreach ($quotedLines as $line): ?>
          <li><?= e($line['code'] . ' · ' . $line['specification']) ?> · <?= e(trim_zeros($line['qty'])) ?> m × ₹<?= e(fmt_num($line['rate'])) ?></li>
        <?php endforeach; ?>
      </ul>
      <p><?= e($sourceQuote['terms']) ?></p>
    </details>
    <?php foreach ($quoteWarnings as $warning): ?><p class="alert alert-error"><?= e($warning) ?></p><?php endforeach; ?>
  <?php elseif ($po['revision'] && !$order['proforma_sent_at']): ?>
    <p class="muted">Direct PO · No separate quotation recorded.</p>
  <?php endif; ?>
  <?php if ($doc) require __DIR__ . '/document.php'; ?>
  <div class="po-action">
  <?php if ($editable && $canUpdate): ?>
    <?php if (can('SalesOrders','create')): ?>
      <p><a href="<?= e(url('/customer-pos/new?order=' . $id)) ?>"><?= $doc ? 'Replace customer PO' : 'Attach customer PO' ?></a></p>
    <?php endif; ?>
    <?php if ($po['return_reason'] !== null): ?>
      <p class="alert alert-error">Returned for correction · <?= e($po['return_reason']) ?></p>
    <?php endif; ?>
    <form method="post" action="<?= $stepUrl ?>">
      <?= $stepFields ?>
      <div class="grid-2">
        <div><?= field('reference', 'Customer PO number', $pendingFile ? ($doc['data']['number'] ?? '') : $po['po_number'], ['required'=>true,'maxlength'=>100]) ?></div>
        <div><?= field('po_date', 'PO date', $pendingFile ? ($doc['data']['date'] ?? '') : $po['po_date'], ['type'=>'date','max'=>date('Y-m-d'),'required'=>true]) ?></div>
      </div>
      <?php if ($pendingFile): ?>
        <input type="hidden" name="file_id" value="<?= e($pendingFile) ?>">
        <label><input type="checkbox" name="verified" value="1" required> I verified the customer, quantities, rates and dates against this order.</label>
      <?php endif; ?>
      <div class="form-actions"><button class="btn btn-primary" name="step" value="SUBMIT">Send to <?= e($owner) ?> for approval</button></div>
    </form>
    <?php if (!$sourceQuote): ?><details><summary>Record a quotation instead</summary>
      <form method="post" action="<?= e(url("/orders/$id/status")) ?>" class="inline-form">
        <?= App\Core\Csrf::field() ?><input type="hidden" name="status" value="PROFORMA_SENT">
        <?= field('proforma_ref', 'Quotation reference', '', ['maxlength'=>80]) ?>
        <button class="btn">Mark proforma sent</button>
      </form>
    </details><?php endif; ?>
  <?php elseif ($status === 'PENDING_APPROVAL'): ?>
    <p>PO dated <b><?= e(fmt_date($po['po_date'])) ?></b> · Awaiting <?= e($owner) ?>’s decision. Approval reduces available stock using the product recipes. Physical stock changes during production.</p>
    <?php if ($po['is_owner'] && $canUpdate): ?>
    <form method="post" action="<?= $stepUrl ?>">
      <?= $stepFields ?>
      <?= field('reason', 'Decision note (required for a return or rejection)', '', ['maxlength'=>500]) ?>
      <div class="form-actions">
        <button class="btn btn-primary" name="step" value="APPROVE">Approve PO</button>
        <button class="btn" name="step" value="RETURN">Return for correction</button>
        <button class="btn btn-danger" name="step" value="REJECT">Reject PO</button>
      </div>
    </form>
    <?php endif; ?>
  <?php elseif ($status === 'PO_APPROVED' || $status === 'PLANNED'): ?>
    <?php if ($material): ?><p class="muted">These materials count against available stock under Approved POs. Release moves them to Reserved.</p><?php endif; ?>
    <?php if ($po['plan_note']): ?><p><b><?= e($po['priority']) ?> priority</b> · <?= e($po['plan_note']) ?></p><?php endif; ?>
    <?php foreach ($slots as $s): ?>
      <p><?= e($s['code'] . ' · ' . $s['machine'] . ($s['die'] ? ' / ' . $s['die'] : '') . ' · ' . fmt_date($s['start_day']) . ' – ' . fmt_date($s['end_day'])) ?></p>
    <?php endforeach; ?>
    <?php if (can('WorkOrders','read')): ?>
      <p><a class="btn <?= $slots ? '' : 'btn-primary' ?>" href="<?= e(url("/planning/orders/$id")) ?>"><?= $slots ? 'Edit plan and check materials' : 'Plan order and check materials' ?></a></p>
    <?php endif; ?>
    <?php foreach ($purchases as $buy): ?>
      <p><a href="<?= e(url('/purchase-orders/' . $buy['id'])) ?>"><?= e($buy['po_number']) ?></a> <?= status_pill($buy['status']) ?> · Check supplier and rates before submitting.</p>
    <?php endforeach; ?>
    <?php if ($status === 'PO_APPROVED'): ?>
      <p>Approved · Waiting for a production plan.</p>
    <?php elseif ($missingBoms || !empty($schedule['changed'])): ?>
      <p>Check the recipes and save the plan again before release.</p>
    <?php elseif ($hasDeficit || !empty($schedule['short_count'])): ?>
      <p>There is not enough raw material to start production after earlier plans. Check reservations and incoming deliveries.</p>
      <?php if (!empty($schedule['buy_count']) && can('PurchaseOrders','create')): ?>
        <form method="post" action="<?= e(url("/orders/$id/shortage-po")) ?>">
          <?= App\Core\Csrf::field() ?>
          <?php foreach ($needs as $need): ?><p><?= e($need['code'].' · '.($need['supplier'] ?? 'No active preference — check supplier')) ?></p><?php endforeach; ?>
          <p>Each draft includes materials for the selected supplier and any without an active preference. Repeat for other suppliers.</p>
          <?= select_field('supplier','Supplier','',array_column($vendors,'name','id'),['required'=>true,'blank'=>'Select supplier']) ?>
          <button class="btn">Create purchase order for the shortage</button>
        </form>
      <?php endif; ?>
    <?php elseif ($canUpdate): ?>
      <p><?= pill('Covered from stock','ok') ?></p>
      <form method="post" action="<?= e(url("/orders/$id/confirm")) ?>" data-confirm="Reserve materials and release the production plan?">
        <?= App\Core\Csrf::field() ?>
        <input type="hidden" name="version" value="<?= (int)($schedule['plan_version'] ?? 0) ?>">
        <button class="btn btn-primary">Release to production</button>
      </form>
    <?php endif; ?>
  <?php elseif ($stage): ?>
    <p><?= e([1=>'Sales · Record the customer requirement.',2=>'Sales · Awaiting the customer PO.',3=>'Sales · Review the PO.',
      6=>'Production · Review the work orders and job cards below.',7=>'QC · Inspect the latest output for each batch.',
      8=>'Packing · Review exceptions and prepare the shipment.',9=>'Dispatch · Check transport and loaded cartons.',
      10=>'Accounts · Review the invoice and payment records below.'][$stage] ?? '') ?></p>
  <?php else: ?><p>See the order history for the last decision.</p><?php endif; ?>
  </div>
</section>
