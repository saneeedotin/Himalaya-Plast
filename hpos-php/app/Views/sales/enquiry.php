<div class="page-head">
  <h1><?= e($enquiry['enquiry_number']) ?> <?= status_pill($enquiry['stage']) ?></h1>
  <div class="head-actions">
    <a class="btn" href="<?= e(url('/enquiries')) ?>">All enquiries</a>
    <?php if ($enquiry['order_id']): ?><a class="btn btn-primary" href="<?= e(url('/orders/' . $enquiry['order_id'])) ?>"><?= e($enquiry['order_number']) ?> →</a>
    <?php elseif ($quote): ?><a class="btn btn-primary" href="<?= e(url("/quotations/$id")) ?>">View latest quotation</a>
    <?php elseif (can('SalesOrders','create')): ?><a class="btn btn-primary" href="<?= e(url("/quotations/$id/new")) ?>">Prepare quotation</a><?php endif; ?>
  </div>
</div>
<section class="card">
  <div class="journey-head">
    <div><small>01 · Customer enquiry</small><h2><?= e($enquiry['customer']) ?></h2></div>
    <span class="po-number"><?= e($enquiry['channel']) ?></span>
  </div>
  <p><?= e($enquiry['contact']) ?></p>
  <p><?= nl2br(e($enquiry['requirement'])) ?></p>
  <p><b><?= $enquiry['metres'] ? e(trim_zeros($enquiry['metres'])) . ' m' : 'Quantity open' ?></b> · Requested delivery <?= e(fmt_date($enquiry['requested_date']) ?: 'to confirm') ?></p>
  <small class="muted">Recorded by <?= e($enquiry['creator']) ?> · <?= e(fmt_dt($enquiry['created_at'])) ?></small>
</section>
<?php if ($versions): ?>
<h2>Quotation history</h2>
<section class="card flush">
  <?php foreach ($versions as $v): ?>
    <a class="po-task" href="<?= e(url("/quotations/$id?v=" . $v['revision'])) ?>">
      <span><?= e($v['quote_number']) ?> · v<?= (int)$v['revision'] ?><small><?= e($v['author']) ?> · <?= e(fmt_dt($v['created_at'])) ?></small></span>
      <span><?= $v['sent_at'] ? 'Sent ' . e(fmt_dt($v['sent_at'])) : 'Draft' ?></span>
      <strong>₹<?= e(fmt_num($v['total'])) ?> →</strong>
    </a>
  <?php endforeach; ?>
</section>
<?php endif; ?>
