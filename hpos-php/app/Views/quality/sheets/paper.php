<?php
use App\Controllers\QcSheetController as Sheet;
$cols=Sheet::columns($fields);
$pad=max(count($rows),!empty($printing) ? 35 : 6);
?>
<div class="factory-scroll">
<article class="factory-sheet">
<?php foreach ([['DIE_NO'],['MFG_DATE','BATCH_NO','DTD','M_NO'],['PRODUCT_CODE','COLOUR','METRES'],['X1','X2','X3']] as $group):
    $visible=array_filter($group,static fn($k)=>$labels[$k]['visible']);
    if (!$visible) continue; ?>
  <div class="<?= $group[0]==='DIE_NO' ? 'factory-die' : 'factory-line' ?>">
    <?php foreach ($visible as $k):
      $label=strtoupper($labels[$k]['label']);
      if ($k==='METRES' && $label==='METRES') $label='MTRS'; ?>
      <span><b><?= e($label) ?><?= $k==='M_NO' ? '' : ':' ?></b> <span data-paper="<?= e(Sheet::HEADER[$k]) ?>"><?= e($ctl->headerValue($k,$s)) ?></span></span>
    <?php endforeach; ?>
  </div>
<?php endforeach; ?>
<table class="qc-grid">
  <thead><tr>
    <th><?= e(strtoupper($labels['SR_NO']['label'])) ?></th>
    <?php foreach ($cols as $f): ?><th><?= e(strtoupper($f ? $f['label'].($f['unit'] ? ' ('.$f['unit'].')' : '') : $labels['DATE_TIME']['label'])) ?></th><?php endforeach; ?>
    <th><?= e(strtoupper($labels['AUTHORISED']['label'])) ?></th>
  </tr></thead>
  <tbody>
    <?php for ($i=0;$i<$pad;$i++): $r=$rows[$i] ?? null; ?>
      <?php if ($r): $outs=explode(',',(string)$r['out_params']); ?>
      <tr<?= $r['is_void'] ? ' class="void"' : '' ?>>
        <td><?= e(Sheet::serial($r)) ?></td>
        <?php foreach ($cols as $f): ?>
          <?php if (!$f): ?><td title="<?= e($r['measured_at']) ?>"><?= e(substr($r['measured_at'],0,10)===$s['mfg_date'] ? substr($r['measured_at'],11,5) : substr($r['measured_at'],0,16)) ?></td>
          <?php else: ?><td<?= in_array($f['code'],$outs,true) ? ' class="out"' : '' ?>><?= e(Sheet::cell($f,$values[$r['id']][$f['code']] ?? null)) ?></td><?php endif; ?>
        <?php endforeach; ?>
        <td title="<?= e($r['authorised_name']) ?>"><?= e($r['supervisor'] ?: $r['authorised_name']) ?></td>
      </tr>
      <?php else: $example=!empty($preview) && !$i; ?>
      <tr class="factory-empty">
        <td><?php if ($example): ?><span data-paper="first">R-<?= e(str_pad((string)$row['first'],2,'0',STR_PAD_LEFT)) ?></span><?php endif; ?></td>
        <?php foreach ($cols as $_): ?><td></td><?php endforeach; ?>
        <td><?php if ($example): ?><span data-paper="supervisor"><?= e($row['supervisor']) ?></span><?php endif; ?></td>
      </tr>
      <?php endif; ?>
    <?php endfor; ?>
  </tbody>
</table>
<div class="factory-end">
  <strong><?php if (!empty($s['start_serial']) && $count): ?><?= $count ?> × <?= e(trim_zeros(fmt_num($s['metres'],3))) ?> = <?= e(trim_zeros(fmt_num($total,3))) ?> m<?php endif; ?></strong>
  <b><?= e(strtoupper($labels['FOOTER']['label'])) ?></b>
</div>
</article>
</div>
