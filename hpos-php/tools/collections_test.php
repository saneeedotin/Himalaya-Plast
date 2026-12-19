<?php
declare(strict_types=1);
use App\Core\Db;
use App\Core\Config;
use App\Core\AppError;
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__).'/app/bootstrap.php';
if (!preg_match('/_(scratch|test)$/D',Config::get('db.name'))) exit(2);
$pdo=Db::pdo();
$owner=$pdo->query('SELECT user_id FROM workflow_owner')->fetchColumn();
$order=$pdo->query('SELECT id FROM v_collection_orders LIMIT 1')->fetchColumn();
if (!$order || !$owner) throw new RuntimeException('Run scenario_test.php first');
$counts=fn()=>$pdo->query('SELECT (SELECT COUNT(*) FROM sales_invoices), (SELECT COUNT(*) FROM payment_entries), (SELECT COUNT(*) FROM gl_vouchers), (SELECT COUNT(*) FROM gl_entries)')->fetch();
$before=$counts();
$n=0;
function verify($ok,$label) {
    global $n;
    if (!$ok) throw new RuntimeException($label);
    echo "[PASS] $label\n"; ++$n;
}
function denied($fn,$label) {
    try { $fn(); } catch(AppError $e) {verify(true,$label);return;}
    verify(false,$label);
}
$tag='BK-'.bin2hex(random_bytes(4));
$upload=fn()=>Db::row('sp_collection_upload',[$owner,'bill.pdf','application/pdf',$tag,'{}']);
$file=$upload()['id'];
verify($file===$upload()['id'],'repeat upload reuses evidence');
$save=fn($prev,$amount,$fid=null,$void=0,$actor=null)=>Db::call('sp_collection_save',[$actor??$owner,$order,$prev,$fid,$tag,'2025-01-01','2025-01-10',100,$amount,null,'UTR','Verified against receipt',$void]);
$current=fn()=>array_values(array_filter(Db::rows('sp_collection_list',[$owner,$order]),fn($r)=>$r['invoice_no']===$tag))[0]??null;
denied(fn()=>$save(null,10,null,0,'00000000-0000-0000-0000-000000000000'),'non-owner blocked');
$save(null,null,$file);
$r=$current();
verify($r['balance']===null && $r['state']==='Unverified','invoice alone leaves balance unknown');
verify($r['days_late']>0,'unverified overdue reminder');
denied(fn()=>$save(null,10),'duplicate invoice blocked');
denied(fn()=>$save($r['entry_id'],120),'overpayment blocked');
denied(fn()=>$save($r['entry_id'],10,$file),'same evidence cannot post twice');
$save($r['entry_id'],40);
denied(fn()=>$save($r['entry_id'],60),'stale correction blocked');
$r=$current();
verify($r['state']==='Part paid' && (float)$r['balance']===60.0,'partial payment balance');
$save($r['entry_id'],100);
$r=$current();
verify($r['state']==='Paid' && $r['days_late']===null,'paid clears reminder');
$save($r['entry_id'],0);
$r=$current();
verify($r['state']==='Unpaid' && $r['days_late']>0,'reversal reopens follow-up');
$save($r['entry_id'],0,null,1);
verify(!$current() && $upload()['order_id']===$order,'void retains original evidence');
verify($counts()===$before,'no accounting records duplicated');
echo "$n passed, 0 failed\n";
