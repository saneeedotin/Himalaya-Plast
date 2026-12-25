<?php /**
 * @var array $order @var list<array> $lines @var list<array> $material @var bool $hasDeficit
 * @var list<array> $workOrders @var list<array> $jobCards @var list<array> $reservations
 * @var list<array> $deliveries @var list<array> $cartons @var list<array> $qc @var list<array> $invoices @var bool $editable
 */
$id = $order['id'];
$canUpdate = can('SalesOrders', 'update');
$missingBoms = array_column(array_filter($lines, static fn (array $line): bool => !empty($line['missing_bom'])), null, 'item_id');
$started = (float) $order['produced_qty'] > 0; ?>
<div class="page-head">
  <h1><?= e($order['order_number']) ?> <?= order_status_pill($order + $po) ?><?= (int) $order['is_overdue'] === 1 ? ' ' . pill('Overdue', 'fail') : '' ?></h1>
  <div class="head-actions">
    <?php if ($editable && $canUpdate): ?><a class="btn" href="<?= e(url("/orders/$id/edit")) ?>">Edit</a><?php endif; ?>
    <?php if (!$po['revision'] && in_array($order['status'], ['DRAFT', 'PROFORMA_SENT', 'CANCELLED'], true) && can('SalesOrders', 'delete')): ?>
      <?= action_form("/orders/$id/delete", 'Delete', 'Delete this order?', 'btn btn-danger') ?>
    <?php endif; ?>
    <a class="btn" href="<?= e(url('/orders')) ?>">All orders</a>
  </div>
</div>

<?php require __DIR__ . '/journey.php'; ?>
<section class="card">
  <dl class="facts">
    <div><dt>Customer</dt><dd><?php if ($order['customer_id']): ?><a href="<?= e(url('/customers/' . $order['customer_id'])) ?>"><?= e($order['customer_name']) ?></a><?php else: ?><?= e($order['customer_name']) ?><?php endif; ?></dd></div>
    <div><dt>GSTIN</dt><dd><?= e($order['customer_gstin'] ?: '-') ?></dd></div>
    <?php if ($order['agreed_days']!==null): ?><div><dt>Payment terms</dt><dd><?= $order['agreed_days'] ? (int)$order['agreed_days'].' days from invoice' : 'Advance' ?></dd></div><?php endif; ?>
    <?php if (!empty($order['reserved_advance']) && $order['reserved_advance']>0): ?>
      <div><dt>Advance available for this order</dt><dd>₹<?= e(fmt_num($order['reserved_advance'])) ?></dd></div>
    <?php endif; ?>
    <div><dt>Order date</dt><dd><?= e(fmt_dt($order['transaction_date'])) ?></dd></div>
    <div><dt>Delivery by</dt><dd><?= e(fmt_date($order['delivery_date'])) ?></dd></div>
    <div><dt>Customer channel</dt><dd><?= e(App\Controllers\OrderController::APPROVAL[$order['approval_method']] ?? $order['approval_method']) ?></dd></div>
    <div><dt>Total</dt><dd><?= e(fmt_num($order['total_amount'])) ?></dd></div>
    <?php if ($order['confirmed_at']): ?><div><dt>Released</dt><dd><?= e(fmt_dt($order['confirmed_at'])) ?> by <?= e($order['confirmed_by_name']) ?></dd></div><?php endif; ?>
    <?php if ($order['proforma_ref']): ?><div><dt>Proforma</dt><dd><?= e($order['proforma_ref']) ?></dd></div><?php endif; ?>
  </dl>
  <?php if (!empty($projection)): $p = $projection; ?>
    <p class="delivery-check"><strong>Delivery check</strong> <?= health_pill($p['health']) ?>
      <?php if ($p['basis'] !== 'DONE'): ?>
        Production can finish about <strong><?= e(fmt_date($p['projected_finish'])) ?></strong>; earliest realistic delivery <strong><?= e(fmt_date($p['suggested_delivery'])) ?></strong>
        (<?= (int) $p['slack_days'] >= 0 ? (int) $p['slack_days'] . ' day' . ((int) $p['slack_days'] === 1 ? '' : 's') . ' spare' : abs((int) $p['slack_days']) . ' day' . (abs((int) $p['slack_days']) === 1 ? '' : 's') . ' late' ?> against the date above).
      <?php endif; ?>
      <span class="muted"><?= e(projection_reason($p)) ?> This is advice from the order history and the planning board; the delivery date is yours to set.</span></p>
  <?php endif; ?>
  <?php if ($order['notes']): ?><p class="notes"><?= nl2br(e($order['notes'])) ?></p><?php endif; ?>
</section>

