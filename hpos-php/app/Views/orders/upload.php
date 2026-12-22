<?php
$manualPath = can('SalesOrders','update') ? '/orders/new?po=1' : '/orders/new';
if ($orderId) $manualPath = '/orders/' . $orderId;
if ($quoteId) $manualPath = "/quotations/$quoteId?v=$revision";
?>
<div class="page-head">
  <h1>Upload customer PO</h1>
  <a class="btn" href="<?= e(url($manualPath)) ?>">Enter manually</a>
</div>
<section class="card">
  <h2><?= $quoteId ? 'Compare a PO with your quotation' : ($orderId ? 'Compare a PO with your order' : 'Start an order from a document') ?></h2>
  <p>Choose a purchase order PDF or a photo, or paste a screenshot. HPOS reads the file locally.</p>
  <form method="post" action="<?= e(url('/customer-pos')) ?>" enctype="multipart/form-data" id="po-upload">
    <?= App\Core\Csrf::field() ?>
    <input type="hidden" name="order_id" value="<?= e($orderId) ?>">
    <input type="hidden" name="quote_id" value="<?= e($quoteId) ?>">
    <input type="hidden" name="revision" value="<?= $revision ?>">
    <label for="document">Customer purchase order</label>
    <input type="file" id="document" name="document" required accept="application/pdf,image/jpeg,image/png,image/webp">
    <p class="muted">PDF, JPEG, PNG or WebP · Up to 2 MiB · Automatic reading for up to 8 pages</p>
    <div class="form-actions"><button class="btn btn-primary">Read purchase order</button></div>
    <p role="status" id="po-progress"></p>
  </form>
  <p>Review the details before sending them for owner approval. No materials are reserved at this step.</p>
</section>
<script src="<?= e(asset('js/po-upload.js')) ?>" defer></script>
