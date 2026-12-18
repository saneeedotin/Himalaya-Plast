<?php /** @var list<array> $invoices @var ?string $status */
$statuses = App\Controllers\InvoiceController::STATUSES; ?>
<div class="page-head">
  <h1>Purchase invoices</h1>
  <div class="head-actions">
    <a class="btn" href="<?= e(url('/payables')) ?>">Payables</a>
    <?php if (can('Accounts', 'create')): ?><a class="btn btn-primary" href="<?= e(url('/purchase-invoices/new')) ?>">New supplier bill</a><?php endif; ?>
  </div>
</div>
<nav class="tabs" aria-label="Status">
  <a href="<?= e(url('/purchase-invoices')) ?>"<?= $status === null ? ' class="active" aria-current="page"' : '' ?>>All</a>
  <?php foreach ($statuses as $k => $label): ?>
    <a href="<?= e(url('/purchase-invoices?status=' . $k)) ?>"<?= $status === $k ? ' class="active" aria-current="page"' : '' ?>><?= e($label) ?></a>
  <?php endforeach; ?>
</nav>
<div class="card flush">
<table class="table">
  <thead><tr><th>Bill</th><th>Supplier</th><th>Date</th><th>Due</th><th>Status</th><th class="num">Total</th><th class="num">Outstanding</th><th class="row-tools">Actions</th></tr></thead>
  <tbody>
  <?php foreach ($invoices as $i): ?>
    <tr>
      <td><a href="<?= e(url('/purchase-invoices/' . $i['id'])) ?>"><?= e($i['invoice_number']) ?></a></td>
      <td><?= e($i['supplier_name']) ?></td>
      <td><?= e(substr((string) $i['invoice_date'], 0, 10)) ?></td>
      <td><?= e(substr((string) $i['due_date'], 0, 10)) ?></td>
      <td><?= status_pill($i['status']) ?></td>
      <td class="num"><?= e(fmt_num($i['total_amount'])) ?></td>
      <td class="num"><?= e(fmt_num($i['outstanding'])) ?></td>
      <td class="row-tools"><?= row_actions('/purchase-invoices/' . $i['id'], 'Accounts', $i['invoice_number'], false, false, extra:can('Accounts','delete') && in_array($i['status'],['DRAFT','UNPAID'],true) ? action_form('/purchase-invoices/' . $i['id'] . '/cancel','Cancel bill','Cancel this bill?', 'btn row-delete') : '') ?></td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$invoices): ?><tr><td colspan="8" class="muted">No supplier bills.</td></tr><?php endif; ?>
  </tbody>
</table>
</div>
