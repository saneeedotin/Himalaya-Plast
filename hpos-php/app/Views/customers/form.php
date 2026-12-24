<?php /** @var ?array $customer @var array $row @var ?string $error */
$isNew = $customer === null; ?>
<h1><?= $isNew ? 'New customer' : 'Edit customer' ?></h1>
<section class="card card-narrow">
  <?php if (!empty($error)): ?><div class="alert alert-error" role="alert"><?= e($error) ?></div><?php endif; ?>
  <form method="post" action="<?= e(url($isNew ? '/customers' : '/customers/' . $customer['id'])) ?>">
    <?= App\Core\Csrf::field() ?>
    <?= field('name', 'Name', $row['name'] ?? '', ['required' => true, 'maxlength' => 190]) ?>
    <?= field('gstin', 'GSTIN', $row['gstin'] ?? '', ['maxlength' => 15, 'hint' => 'Optional. Decides CGST+SGST or IGST on invoices.']) ?>
    <?= field('email', 'Email', $row['email'] ?? '', ['type' => 'email', 'maxlength' => 190]) ?>
    <?= field('phone', 'Phone', $row['phone'] ?? '', ['type' => 'tel', 'maxlength' => 40]) ?>
    <h2>Billing</h2>
    <?= field('billing_address', 'Billing address', $row['billing_address'] ?? '', ['maxlength'=>255]) ?>
    <?= field('place_state', 'Place of supply (state code)', $row['place_state'] ?? '', ['maxlength'=>2,'hint'=>'Enter two digits if different from the GSTIN state or if the customer has no GSTIN.']) ?>
    <?= select_field('credit_days', 'Payment terms', $row['credit_days'] ?? '', [0=>'Advance',30=>'30 days',45=>'45 days',80=>'80 days'], ['blank'=>'Company default']) ?>
    <?= field('credit_limit', 'Credit limit (₹)', $row['credit_limit'] ?? '', ['type'=>'number','step'=>'0.01','min'=>'0','hint'=>'Leave blank for no limit. The customer page flags balances above this amount.']) ?>
    <div class="form-actions">
      <button class="btn btn-primary" type="submit">Save</button>
      <a class="btn" href="<?= e(url($isNew ? '/customers' : '/customers/' . $customer['id'])) ?>">Cancel</a>
    </div>
  </form>
</section>