<h2>Items</h2>
<div class="card flush">
<table class="table">
  <thead><tr><th>Item</th><th>Unit</th><th class="num">Quantity</th><th class="num">Rate</th><th class="num">Amount</th></tr></thead>
  <tbody>
  <?php foreach ($lines as $l): ?>
    <tr><td><?= e($l['code']) ?> <?= e($l['name']) ?></td><td><?= e($l['uom']) ?></td><td class="num"><?= e(fmt_num($l['qty'], 3)) ?></td><td class="num"><?= e(fmt_num($l['rate'])) ?></td><td class="num"><?= e(fmt_num($l['amount'])) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
  <tfoot><tr><td colspan="4" class="num">Total</td><td class="num"><?= e(fmt_num($order['total_amount'])) ?></td></tr></tfoot>
</table>
</div>

<details class="record-group" <?= (!$started || $missingBoms) ? 'open' : '' ?>><summary>Raw material check</summary>
<?php if ($hasDeficit && $editable): ?>
  <p class="muted">There is not enough raw material to start production. You can still submit the PO for approval.</p>
<?php endif; ?>
<?php if ($missingBoms): ?>
  <div class="alert alert-error" role="alert">
    <p>These products need a bill of materials with at least one ingredient before production can be released.</p>
    <ul>
      <?php foreach ($missingBoms as $line): ?>
        <li><?= e($line['code'] . ' ' . $line['name']) ?>
          <?php if ($line['default_bom_id'] && can('BOMs', 'update')): ?>
            <a href="<?= e(url('/boms/' . $line['default_bom_id'] . '/edit')) ?>">Add ingredients</a>
          <?php elseif (!$line['default_bom_id'] && can('BOMs', 'create')): ?>
            <a href="<?= e(url('/boms/new?item=' . rawurlencode($line['item_id']))) ?>">Create bill of materials</a>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
  </div>
<?php elseif (!$material): ?>
  <p class="muted">There are no raw materials to reserve for this order.</p>
<?php endif; ?>
<?php if ($material): ?>
<div class="card flush">
<table class="table">
  <thead><tr><th>Raw material</th><th class="num">Needed</th><th class="num">In stock</th><th class="num">Reserved for others</th><th class="num">Unreserved</th><th class="num">Short by</th><th>Status</th></tr></thead>
  <tbody>
  <?php foreach ($material as $m): ?>
    <tr>
      <td><?= e($m['rm_code']) ?> <?= e($m['rm_name']) ?></td>
      <td class="num"><?= e(fmt_num($m['required_qty'])) ?> <?= e($m['rm_uom']) ?></td>
      <td class="num"><?= e(fmt_num($m['physical_stock'])) ?></td>
      <td class="num"><?= e(fmt_num($m['reserved_stock'])) ?></td>
      <td class="num"><?= e(fmt_num($m['available_stock'])) ?></td>
      <td class="num"><?= (float) $m['deficit_qty'] > 0 ? e(trim_zeros(fmt_num($m['deficit_qty'], 3))) : '' ?></td>
      <td><?= status_pill($m['status']) ?><?php if ($m['status'] === 'DEFICIT' && isset($incoming[$m['rm_item_id']])): $in = $incoming[$m['rm_item_id']]; ?>
        <br><span class="muted"><?= e(fmt_num($in['incoming_qty'], 0)) ?> on order<?= $in['po_number'] ? ' (' . e($in['po_number']) . ')' : '' ?><?= (float) $in['incoming_qty'] >= (float) $m['deficit_qty'] ? ': covers the shortage once received' : '' ?></span>
      <?php endif; ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>

</details>
<?php if ($canUpdate && !$jobCards && !$deliveries && !$started && in_array($order['status'], ['DRAFT', 'PROFORMA_SENT', 'PO_APPROVED', 'PLANNED', 'CONFIRMED'], true)): ?>
  <div class="form-actions">
    <form method="post" action="<?= e(url("/orders/$id/status")) ?>" class="inline" data-confirm="Cancel this order? Reserved material is released.">
      <?= App\Core\Csrf::field() ?><input type="hidden" name="status" value="CANCELLED">
      <button class="btn btn-danger" type="submit">Cancel order</button>
    </form>
  </div>
<?php endif; ?>

