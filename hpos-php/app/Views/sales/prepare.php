<?php
$line = static function (array $l, array $items): void { ?>
  <div class="order-line quote-line">
    <div><?= select_field('item_id[]','Product',$l['item_id'] ?? '',$items,['required'=>true,'blank'=>'Choose product','empty'=>['/items/new','Add a product']]) ?></div>
    <div><?= field('specification[]','Profile, side, colour and specifications',$l['specification'] ?? '',['required'=>true,'maxlength'=>500]) ?></div>
    <div><?= field('qty[]','Metres',trim_zeros($l['qty'] ?? ''),['type'=>'number','step'=>'0.001','min'=>'0.001','required'=>true]) ?></div>
    <div><?= field('rate[]','₹ per metre',trim_zeros($l['rate'] ?? ''),['type'=>'number','step'=>'0.01','min'=>'0.01','required'=>true]) ?></div>
    <button class="btn btn-quiet" type="button" data-remove-row>Remove</button>
  </div>
<?php }; ?>
<div class="page-head">
  <h1><?= e($title) ?></h1>
  <a href="<?= e(url("/enquiries/$id")) ?>"><?= e($enquiry['enquiry_number']) ?></a>
</div>
<section class="card">
  <div class="journey-head"><h2><?= e($enquiry['customer']) ?></h2><span class="po-number">Version <?= (int)$enquiry['revision']+1 ?></span></div>
  <p><?= nl2br(e($enquiry['requirement'])) ?></p>
  <?php if ($quote): ?><p class="muted">Saving a revision keeps previous versions in history. Only the latest sent version can become an order.</p><?php endif; ?>
  <?php if (!empty($error)): ?><p class="alert alert-error" role="alert"><?= e($error) ?></p><?php endif; ?>
  <form method="post" action="<?= e(url("/quotations/$id")) ?>">
    <?= App\Core\Csrf::field() ?>
    <input type="hidden" name="revision" value="<?= (int)($row['revision'] ?? $enquiry['revision']) ?>">
    <div id="quote-lines">
      <?php foreach ($lines ?: [['qty'=>$enquiry['metres']]] as $l) $line($l,$items); ?>
    </div>
    <template id="quote-line-template"><?php $line([],$items); ?></template>
    <button type="button" class="btn" data-add-row="quote-line-template" data-target="quote-lines">Add product</button>
    <div class="grid-2">
      <div><?= field('delivery_date','Proposed delivery',$row['delivery_date'] ?? '',['type'=>'date','required'=>true]) ?></div>
      <div><?= field('valid_until','Quotation valid until',$row['valid_until'] ?? '',['type'=>'date','required'=>true]) ?></div>
    </div>
    <?= field('terms','Payment and delivery terms',$row['terms'] ?? '',['required'=>true,'maxlength'=>1000]) ?>
    <div class="form-actions">
      <button class="btn btn-primary"><?= $quote ? 'Save new version' : 'Save quotation' ?></button>
      <a class="btn" href="<?= e(url("/enquiries/$id")) ?>">Cancel</a>
    </div>
  </form>
</section>
