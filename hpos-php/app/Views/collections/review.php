<?php $v = static fn($key)=>$values[$key] ?? ''; $amount=['type'=>'number','min'=>'0','step'=>'0.01']; ?>
<div class="page-head"><h1><?= $old ? 'Update collection' : 'Review invoice' ?></h1>
<a class="btn" href="<?= e(url('/collections')) ?>">All collections</a></div>
<?php if (!empty($error)): ?><div class="alert alert-error" role="alert"><?= e($error) ?></div><?php endif; ?>
<form method="get" class="form-actions" action="<?= e(url('/collections/review')) ?>">
  <input type="hidden" name="file" value="<?= e($file) ?>">
  <input name="search" value="<?= e($search) ?>" placeholder="Order, customer, PO or invoice" aria-label="Search dispatched orders">
  <button class="btn">Search orders</button><span>Up to 50 results plus document matches</span>
</form>
<?php if ($file): ?>
<section class="card po-document">
  <h2><?= e($filename) ?></h2>
  <a href="<?= e(url('/collections/'.$file.'/original')) ?>">Download original</a>
  <?php if ($existing): ?>
    <details><summary>Apply this document to an existing invoice</summary>
      <?php foreach ($existing as $i): ?>
        <p><a href="<?= e(url('/collections/review?file='.$file.'&entry='.$i['entry_id'])) ?>"><?= e($i['invoice_no'].' · '.$i['order_number'].' · '.$i['customer_name']) ?></a></p>
      <?php endforeach; ?>
    </details>
  <?php endif; ?>
  <?php foreach ($parsed['warnings'] ?? [] as $warning): ?><p class="alert alert-error"><?= e($warning) ?></p><?php endforeach; ?>
  <?php foreach ($parsed['pages'] ?? [] as $page=>$text): ?><details><summary>Extracted text · Page <?= $page+1 ?></summary><pre><?= e($text) ?></pre></details><?php endforeach; ?>
</section>
<?php endif; ?>
<?php if (!$options): ?>
<section class="card"><?= $search ? 'No matching dispatched orders.' : 'No dispatched orders yet. You can return to the document after dispatch.' ?></section>
<?php else: ?>
<form method="post" class="card" action="<?= e(url('/collections')) ?>">
  <?= App\Core\Csrf::field() ?>
  <input type="hidden" name="file" value="<?= e($file) ?>">
  <input type="hidden" name="previous" value="<?= e($v('previous')) ?>">
  <?php if ($old): ?>
    <input type="hidden" name="order_id" value="<?= e($old['id']) ?>">
    <h2><?= e($options[$old['id']]) ?></h2>
    <p>Previously recorded · <?= e($old['invoice_no']) ?> · Billed ₹<?= fmt_num($old['total']) ?> · Received <?= $old['received']===null ? 'unverified' : '₹'.fmt_num($old['received']) ?></p>
  <?php else: ?>
    <?= select_field('order_id','Dispatched order',$v('order_id'),$options,['required'=>true,'blank'=>'Choose the order and buyer']) ?>
  <?php endif; ?>
  <div class="grid-2">
    <div><?= field('invoice_no','Invoice number',$v('invoice_no'),['required'=>true,'maxlength'=>100]) ?></div>
    <div><?= field('total','Billed including tax (₹)',$v('total'),$amount+['required'=>true]) ?></div>
    <div><?= field('invoice_date','Invoice date',$v('invoice_date'),['type'=>'date','max'=>date('Y-m-d'),'required'=>true]) ?></div>
    <div><?= field('due_date','Payment due',$v('due_date'),['type'=>'date','required'=>true]) ?></div>
  </div>
  <h2>Payment evidence</h2>
  <p class="muted">Enter the total collected to date. Leave it blank if unknown. Enter zero only for confirmed non-payment.</p>
  <div class="grid-2">
    <div><?= field('received','Total received to date (₹)',$v('received'),$amount) ?></div>
    <div><?= field('received_on','Latest payment date',$v('received_on'),['type'=>'date','max'=>date('Y-m-d')]) ?></div>
  </div>
  <?= field('reference_no','Receipt or bank reference',$v('reference_no'),['maxlength'=>120]) ?>
  <?= field('reason','Evidence or reason for correction',$v('reason'),['required'=>true,'maxlength'=>500]) ?>
  <?php if ($old && !$file): ?><label><input type="checkbox" name="void" value="1"> Void this invoice link and retain its history</label><?php endif; ?>
  <label><input type="checkbox" name="verified" value="1" required> I checked the buyer, invoice, order and payment evidence.</label>
  <div class="form-actions"><button class="btn btn-primary">Confirm follow-up</button></div>
</form>
<?php endif; ?>
