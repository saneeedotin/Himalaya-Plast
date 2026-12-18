<div class="page-head">
  <h1><?= e($title) ?></h1>
  <div class="head-actions">
    <?php if ($quotes): ?>
      <a class="btn" href="<?= e(url('/orders?status=PROFORMA_SENT')) ?>">Order proformas</a>
      <a class="btn btn-primary" href="<?= e(url('/enquiries')) ?>">Choose enquiry</a>
    <?php elseif (can('SalesOrders','create')): ?>
      <a class="btn btn-primary" href="<?= e(url('/enquiries/new')) ?>"><?= icon('plus') ?>New enquiry</a>
    <?php endif; ?>
  </div>
</div>
<form method="get" class="sales-search">
  <input type="search" name="q" aria-label="Search customer or reference" placeholder="Customer, contact or reference" value="<?= e($q) ?>">
  <button class="btn">Search</button>
  <?php if ($q !== ''): ?><a href="<?= e(url($quotes ? '/quotations' : '/enquiries')) ?>">Clear</a><?php endif; ?>
</form>
<section class="card flush sales-register">
<table class="table">
  <thead><tr><th><?= $quotes ? 'Quotation' : 'Enquiry' ?></th><th>Customer</th><th>Status</th>
    <th><?= $quotes ? 'Valid until' : 'Est. metres' ?></th><th>Delivery</th><th>Next step</th><th class="row-tools">Actions</th></tr></thead>
  <tbody>
  <?php foreach ($rows as $r): $id=$r['id']; ?>
    <tr>
      <td><a href="<?= e(url(($quotes ? '/quotations/' : '/enquiries/') . $id)) ?>"><?= e($quotes ? $r['quote_number'] . ' · v' . $r['revision'] : $r['enquiry_number']) ?></a>
        <br><small><?= e($quotes ? $r['enquiry_number'] : substr($r['created_at'],0,10)) ?></small></td>
      <td><?= e($r['customer']) ?><br><small><?= e($r['contact']) ?></small></td>
      <td><?= status_pill($r['stage']) ?></td>
      <td><?= e($quotes ? $r['valid_until'] : ($r['metres'] ? trim_zeros($r['metres']) : '—')) ?></td>
      <td><?= e($r['delivery_date'] ?? $r['requested_date'] ?? '—') ?></td>
      <td>
        <?php if ($r['order_id']): ?><a href="<?= e(url('/orders/' . $r['order_id'])) ?>"><?= e($r['order_number']) ?></a>
        <?php elseif ($r['revision']): ?><a href="<?= e(url('/quotations/' . $id)) ?>"><?= e(match ($r['stage']) {'SENT'=>'Review PO', 'EXPIRED'=>'Review expiry', default=>'View quote'}) ?> →</a>
        <?php elseif (can('SalesOrders','create')): ?><a href="<?= e(url("/quotations/$id/new")) ?>">Prepare quote →</a>
        <?php endif; ?>
      </td>
      <td class="row-tools">
        <?php if ($quotes): ?>
          <div class="row-actions">
            <a class="btn" href="<?= e(url("/quotations/$id")) ?>">View</a>
            <?php if (!$r['order_id'] && can('SalesOrders','create') && can('SalesOrders','update')): ?>
              <a class="btn row-edit" href="<?= e(url("/quotations/$id/new")) ?>"><?= $r['sent_at'] ? 'Revise' : 'Edit' ?></a>
            <?php endif; ?>
            <?php if (!$r['order_id'] && !$r['sent_at'] && can('SalesOrders','delete')): ?>
              <?= action_form("/quotations/$id/discard/" . $r['quote_number'],'Delete','Delete draft ' . $r['quote_number'] . '? Any previous version becomes current again.', 'btn row-delete') ?>
            <?php endif; ?>
          </div>
        <?php else: ?>
          <?= row_actions("/enquiries/$id",'SalesOrders',$r['enquiry_number'],!$r['revision'],!$r['revision']) ?>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="7" class="muted"><?= $q !== '' ? 'No matching results.' : ($quotes ? 'Choose an enquiry to prepare your first quotation.' : 'Record a customer requirement to start an enquiry.') ?></td></tr><?php endif; ?>
  </tbody>
</table>
</section>
