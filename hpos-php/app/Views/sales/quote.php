<?php
$current = (int)$quote['revision'] === (int)$enquiry['revision'];
$stage = $current ? $enquiry['stage'] : 'SUPERSEDED';
$canCreate = can('SalesOrders','create');
$canUpdate = can('SalesOrders','update');
$revisionField = '<input type="hidden" name="revision" value="' . (int)$quote['revision'] . '">';
?>
<div class="page-head no-print">
  <h1>Quotation <?= status_pill($stage) ?></h1>
  <div class="head-actions">
    <a class="btn" href="<?= e(url("/enquiries/$id")) ?>">Enquiry history</a>
    <button class="btn" type="button" data-print>Print / PDF</button>
    <?php if (!$current): ?>
      <a class="btn btn-primary" href="<?= e(url("/quotations/$id")) ?>">Latest version</a>
    <?php elseif ($enquiry['order_id']): ?>
      <a class="btn btn-primary" href="<?= e(url('/orders/' . $enquiry['order_id'])) ?>"><?= e($enquiry['order_number']) ?> →</a>
    <?php elseif ($canCreate && $canUpdate): ?>
      <a class="btn" href="<?= e(url("/quotations/$id/new")) ?>">Revise</a>
    <?php endif; ?>
  </div>
</div>
<section class="card quote-sheet">
  <header class="document-head">
    <?php require __DIR__ . '/../layouts/document_logo.php'; ?>
    <div>
      <h2>Quotation</h2>
      <?= e($quote['quote_number']) ?> · v<?= (int)$quote['revision'] ?><br>
      <?= e(fmt_date($quote['created_at'])) ?>
      <?php if (in_array($stage,['SUPERSEDED','EXPIRED'],true)): ?><strong><?= e($stage) ?></strong><?php endif; ?>
    </div>
  </header>
  <div class="grid-2">
    <p><b><?= e($quote['customer_name']) ?></b><br><?= e($quote['gstin']) ?></p>
    <p>Valid until <b><?= e(fmt_date($quote['valid_until'])) ?></b><br>Delivery <b><?= e(fmt_date($quote['delivery_date'])) ?></b></p>
  </div>
  <table class="table">
    <thead><tr><th>Product and specification</th><th class="num">Metres</th><th class="num">₹ / m</th><th class="num">Amount</th></tr></thead>
    <tbody>
    <?php foreach ($lines as $l): ?>
      <tr><td><b><?= e($l['code']) ?></b> · <?= e($l['name']) ?><?php if ($l['name'] !== $l['specification']): ?><br><?= e($l['specification']) ?><?php endif; ?></td>
        <td class="num"><?= e(trim_zeros($l['qty'])) ?></td><td class="num"><?= e(fmt_num($l['rate'])) ?></td><td class="num">₹<?= e(fmt_num($l['amount'])) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr><th colspan="3">Quoted subtotal</th><th class="num">₹<?= e(fmt_num($quote['total'])) ?></th></tr></tfoot>
  </table>
  <p><b>Payment and delivery terms</b><br><?= e($quote['terms']) ?></p>
</section>
<div class="no-print">
  <p class="muted">Prepared by <?= e($quote['author']) ?> · <?= e(fmt_dt($quote['created_at'])) ?>
    <?php if ($quote['sent_at']): ?> · Marked sent by <?= e($quote['sender']) ?> · <?= e(fmt_dt($quote['sent_at'])) ?><?php endif; ?>
  </p>
  <?php if ($stage === 'DRAFT' && $canUpdate): ?>
    <section class="card">
      <h2>Share with the customer</h2>
      <p>Send the quotation through your usual channel, then record it here. HPOS won’t send a message.</p>
      <form method="post" action="<?= e(url("/quotations/$id/sent")) ?>">
        <?= App\Core\Csrf::field() . $revisionField ?>
        <button class="btn btn-primary">Mark as sent</button>
      </form>
    </section>
  <?php elseif ($stage === 'EXPIRED'): ?>
    <p>Review the dates and save a new version before taking a PO.</p>
  <?php elseif ($stage === 'SENT' && $canCreate && $canUpdate): ?>
    <section class="card">
      <div class="journey-head">
        <div><small>03 · Sales order confirmation</small><h2>Customer PO</h2></div>
        <a class="btn" href="<?= e(url("/customer-pos/new?quote=$id&v=" . $quote['revision'])) ?>"><?= $doc ? 'Replace PO' : 'Upload customer PO' ?></a>
      </div>
      <?php if ($doc): ?>
        <?php require __DIR__ . '/../orders/document.php'; ?>
        <?php foreach ($differences as $message): ?><p class="alert alert-error"><?= e($message) ?></p><?php endforeach; ?>
      <?php else: ?>
        <p>Upload a document to read the PO details or enter them manually below.</p>
      <?php endif; ?>
      <form method="post" action="<?= e(url("/quotations/$id/order")) ?>">
        <?= App\Core\Csrf::field() . $revisionField ?>
        <input type="hidden" name="file_id" value="<?= e($doc['id'] ?? '') ?>">
        <div class="grid-2">
          <div><?= field('reference','Customer PO number',$doc['data']['number'] ?? '',['required'=>true,'maxlength'=>100]) ?></div>
          <div><?= field('po_date','PO date',$doc['data']['date'] ?? '',['type'=>'date','max'=>date('Y-m-d'),'required'=>true]) ?></div>
        </div>
        <label><input type="checkbox" name="verified" value="1" required> I verified the customer, products, quantities, rates, terms and delivery against this version.</label>
        <div class="form-actions"><button class="btn btn-primary">Submit PO for owner approval</button></div>
      </form>
    </section>
  <?php endif; ?>
</div>
