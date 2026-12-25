<?php /** @var list<array> $payments */
$modes = App\Controllers\PaymentController::MODES; ?>
<div class="page-head">
  <h1>Payments</h1>
  <?php if (can('Accounts', 'create')): ?><a class="btn btn-primary" href="<?= e(url('/payments/new')) ?>">Record payment</a><?php endif; ?>
</div>
<div class="card flush">
<table class="table">
  <thead><tr><th>Payment</th><th>Date</th><th>Party</th><th>Invoice</th><th>Mode</th><th>Reference</th><th>Status</th><th class="num">Amount</th><th class="row-tools">Actions</th></tr></thead>
  <tbody>
  <?php foreach ($payments as $p): ?>
    <tr>
      <td id="payment-<?= e($p['id']) ?>"><?= e($p['payment_number']) ?></td>
      <td><?= e(fmt_date($p['payment_date'])) ?></td>
      <td><?= e($p['party_name']) ?> <small class="muted"><?= $p['party_type'] === 'CUSTOMER' ? 'in' : 'out' ?></small></td>
      <td>
        <?php if (!empty($p['advance_order_number'])): ?>
          <strong><?= e($p['advance_order_number']) ?></strong><br>
        <?php endif; ?>
        <?= e($p['sales_invoice_number'] ?: $p['purchase_invoice_number'] ?: $p['allocations'] ?: (!empty($p['advance_order_id']) ? 'Reserved for order' : 'On account')) ?>
        <?php if ($p['remaining']>0): $choices=$open[!empty($p['advance_order_id']) ? 'order-'.$p['advance_order_id'] : ($p['customer_id'] ?: $p['supplier_id'])] ?? []; ?>
          <br><strong>Advance ₹<?= fmt_num($p['remaining']) ?></strong>
          <?php if ($choices && can('Accounts','update')): ?>
            <details><summary>Apply advance</summary>
              <form method="post" action="<?= e(url('/payments/'.$p['id'].'/apply')) ?>">
                <?= App\Core\Csrf::field() ?>
                <label>Open invoice
                  <select name="invoice_id" required>
                    <option value="">Choose…</option>
                    <?php foreach ($choices as $id=>$label): ?><option value="<?= e($id) ?>"><?= e($label) ?></option><?php endforeach; ?>
                  </select>
                </label>
                <button class="btn">Apply up to the balance</button>
              </form>
            </details>
          <?php endif; ?>
        <?php endif; ?>
      </td>
      <td><?= e($modes[$p['mode_of_payment']] ?? $p['mode_of_payment']) ?></td>
      <td><?= e($p['reference_number']) ?></td>
      <td><?= status_pill($p['status']) ?></td>
      <td class="num"><?= e(fmt_num($p['amount'])) ?></td>
      <td class="actions">
        <?php if ($p['status'] === 'DRAFT' && can('Accounts', 'update')): ?><?= action_form('/payments/' . $p['id'] . '/submit', 'Post', null, 'btn') ?><?php endif; ?>
        <?php if ($p['status'] !== 'CANCELLED' && can('Accounts', 'delete')): ?><?= action_form('/payments/' . $p['id'] . '/cancel', 'Cancel', 'Cancel this payment?', 'btn row-delete') ?><?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$payments): ?><tr><td colspan="9" class="muted">No payments yet.</td></tr><?php endif; ?>
  </tbody>
</table>
</div>
