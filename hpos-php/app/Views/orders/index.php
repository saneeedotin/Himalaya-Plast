<?php /** @var list<array> $orders @var ?string $status @var list<string> $statuses */ ?>
<div class="page-head">
  <h1>Sales orders<?= ($_GET['booked'] ?? '')==='today' ? ' · Booked today' : '' ?></h1>
  <?php if (can('SalesOrders', 'create')): ?><div class="head-actions"><a class="btn" href="<?= e(url('/orders/new')) ?>">New order</a>
    <?php if (can('SalesOrders','update')): ?><a class="btn" href="<?= e(url('/orders/new?po=1')) ?>">Enter customer PO</a><?php endif; ?>
    <a class="btn btn-primary" href="<?= e(url('/customer-pos/new')) ?>">Upload customer PO</a></div><?php endif; ?>
</div>
<nav class="tabs" aria-label="Status">
  <a href="<?= e(url('/orders')) ?>"<?= $status === null ? ' class="active" aria-current="page"' : '' ?>>All</a>
  <?php foreach ($statuses as $s): ?>
    <a href="<?= e(url('/orders?status=' . $s)) ?>"<?= $status === $s ? ' class="active" aria-current="page"' : '' ?>><?= e(ucfirst(strtolower(str_replace('_', ' ', $s)))) ?></a>
  <?php endforeach; ?>
</nav>
<div class="card flush">
<table class="table order-register">
  <thead><tr><th>Order</th><th>Customer</th><th>Status</th><th>Delivery</th><th class="num">Items</th><th class="num">Total</th><th class="num">Produced</th><th class="num">Cartons loaded</th><th class="row-tools">Actions</th></tr></thead>
  <tbody>
  <?php foreach ($orders as $o): ?>
    <tr>
      <td><a href="<?= e(url('/orders/' . $o['id'])) ?>"><?= e($o['order_number']) ?></a>
        <?php if (!empty($o['po_number'])): ?><br><small><?= e($o['po_number']) ?></small><?php endif; ?></td>
      <td><?= e($o['customer_name']) ?><small class="compact-order"><?= (int)$o['line_count'] === 1 ? '1 item' : (int)$o['line_count'] . ' items' ?> · ₹<?= e(fmt_num($o['total_amount'])) ?></small></td>
      <td><?= order_status_pill($o) ?></td>
      <td><?= e(fmt_date($o['delivery_date'])) ?> <?= (int) $o['is_overdue'] === 1 ? pill('Overdue', 'fail') : '' ?>
        <?php
          $progress = [];
          if ((float)$o['planned_qty'] > 0) $progress[] = trim_zeros(fmt_num($o['produced_qty'],3)) . ' / ' . trim_zeros(fmt_num($o['planned_qty'],3)) . ' m';
          if ((int)$o['cartons_total'] > 0) $progress[] = (int)$o['cartons_scanned'] . '/' . (int)$o['cartons_total'] . ' cartons';
          if ($progress): ?><small class="compact-order"><?= e(implode(' · ', $progress)) ?></small><?php endif; ?>
      </td>
      <td class="num"><?= (int) $o['line_count'] ?></td>
      <td class="num"><?= e(fmt_num($o['total_amount'])) ?></td>
      <td class="num"><?= (float) $o['planned_qty'] > 0 ? e(fmt_num($o['produced_qty'], 0) . ' / ' . fmt_num($o['planned_qty'], 0)) : '' ?></td>
      <td class="num"><?= (int) $o['cartons_total'] > 0 ? e($o['cartons_scanned'] . ' / ' . $o['cartons_total']) : '' ?></td>
      <td class="row-tools"><?php
        $path = '/orders/' . $o['id'];
        $open = in_array($o['status'], ['DRAFT','PROFORMA_SENT'], true);
        $canDelete = empty($o['po_number']) && ($open || $o['status'] === 'CANCELLED');
        $review = in_array($o['status'],['PENDING_APPROVAL','PO_APPROVED'],true) && !empty($o['is_owner']) && can('SalesOrders','update');
        $extra = $review ? '<button type="button" class="btn row-edit" data-edit-po="' . e($o['id']) . '">Edit</button>' : '';
        if (in_array($o['status'],['PO_APPROVED','PLANNED'],true) && can('WorkOrders','read')) {
            $extra .= '<a class="btn row-edit" href="' . e(url('/planning/orders/' . $o['id'])) . '">' . ($o['status']==='PLANNED' ? 'Edit plan' : 'Plan') . '</a>';
        }
        if ($o['archived']) echo '<a class="btn" href="'.e(url($path)).'">Review archive</a>';
        else echo row_actions($path, 'SalesOrders', $o['order_number'], $open, $canDelete, extra:$extra);
        if ($review): ?>
          <dialog id="edit-po-<?= e($o['id']) ?>" class="edit-po">
            <h2>Edit <?= e($o['order_number']) ?></h2>
            <p>Return this PO to draft first. The original stays in history and the revised PO will need your approval again.</p>
            <form method="post" action="<?= e(url($path . '/step')) ?>">
              <?= App\Core\Csrf::field() ?>
              <input type="hidden" name="step" value="<?= $o['status']==='PO_APPROVED' ? 'REOPEN' : 'RETURN' ?>">
              <input type="hidden" name="edit_after_return" value="1">
              <input type="hidden" name="revision" value="<?= (int)$o['revision'] ?>">
              <label>Reason for correction<input name="reason" required maxlength="500"></label>
              <div class="form-actions"><button type="button" class="btn" data-close-dialog>Cancel</button>
                <button class="btn btn-primary">Return and edit</button></div>
            </form>
          </dialog>
        <?php elseif (!$extra && !$open && !$canDelete): ?>
          <small><?= $o['status'] === 'PENDING_APPROVAL' ? 'Owner review' : 'History protected' ?></small>
        <?php endif; ?></td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$orders): ?><tr><td colspan="9" class="muted">No orders<?= $status ? ' with this status' : ' yet' ?>.</td></tr><?php endif; ?>
  </tbody>
</table>
</div>