<?php if ($workOrders): ?>
<h2>Work orders</h2>
<div class="card flush">
<table class="table">
  <thead><tr><th>Work order</th><th>Item</th><th>Status</th><th>Batch</th><th class="num">Planned</th><th class="num">Produced</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($workOrders as $w): ?>
    <tr><td><?php if (can('WorkOrders', 'read')): ?><a href="<?= e(url('/work-orders/' . $w['id'])) ?>"><?= e($w['work_order_number']) ?></a><?php else: ?><?= e($w['work_order_number']) ?><?php endif; ?></td><td><?= e($w['fg_code']) ?> <?= e($w['fg_name']) ?></td><td><?= status_pill($w['status']) ?></td><td><?= e($w['fg_batch_number']) ?></td><td class="num"><?= e(fmt_num($w['planned_qty'], 0)) ?></td><td class="num"><?= e(fmt_num($w['produced_qty'], 0)) ?></td>
      <td class="actions"><?php if ($w['fg_batch_number'] && can('QC', 'create')): ?><a href="<?= e(url('/quality/new?batch=' . rawurlencode($w['fg_batch_number']))) ?>">Inspect</a><?php endif; ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>

<?php if ($jobCards): ?>
<h2>Job cards</h2>
<div class="card flush">
<table class="table">
  <thead><tr><th>Line</th><th>Status</th><th>Operator</th><th>Die</th><th>Started</th><th class="num">Good</th><th class="num">Scrap</th><th>Cartons</th><th>Actions</th></tr></thead>
  <tbody>
  <?php foreach ($jobCards as $j): ?>
    <tr><td><?= e($j['workstation_code']) ?></td><td><?= status_pill($j['status']) ?></td><td><?= e($j['operator_name']) ?></td><td><?= e($j['die_code']) ?></td><td><?= e(fmt_dt($j['started_at'])) ?></td><td class="num"><?= e(fmt_num($j['good_qty'], 3)) ?></td><td class="num"><?= e(fmt_num($j['scrap_qty'], 3)) ?></td>
      <td><?= (int)$j['cartons'] ?> · <?= e(trim_zeros($j['boxed'])) ?> m</td>
      <td><?php if (can('Production')): ?><a class="btn" href="<?= e(url('/job-cards/'.$j['job_card_id'].'/run')) ?>">Production run</a><?php endif; ?></td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>

<?php if ($reservations): ?>
<details class="record-group"><summary>Reserved material</summary>
<div class="card flush">
<table class="table">
  <thead><tr><th>Raw material</th><th class="num">Quantity</th><th>Status</th></tr></thead>
  <tbody>
  <?php foreach ($reservations as $r): ?>
    <tr><td><?= e($r['code']) ?> <?= e($r['name']) ?></td><td class="num"><?= e(fmt_num($r['quantity'], 3)) ?> <?= e($r['uom']) ?></td><td><?= status_pill($r['status']) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
</details>
<?php endif; ?>

<?php if (can('Dispatch', 'create') && in_array($order['status'], ['IN_PRODUCTION', 'READY_TO_DISPATCH', 'DISPATCH_PREP', 'CONFIRMED', 'APPROVED'], true)): ?>
  <p><a class="btn" href="<?= e(url('/packing/' . $id)) ?>">Pack this order</a></p>
<?php endif; ?>
<?php if ($deliveries || $cartons): ?>
<h2>Dispatch</h2>
<div class="card flush">
<table class="table">
  <thead><tr><th>Delivery note</th><th>Status</th><th>Transporter</th><th>Vehicle</th><th>LR</th><th>Dispatched</th></tr></thead>
  <tbody>
  <?php foreach ($deliveries as $d): ?>
    <tr><td><a href="<?= e(url('/dispatch/'.$d['id'])) ?>"><?= e($d['dn_number']) ?></a></td><td><?= status_pill($d['status']) ?></td><td><?= e($d['transporter_name']) ?></td><td><?= e($d['vehicle_number']) ?></td><td><?= e($d['lr_number']) ?></td><td><?= e(fmt_dt($d['dispatched_at'])) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<div id="cartons"><?= register_pages('/orders/'.$id,$page,$cartons,'#cartons') ?></div>
<?php if ($cartons): ?>
<details class="record-group" <?= $page>1 ? 'open' : '' ?>><summary>Carton history · <?= (int)$order['cartons_total'] ?></summary>
<div class="card flush">
<table class="table">
  <thead><tr><th>Carton</th><th>Batch</th><th class="num">Quantity</th><th>Scanned</th></tr></thead>
  <tbody>
  <?php foreach (array_slice($cartons,0,100) as $c): ?>
    <tr><td><?= e($c['carton_code']) ?></td><td><?= e($c['batch_number']) ?></td><td class="num"><?= e(fmt_num($c['quantity'], 3)) ?></td><td><?= (int) $c['scanned'] === 1 ? e(fmt_dt($c['scanned_at'])) . ' ' . e($c['scanned_by_name']) : '' ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
</details>
<?php endif; ?>
<?php endif; ?>

