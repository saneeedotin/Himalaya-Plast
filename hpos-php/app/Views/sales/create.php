<?php $sources = ['WhatsApp','Phone','Email','Visit','Referral','Other']; ?>
<div class="page-head"><h1><?= e($title) ?></h1>
  <?php if (can('Customers','create')): ?><a class="btn" href="<?= e(url('/customers/new')) ?>">Add customer</a><?php endif; ?>
</div>
<section class="card">
  <?php if (!empty($error)): ?><p class="alert alert-error" role="alert"><?= e($error) ?></p><?php endif; ?>
  <form method="post" action="<?= e(url(empty($id) ? '/enquiries' : '/enquiries/' . $id)) ?>">
    <?= App\Core\Csrf::field() ?>
    <h2>Customer and contact</h2>
    <div class="grid-2">
      <div><?= select_field('customer_id','Customer',$row['customer_id'] ?? '',$customers,['blank'=>'Choose customer','required'=>true]) ?></div>
      <div><?= field('contact','Contact person, phone or email',$row['contact'] ?? '',['required'=>true,'maxlength'=>190]) ?></div>
      <div><?= select_field('channel','Source',$row['channel'] ?? '',array_combine($sources,$sources),['required'=>true,'blank'=>'Choose source']) ?></div>
    </div>
    <h2>Requirement</h2>
    <?= textarea_field('requirement','Product and specifications',$row['requirement'] ?? '',['required'=>true,'maxlength'=>1500,'hint'=>'Include the profile, side, colour and any special instructions.']) ?>
    <div class="grid-2">
      <div><?= field('metres','Estimated metres',$row['metres'] ?? '',['type'=>'number','min'=>'0.001','step'=>'0.001']) ?></div>
      <div><?= field('requested_date','Requested delivery',$row['requested_date'] ?? '',['type'=>'date']) ?></div>
    </div>
    <div class="form-actions">
      <?php if (empty($id)): ?><button class="btn btn-primary" name="next" value="quote">Save and prepare quotation</button><?php endif; ?>
      <button class="btn">Save enquiry</button>
      <a class="btn" href="<?= e(url('/enquiries')) ?>">Cancel</a></div>
  </form>
</section>
