<div class="no-print"><p><button class="btn btn-primary" type="button" data-print>Print or save as PDF</button> <a href="<?= e(url('/quality/sheets/' . $s['id'])) ?>">Back</a></p></div>
<div class="paper qc-paper">
  <?php $printing=true; require __DIR__.'/paper.php'; ?>
</div>