<?php if ($qc && can('QC', 'read')): ?>
<h2>Quality reports</h2>
<div class="card flush">
<table class="table">
  <thead><tr><th>Report</th><th>Batch</th><th>Result</th><th>Inspector</th><th>When</th></tr></thead>
  <tbody>
  <?php foreach ($qc as $q): ?>
    <tr><td><a href="<?= e(url('/quality/'.$q['id'])) ?>"><?= e($q['report_number']) ?></a></td><td><?= e($q['batch_number']) ?></td><td><?= qc_badge($q['status']) ?></td><td><?= e($q['inspector_name']) ?></td><td><?= e(fmt_dt($q['inspected_at'])) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>

<?php if ($collections && !$invoices): ?>
<h2>BookKeeper follow-up</h2>
<section class="card">
  <?php foreach ($collections as $entry): ?>
    <p><strong><?= e($entry['invoice_no'] ?: 'Invoice needed') ?></strong> · <?= e($entry['state']) ?>
    <?php if ($entry['total'] !== null): ?> · Billed ₹<?= fmt_num($entry['total']) ?> · Due <?= e(fmt_date($entry['due_date'])) ?>
      <?= $entry['balance'] === null ? ' · Balance unverified' : ' · Outstanding ₹'.fmt_num($entry['balance']) ?>
    <?php endif; ?></p>
  <?php endforeach; ?>
  <a class="btn" href="<?= e(url('/collections?order='.$id)) ?>">View payment history</a>
</section>
<?php endif; ?>
<?php if ($invoices): ?>
<div class="journey-head"><h2>Invoices</h2><a href="<?= e(url('/collections?order='.$id)) ?>">View payment history</a></div>
<div class="card flush">
<table class="table">
  <thead><tr><th>Invoice</th><th>Status</th><th>Due</th><th class="num">Total</th><th class="num">Outstanding</th></tr></thead>
  <tbody>
  <?php foreach ($invoices as $i): ?>
    <tr><td><a href="<?= e(url('/invoices/'.$i['id'])) ?>"><?= e($i['invoice_number']) ?></a></td><td><?= status_pill($i['status']) ?></td><td><?= e(fmt_date($i['due_date'])) ?></td><td class="num"><?= e(fmt_num($i['total_amount'])) ?></td><td class="num"><?= e(fmt_num($i['outstanding'])) ?></td></tr>
  <?php endforeach; ?>
  </tbody>
</table>
</div>
<?php endif; ?>

<?php if ($order['archive_owner'] && can('SalesOrders','delete') && !$invoices && !$deliveries && !$workOrders
    && in_array($order['status'],['DRAFT','CANCELLED','DISPATCHED','COMPLETED'],true)): ?>
<details class="record-group" <?= $order['archive_reason'] ? 'open' : '' ?>>
  <summary><?= $order['archive_reason'] ? 'Archived test order' : 'Test data' ?></summary>
  <form method="post" action="<?= e(url("/orders/$id/training")) ?>" class="inline-form">
    <?= App\Core\Csrf::field() ?>
    <?php if ($order['archive_reason']): ?>
      <p><?= e($order['archive_reason']) ?></p><button class="btn" name="action" value="restore">Restore order</button>
    <?php else: ?>
      <?= field('reason','Why is this a test order?','',['required'=>true,'maxlength'=>255]) ?>
      <button class="btn" name="action" value="archive">Archive test order</button>
    <?php endif; ?>
  </form>
</details>
<?php endif; ?>
<h2 id="order-history">Order history</h2>
<?= register_pages('/orders/'.$id,$historyPage,$events,'#order-history','history') ?>
<section class="card">
  <ol class="order-history">
    <?php foreach (array_slice($events,0,100) as $event):
      $label = ['CREATED'=>'Draft created','EDITED'=>'Draft edited','PROFORMA_SENT'=>'Quotation recorded',
        'SUBMIT'=>'PO submitted','APPROVE'=>'PO approved','REJECT'=>'PO rejected','RETURN'=>'Returned to Sales','REOPEN'=>'Approval withdrawn',
        'PLAN'=>'Production planned','RELEASED'=>'Released to production','CANCELLED'=>'Order cancelled'][$event['action']] ?? $event['action']; ?>
      <li><strong><?= e($label) ?></strong><span><?= e($event['detail']) ?></span>
        <small><?= $event['name'] ? e($event['name']) . ' · ' : '' ?><?= e(fmt_dt($event['created_at'])) ?></small></li>
    <?php endforeach; ?>
    <?php if (!$po['has_creation'] && count($events)<=100): ?>
      <li>Existing order · Earlier decisions were not recorded<small><?= e(fmt_dt($order['transaction_date'])) ?></small></li>
    <?php endif; ?>
  </ol>
</section>
