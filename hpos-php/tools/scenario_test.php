<?php
declare(strict_types=1);

/**
 * End-to-end scenario against the stored procedures:
 *   buy raw material -> order -> confirm (hard gate) -> produce -> QC -> pack and scan -> invoice -> pay
 * plus the failure cases (oversell, negative stock, double scan, posted-invoice edits, append-only
 * ledger, permissions).
 *
 *   php tools/scenario_test.php
 *   php tools/scenario_test.php --carton-scale   (seal 1,929 cartons on one run)
 *   php tools/scenario_test.php --carton-browser (seed carton_smoke.cjs)
 *
 * Writes test rows with random codes. Refuses to run unless the database name ends in _scratch or _test.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\AppError;
use App\Core\Auth;
use App\Core\Config;
use App\Core\Db;
use App\Core\Push;

$dbName = (string) Config::get('db.name');
if (!preg_match('/_(scratch|test)$/', $dbName)) {
    fwrite(STDERR, "Refusing to run against '$dbName'. Use a database ending in _scratch or _test.\n");
    exit(2);
}

$pass = 0;
$fail = 0;

function report(bool $good, string $label, string $detail = ''): void
{
    global $pass, $fail;
    $good ? $pass++ : $fail++;
    printf("[%s] %s%s\n", $good ? 'PASS' : 'FAIL', $label, $detail !== '' ? "  ($detail)" : '');
}

function check(string $label, bool $cond, string $detail = ''): void
{
    report($cond, $label, $cond ? '' : $detail);
}

/** Runs $fn; returns its value, or null after reporting a FAIL when it throws. */
function step(string $label, callable $fn): mixed
{
    try {
        $v = $fn();
        report(true, $label);
        return $v;
    } catch (Throwable $e) {
        report(false, $label, $e->getMessage());
        return null;
    }
}

/** Expects $fn to fail with a message containing $needle. */
function refuses(string $label, callable $fn, string $needle): void
{
    try {
        $fn();
        report(false, $label, 'expected an error, call succeeded');
    } catch (Throwable $e) {
        $hit = stripos($e->getMessage(), $needle) !== false;
        report($hit, $label, $hit ? '' : 'got: ' . $e->getMessage());
    }
}

function one(string $sql, array $args = []): mixed
{
    $st = Db::pdo()->prepare($sql);
    $st->execute($args);
    return $st->fetchColumn();
}

function num(mixed $v): float
{
    return round((float) $v, 3);
}

function stock(string $itemId): float
{
    return num(one('SELECT COALESCE(physical_stock, 0) FROM v_stock_balance WHERE item_id = ?', [$itemId]) ?: 0);
}

$tag = strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
$ip = '127.0.0.1';

echo "== Setup\n";
$devAdmin = is_file(__DIR__ . '/../config/dev-admin.txt') ? trim((string) (file(__DIR__ . '/../config/dev-admin.txt')[0] ?? '')) : '';
$admin = one('SELECT id FROM users WHERE email = ?', [$devAdmin !== '' ? $devAdmin : 'admin@himalayaplast.local']);
check('seeded admin exists', is_string($admin) && $admin !== '');
if (!$admin) {
    exit(1);
}

$supplier = step('create supplier', fn () => Db::callOut('sp_supplier_save', [$admin, null, "Test Supplier $tag", null, null, null, 'ACTIVE'])[0]);
$gstin = '24' . strtoupper(substr(bin2hex(random_bytes(8)), 0, 13));
$customer = step('create customer (GSTIN state 24)', fn () => Db::callOut('sp_customer_save', [$admin, null, "Test Customer $tag", $gstin, null, null])[0]);
$rm = step('create raw material', fn () => Db::callOut('sp_item_save', [$admin, null, "RM-$tag", "Compound $tag", 'RAW_MATERIAL', 'KG', null, 100, 0, null])[0]);
$fg = step('create finished good', fn () => Db::callOut('sp_item_save', [$admin, null, "FG-$tag", "Dripper $tag", 'FINISHED_GOODS', 'M', null, 30, 0, null])[0]);
$ws = step('create workstation', fn () => Db::callOut('sp_workstation_save', [$admin, null, "WS-$tag", "Line $tag", 500, 'IDLE'])[0]);
$bom = step('create BOM (5 kg per 100 m, 2.5% scrap)', fn () => Db::callOut('sp_bom_save', [
    $admin, null, "BOM $tag", $fg, 100, 0.025, json_encode([['rmItemId' => $rm, 'qtyPerUnit' => 5]]),
])[0]);
if (!$supplier || !$customer || !$rm || !$fg || !$ws || !$bom) {
    echo "Setup failed, stopping.\n";
    exit(1);
}

echo "\n== Buy 30 kg raw material\n";
$po = step('create PO', fn () => Db::callOut('sp_po_create', [$admin, $supplier, 'scenario', json_encode([['itemId' => $rm, 'qty' => 30, 'rate' => 100]])])[0]);
step('receive PO', fn () => Db::call('sp_po_receive', [$admin, $po]));
check('raw material stock is 30', stock($rm) === 30.0, 'got ' . stock($rm));

echo "\n== Orders and the hard gate\n";
$due = date('Y-m-d H:i:s', strtotime('+7 days'));

echo "\n== Enquiry to quoted PO\n";
$quoteDue = substr($due, 0, 10);
$enquire = fn() => Db::row('sp_enquiry_create', [$admin,$customer,'Sales contact','Email','Black profile',50,$quoteDue])['id'];
$enquiry = step('open customer enquiry', $enquire);
refuses('duplicate open enquiry', $enquire, 'identical open enquiry');
$optional = fn()=>Db::row('sp_enquiry_create',[$admin,$customer,'Sales contact','Phone','Trial profile',null,null]);
step('optional enquiry quantity and date', $optional);
refuses('blank optional fields still detect duplicates', $optional, 'identical open enquiry');
refuses('short phone in enquiry contact',fn()=>Db::row('sp_enquiry_create',[$admin,$customer,'123','Phone','Trial profile',null,null]),'phone digits');
refuses('invalid phone', fn()=>Db::callOut('sp_customer_save',[$admin,null,'Bad phone',null,null,'12abc']),'phone digits');
refuses('future PO date',fn()=>Db::row('sp_quote_order',[$admin,$enquiry,1,"Q-$tag",date('Y-m-d',strtotime('+1 day')),null]),'future');
$saveQuote = fn($id,$v,$rate) => Db::row('sp_quote_save', [$admin,$id,$v,$quoteDue,$quoteDue,'30 days',
    json_encode([['item_id'=>$fg,'specification'=>'Black, left','qty'=>30,'rate'=>$rate],
                 ['item_id'=>$fg,'specification'=>'Black, right','qty'=>20,'rate'=>20]])]);
$convert = fn($id,$v) => Db::row('sp_quote_order', [$admin,$id,$v,"Q-$tag",date('Y-m-d'),null])['id'];
refuses('reject fractional paise', fn() => $saveQuote($enquiry,0,'1.234'), 'two decimals');
step('save first quotation', fn() => $saveQuote($enquiry,0,15));
refuses('cannot convert unsent draft', fn() => $convert($enquiry,1), 'latest sent');
step('record first version sent', fn() => Db::call('sp_quote_sent',[$admin,$enquiry,1]));
refuses('cannot record sent twice', fn() => Db::call('sp_quote_sent',[$admin,$enquiry,1]), 'latest unexpired');
step('revise quoted rates', fn() => $saveQuote($enquiry,1,'16.25'));
refuses('stale revision must not replace latest', fn() => $saveQuote($enquiry,1,1), 'has changed');
$earlier = Db::call('sp_pipeline_detail',[$admin,$enquiry,1]);
check('original rate and both versions retained', count($earlier[1])===2 && num($earlier[2][0]['rate'])===15.0);
step('record second version sent', fn() => Db::call('sp_quote_sent',[$admin,$enquiry,2]));
refuses('cannot convert superseded quotation', fn() => $convert($enquiry,1), 'latest sent');
$converted = step('only latest quotation creates order', fn() => $convert($enquiry,2));
check('priced order awaits approval', one('SELECT status FROM sales_orders WHERE id=?',[$converted])==='PENDING_APPROVAL'
    && num(one('SELECT total_amount FROM sales_orders WHERE id=?',[$converted]))===887.5);
check('no stock committed by quotation', !one('SELECT COUNT(*) FROM stock_reservations WHERE sales_order_id=?',[$converted]));
refuses('cannot create second order', fn() => $convert($enquiry,2), 'latest sent');
refuses('cannot revise converted quotation', fn() => $saveQuote($enquiry,2,2), 'has changed');
$repeat = $enquire();
$saveQuote($repeat,0,20);
Db::call('sp_quote_sent',[$admin,$repeat,1]);
refuses('duplicate PO on a repeat enquiry', fn() => $convert($repeat,1), 'already linked');
check('failed conversion leaves enquiry open', one('SELECT order_id FROM sales_enquiries WHERE id=?',[$repeat])===null);
$noBom = step('create a finished good without a BOM', fn () => Db::callOut('sp_item_save', [
    $admin, null, "NO-BOM-$tag", "Unconfigured product $tag", 'FINISHED_GOODS', 'M', null, 0, 0, null,
])[0]);
$mixed = step('create a mixed order with one unconfigured line', fn () => Db::callOut('sp_sales_order_create', [
    $admin, $customer, null, $gstin, $due, 'WHATSAPP', null,
    json_encode([['itemId' => $fg, 'qty' => 5, 'rate' => 40], ['itemId' => $noBom, 'qty' => 5, 'rate' => 40]]),
])[0]);
$planOrder = static function (string $order) use ($admin): void {
    Db::call('sp_order_step', [$admin,$order,'SUBMIT',"PO-$order",date('Y-m-d'),null,0,null]);
    Db::call('sp_order_step', [$admin,$order,'APPROVE',null,null,null,1,null]);
    Db::call('sp_order_step', [$admin,$order,'PLAN','Normal',null,null,1,'Extruder one tomorrow']);
};
refuses('draft cannot be released directly', fn () => Db::call('sp_sales_order_confirm', [$admin,$mixed,null,null]), 'Owner approval');
refuses('draft cannot be released by setting status', fn () => Db::call('sp_sales_order_set_status', [$admin,$mixed,'CONFIRMED',null,null]), 'Invalid order status');
refuses('draft cannot have linked work orders', fn () => Db::callOut('sp_work_order_create', [$admin,$mixed,$fg,5,null]), 'Release the sales order');
$inventory = fn() => Db::row('sp_item_get',[$admin,$rm]);
check('draft and pending POs leave stock available',num($inventory()['available_stock'])===30.0);
Db::call('sp_order_step',[$admin,$mixed,'SUBMIT',"PO-$mixed",date('Y-m-d'),null,0,null]);
Db::call('sp_order_step',[$admin,$mixed,'APPROVE',null,null,null,1,null]);
check('approval deducts known recipe needs from available stock only',
    num($inventory()['po_demand'])===0.256 && num($inventory()['available_stock'])===29.744 && stock($rm)===30.0);
Db::call('sp_order_step',[$admin,$mixed,'REOPEN',null,null,null,1,'Check missing recipe']);
check('withdrawal frees the PO demand',num($inventory()['available_stock'])===30.0);
Db::call('sp_order_step',[$admin,$mixed,'SUBMIT',"PO-$mixed",date('Y-m-d'),null,1,null]);
Db::call('sp_order_step',[$admin,$mixed,'APPROVE',null,null,null,2,null]);
Db::call('sp_order_step',[$admin,$mixed,'PLAN','Normal',null,null,2,'Extruder one tomorrow']);
check('planning keeps the same deduction',num($inventory()['available_stock'])===29.744);
refuses('a mixed order cannot confirm with a missing BOM', fn () => Db::call('sp_sales_order_confirm', [$admin, $mixed, 'WHATSAPP', null]), "NO-BOM-$tag");
check('the blocked order has no work orders or reservations',
    one('SELECT status FROM sales_orders WHERE id = ?', [$mixed]) === 'PLANNED'
    && (int) one('SELECT COUNT(*) FROM work_orders WHERE sales_order_id = ?', [$mixed]) === 0
    && (int) one('SELECT COUNT(*) FROM stock_reservations WHERE sales_order_id = ?', [$mixed]) === 0);

$manualWo = step('create a manual work order for the unconfigured product', fn () => Db::callOut('sp_work_order_create', [$admin, null, $noBom, 5, null])[0]);
$manualJob = step('create its job card', fn () => Db::callOut('sp_job_card_create', [$admin, $manualWo, $ws, null, null])[0]);
refuses('production cannot post output without a BOM', fn () => Db::call('sp_production_log', [$admin, $manualJob, 'METERS', 5]), "bill of materials");
check('blocked output creates no stock or production', stock($noBom) === 0.0
    && num(one('SELECT produced_qty FROM work_orders WHERE id = ?', [$manualWo])) === 0.0);

$legacyBom = Db::pdo()->prepare('INSERT INTO boms (name, fg_item_id, output_qty) VALUES (?, ?, 100)');
$legacyBom->execute(["Legacy empty BOM $tag", $noBom]);
refuses('a legacy BOM with no ingredients also blocks confirmation', fn () => Db::call('sp_sales_order_confirm', [$admin, $mixed, 'WHATSAPP', null]), "NO-BOM-$tag");

// 500 m needs 5 * (500/100) / (1 - 0.025) = 25.641 kg
$orderA = step('create order A (500 m @ 40)', fn () => Db::callOut('sp_sales_order_create', [
    $admin, $customer, null, $gstin, $due, 'WHATSAPP', null, json_encode([['itemId' => $fg, 'qty' => 500, 'rate' => 40]]),
])[0]);
$orderB = step('create order B (500 m @ 40)', fn () => Db::callOut('sp_sales_order_create', [
    $admin, $customer, null, $gstin, $due, 'WHATSAPP', null, json_encode([['itemId' => $fg, 'qty' => 500, 'rate' => 40]]),
])[0]);

Db::call('sp_sales_order_set_status',[$admin,$mixed,'CANCELLED',null,null]);
check('cancelling a plan restores availability',num($inventory()['available_stock'])===30.0);
$planOrder($orderA);
check('stock and item screens agree on planned demand',
    num(array_column(Db::rows('sp_inventory_status',[$admin]),'available_stock','item_id')[$rm])===4.359
    && num(array_column(Db::rows('sp_item_list',[$admin,'RAW_MATERIAL']),'available_stock','id')[$rm])===4.359);
$planOrder($orderB);
check('overlapping approved orders show full demand and zero available',
    num($inventory()['po_demand'])===51.282 && num($inventory()['available_stock'])===0.0);
check('owner approval and planning do not reserve stock', (int)one('SELECT COUNT(*) FROM stock_reservations WHERE sales_order_id=?', [$orderA]) === 0);
$check = Db::rows('sp_check_material_availability', [$admin, $orderA]);
check('material check says A is covered', ($check[0]['status'] ?? '') !== 'DEFICIT', json_encode($check[0] ?? null));

$conf = step('confirm order A', fn () => Db::row('sp_sales_order_confirm', [$admin, $orderA, 'WHATSAPP', null]));
check('order A is CONFIRMED', ($conf['status'] ?? '') === 'CONFIRMED', (string) ($conf['status'] ?? 'no row'));
$wo = one('SELECT id FROM work_orders WHERE sales_order_id = ?', [$orderA]);
check('confirm created one work order', is_string($wo) && $wo !== '');
check('confirm reserved 25.64 kg', abs(num(one("SELECT SUM(quantity) FROM stock_reservations WHERE sales_order_id = ? AND status = 'RESERVED'", [$orderA])) - 25.641) < 0.01);

check('release replaces PO demand with the same reservation exactly once',
    num($inventory()['po_demand'])===25.641 && num($inventory()['reserved_stock'])===25.641 && stock($rm)===30.0);
$freeJobWo = step('create an unrelated work order for the same product', fn () => Db::callOut('sp_work_order_create', [$admin, null, $fg, 100, null])[0]);
$freeJob = step('create its job card', fn () => Db::callOut('sp_job_card_create', [$admin, $freeJobWo, $ws, null, null])[0]);
refuses('unrelated production cannot use material reserved for order A',
    fn () => Db::call('sp_production_log', [$admin, $freeJob, 'METERS', 100]), 'reservations for other orders');
check('rejected consumption leaves raw and finished stock unchanged', stock($rm) === 30.0 && stock($fg) === 0.0);

refuses('OVERSELL: confirming order B is refused', fn () => Db::call('sp_sales_order_confirm', [$admin, $orderB, 'WHATSAPP', null]), 'Strict Hard Gate');
check('order B retains its plan and approval during shortage', one('SELECT status FROM sales_orders WHERE id = ?', [$orderB]) === 'PLANNED');
refuses('no arbitrary shortage vendor',fn()=>Db::callOut('sp_shortage_draft',[$admin,$orderB,null]),'Choose an active supplier');
$shortPo = step('shortage PO for order B', fn () => Db::callOut('sp_shortage_draft', [$admin, $orderB,$supplier])[0]);
check('shortage PO is DRAFT', $shortPo && one('SELECT status FROM purchase_orders WHERE id = ?', [$shortPo]) === 'DRAFT');
refuses('linked draft prevents repeat buying', fn()=>Db::callOut('sp_po_create_for_shortage',[$admin,$orderB]),'No uncovered');

echo "\n== Production\n";
$jc = step('create job card', fn () => Db::callOut('sp_job_card_create', [$admin, $wo, $ws, null, null])[0]);
step('activate job card', fn () => Db::call('sp_job_card_set_status', [$admin, $jc, 'ACTIVE']));
step('log 200 m', fn () => Db::call('sp_production_log', [$admin, $jc, 'METERS', 200]));
step('log 300 m', fn () => Db::call('sp_production_log', [$admin, $jc, 'METERS', 300]));
check('finished goods stock is 500 m', stock($fg) === 500.0, 'got ' . stock($fg));
check('raw material left is about 4.36 kg', abs(stock($rm) - 4.36) < 0.02, 'got ' . stock($rm));
check('order A is IN_PRODUCTION', one('SELECT status FROM sales_orders WHERE id = ?', [$orderA]) === 'IN_PRODUCTION');
check('work order produced 500 m', num(one('SELECT produced_qty FROM work_orders WHERE id = ?', [$wo])) === 500.0);
refuses('NEGATIVE STOCK: 1000 m more is refused', fn () => Db::call('sp_production_log', [$admin, $jc, 'METERS', 1000]), 'Negative Stock');
check('refused log changed nothing', stock($rm) > 4.3 && stock($fg) === 500.0);
step('log 3 kg of scrap', fn () => Db::call('sp_production_log', [$admin, $jc, 'SCRAP', 3]));
check('scrap in kg does not take finished-goods metres out of stock', stock($fg) === 500.0, 'got ' . stock($fg));
check('the scrap is kept on the job card', num(one('SELECT scrap_qty FROM job_cards WHERE id = ?', [$jc])) === 3.0);

echo "== Stock adjustment\n";
$rmBefore = stock($rm);
$adj = step('adjust IN: 40 kg opening stock', fn () => Db::callOut('sp_stock_adjust', [$admin, $rm, 'IN', 40, 'OPENING', 'opening count', $ip]));
check('adjusting IN adds the stock in a BATCH-ADJ lot', is_array($adj) && str_starts_with((string) $adj[0], 'BATCH-ADJ-') && abs(stock($rm) - ($rmBefore + 40)) < 0.001, 'got ' . stock($rm));
step('adjust OUT: 2 kg damaged', fn () => Db::callOut('sp_stock_adjust', [$admin, $rm, 'OUT', 2, 'DAMAGE', 'wet bag', $ip]));
check('adjusting OUT takes the stock out', abs(stock($rm) - ($rmBefore + 38)) < 0.001, 'got ' . stock($rm));
check('the ledger has one ADJUSTMENT_IN and one ADJUSTMENT_OUT', (int) one("SELECT COUNT(*) FROM stock_ledger_entries WHERE item_id = ? AND movement_type IN ('ADJUSTMENT_IN','ADJUSTMENT_OUT')", [$rm]) === 2);
refuses('cannot remove more than the free stock', fn () => Db::callOut('sp_stock_adjust', [$admin, $rm, 'OUT', 100000, 'COUNT', null, $ip]), 'free to remove');
refuses('a quantity of zero is refused', fn () => Db::callOut('sp_stock_adjust', [$admin, $rm, 'IN', 0, 'OPENING', null, $ip]), 'above zero');
refuses('reason Other needs a note', fn () => Db::callOut('sp_stock_adjust', [$admin, $rm, 'IN', 1, 'OTHER', '', $ip]), 'Describe the reason');
refuses('an unknown reason is refused', fn () => Db::callOut('sp_stock_adjust', [$admin, $rm, 'IN', 1, 'WHIM', null, $ip]), 'reason');
refuses('an unknown item is refused', fn () => Db::callOut('sp_stock_adjust', [$admin, '00000000-0000-0000-0000-000000000000', 'IN', 1, 'OPENING', null, $ip]), 'Item not found');

echo "\n== Quality\n";
$fgBatch = (string) one('SELECT fg_batch_number FROM work_orders WHERE id = ?', [$wo]);
check('production named an FG batch on the work order', $fgBatch !== '', 'empty');
check('FG batch holds 500 m', num(one('SELECT quantity FROM batches WHERE batch_number = ?', [$fgBatch])) === 500.0);
$fgBatchId = one('SELECT id FROM batches WHERE batch_number = ?', [$fgBatch]);
$pack = fn ($quantity) => Db::callOut('sp_delivery_note_create_and_pack', [
    $admin, $orderA, null, json_encode([['batchId' => $fgBatchId, 'cartonCount' => 1, 'qtyPerCarton' => $quantity]]),
])[0];
refuses('old count-only form cannot bypass verification',fn()=>$pack(10),'verified packing');
$makeBox=fn($rev,$length,$code)=>Db::row('sp_run_carton',[$admin,$jc,$rev,$code,$length,5.205,null,null])['serial'];
$boxItem=Db::callOut('sp_item_save',[$admin,null,"BOX-$tag",'Box','PACKAGING','Nos',null,5,0,null])[0];
$tape=Db::callOut('sp_item_save',[$admin,null,"TAPE-$tag",'Tape','PACKAGING','Roll',null,40,0,null])[0];
$configure=fn($material,$qty)=>Db::call('sp_carton_material_save',[$admin,$fg,$material,$qty]);
$configure($boxItem,1);
$configure($tape,0.025);
refuses('BOM cannot charge for a box twice',fn()=>Db::callOut('sp_bom_save',[$admin,null,'Duplicate packaging',$fg,1,0,
    json_encode([['rmItemId'=>$boxItem,'qtyPerUnit'=>1]])]),'carton material');
refuses('changing tape units would invalidate packaging',fn()=>Db::callOut('sp_item_save',[$admin,$tape,"TAPE-$tag",'Tape','PACKAGING','Meter',null,40,0,null]),'stock unit');
Db::row('sp_stock_receive_rm_bag',[$admin,null,"BOX-$tag",10]);
check('receive packaging directly into stock',stock($boxItem)===10.0);
Db::call('sp_carton_standard_save',[$admin,$fg,150,5.205]);
refuses('per-product size enforced',fn()=>$makeBox(0,151,'R-36'),'carton size');
refuses('oversized carton specification rejected',fn()=>Db::call('sp_carton_standard_save',[$admin,$fg,60000,5]),'900');
refuses('missing tape rolls back the entire carton',fn()=>$makeBox(0,150,'R-36'),'Insufficient packaging');
check('no box lost on rollback',stock($boxItem)===10.0);
Db::callOut('sp_stock_adjust',[$admin,$tape,'IN',1,'OPENING','packaging test',$ip]);
$a1=step('record first production carton',fn()=>$makeBox(0,150,'R-36'));
$a2=step('record second production carton',fn()=>$makeBox(1,150,'R-37'));
check('two cartons use two boxes and fractional tape',stock($boxItem)===8.0 && stock($tape)===0.95);
$verify=fn($code,$m,$kg=5.205,$action='PACK',$reason=null)=>Db::row('sp_packing_check',[$admin,$orderA,$code,$m,$kg,$action,$reason]);
$seal=fn($count,$storage=null,$split=null)=>Db::callOut('sp_packing_finish',[$admin,$orderA,$count,$storage,$split])[0];
refuses('packing is blocked until QC passes the batch',fn()=>$verify($a1,150),'QC must pass');
check('failed packing creates no delivery note', (int) one('SELECT COUNT(*) FROM delivery_notes WHERE sales_order_id = ?', [$orderA]) === 0);
$readings = ['PIN'=>'4.02','WIDTH'=>'12.04','LEG'=>'1.5','WEIGHT'=>'75.2','FITTING'=>'OK'];
$inspect = function($job,$decision,$values,$note='',$serial=null,$row=null,$rev=null,$actor=null) use ($admin) {
    $batch=one('SELECT batch_id FROM v_run_summary WHERE job_card_id=?',[$job]);
    $rev ??= one('SELECT revision FROM v_qc_batches WHERE batch_id=?',[$batch]);
    return Db::callOut('sp_qc_decide',[$actor ?? $admin,$batch,$rev,$job,$serial,$row,5,json_encode((object)$values),$decision,$note])[0];
};
step('QC pass', fn () => $inspect($jc,'PASS',$readings));
check('QC report stored for the batch', (int) one('SELECT COUNT(*) FROM quality_inspections WHERE batch_number = ? AND status = ?', [$fgBatch, 'PASS']) === 1);

if (in_array('--carton-browser', $argv, true)) {
    if ($fail) exit(1);
    echo "Carton browser job $jc for order $orderA\n";
    exit(0);
}
if (in_array('--carton-scale', $argv, true)) {
    // Two pre-pass cartons plus 1,927 after QC, including a short final carton.
    Db::row('sp_stock_receive_rm_bag',[$admin,null,"BOX-$tag",1919]);
    Db::callOut('sp_stock_adjust',[$admin,$tape,'IN',47.225,'OPENING','scale test',$ip]);
    for ($i=2; $i<1929; $i++) {
        $makeBox($i, $i===2 ? 7.4 : 0.1,"S-$i");
    }
    check('1929 cartons use 1929 boxes and 48.225 rolls',stock($boxItem)===0.0 && stock($tape)===0.0);
    check('run has 29 cartons on page 20',count(Db::call('sp_run_detail_page',[$admin,$jc,0,1900,null])[5])===29);
    $page=Db::call('sp_packing_get_page',[$admin,$orderA,1900]);
    check('packing has 29 cartons on page 20',count($page[3])===29);
    check('full shipment ready with no packing checks', (int)$page[1][0]['ready_count']===1929 && num($page[1][0]['ready_m'])===500.0);
    check('buying counts the boxes used',num(one('SELECT used_30d FROM v_rm_usage WHERE item_id=?',[$boxItem]))===1929.0);
    $note=step('prepare 1929 cartons without rekeying',fn()=>$seal(1929));
    check('all labels created once', (int)one('SELECT COUNT(*) FROM carton_labels WHERE delivery_note_id=?',[$note])===1929);
    printf("\n%d passed, %d failed\n", $pass, $fail);
    exit($fail === 0 ? 0 : 1);
}

echo "\n== Pack and dispatch\n";
check('QC releases both cartons automatically', (int)Db::call('sp_packing_get',[$admin,$orderA])[1][0]['ready_count']===2);
refuses('unrecognised serial rejected',fn()=>$verify('NO-BOX',150),'Serial is missing');
refuses('wrong length rejected',fn()=>$verify($a1,149.999),'differs');
refuses('wrong weight rejected',fn()=>$verify($a1,150,5.206),'differs');
step('check printed serial',fn()=>$verify('R-36',150));
refuses('duplicate verification rejected',fn()=>$verify($a1,150),'already verified');
refuses('even automatic cartons require correct shipment count',fn()=>$seal(1,'Rack 1','Urgent'),'Physical carton count');
step('verify second carton for storage',fn()=>$verify($a2,150,5.205,'KEEP'));
$balance=Db::call('sp_packing_get',[$admin,$orderA])[1][0];
check('separate loose and set aside balances',num($balance['loose_m'])===200.0 && num($balance['kept_m'])===150.0);
refuses('reset requires reason',fn()=>$verify($a2,null,null,'RESET'),'reason');
step('correct a carton decision',fn()=>$verify($a2,null,null,'RESET','Include carton'));
step('verify HPOS serial',fn()=>$verify($a2,150));
step('defer a verified carton',fn()=>$verify($a2,null,null,'DEFER'));
check('only selected serials count for shipping', (int)Db::call('sp_packing_get',[$admin,$orderA])[1][0]['ready_count']===1);
step('restore a deferred carton without repeating measurements',fn()=>$verify($a2,null,null,'INCLUDE'));
refuses('wrong carton count rejected',fn()=>$seal(1),'Physical carton count');
refuses('no implicit split',fn()=>$seal(2),'assigned owner');
$dispatchRoles=array_column(Db::rows('sp_role_list',[$admin]),'id','name');
$packer=step('create dispatch user',fn()=>Db::callOut('sp_user_create',[$admin,"pack.$tag@test.local","Dispatch $tag",Auth::hash('Dispatch-Pass-123'),null,json_encode([$dispatchRoles['Dispatch']]),$ip])[0]);
refuses('dispatch staff cannot approve a split',fn()=>Db::callOut('sp_packing_finish',[$packer,$orderA,2,'Rack 1','Urgent']),'assigned owner');
refuses('verified carton cannot be voided',fn()=>Db::call('sp_run_carton',[$admin,$jc,2,null,null,null,$a1,'Test']),'reopen');
$capa = ['_capa'=>['corrective'=>'Replace damaged sample','preventive'=>'Check alignment before startup']];
refuses('hold needs a real measurement',fn()=>$inspect($jc,'PENDING',[],'Recheck'),'measurement');
$heldReport=step('QC hold after verification',fn()=>$inspect($jc,'PENDING',['PIN'=>'4.05'],'Recheck'));
$inspector=Db::callOut('sp_user_create',[$admin,"inspect.$tag@test.local","Inspector $tag",Auth::hash('Inspect-Pass-123'),null,json_encode([$dispatchRoles['QC']]),$ip])[0];
refuses('ordinary QC user cannot release a hold',fn()=>$inspect($jc,'PASS',$readings+$capa,'Rechecked',null,null,null,$inspector),'supervisor');
refuses('supervisor must record CAPA',fn()=>$inspect($jc,'PASS',$readings,'Rechecked'),'CAPA');
refuses('QC hold stops delivery note creation',fn()=>$seal(2,'Rack 1','Urgent'),'QC must pass');
check('failed packing leaves no draft',!one('SELECT COUNT(*) FROM delivery_notes WHERE sales_order_id=?',[$orderA]));
$releaseReport=step('QC approves again for packing',fn()=>$inspect($jc,'PASS',$readings+$capa,'Rechecked against limits'));
check('CAPA is linked to the hold and visible on the signed report',
    one('SELECT prior_id FROM qc_capa WHERE release_id=?',[$releaseReport])===$heldReport
    && Db::row('sp_qc_report',[$admin,$releaseReport])['preventive_action']===$capa['_capa']['preventive']);
refuses('loose stock needs a location',fn()=>$seal(2,null,'Customer request'),'stored');
$later=step('record another carton before the truck leaves',fn()=>$makeBox(2,100,'R-38'));
step('defer an automatic carton without rekeying',fn()=>$verify($later,null,null,'DEFER'));
$partial=fn($actor,$reason)=>Db::callOut('sp_packing_shipment',[$actor,$orderA,2,'Rack 1',$reason,1])[0];
refuses('only owner can ship while cartons remain deferred',fn()=>$partial($packer,'Urgent'),'assigned owner');
refuses('owner must explain leaving deferred cartons',fn()=>$partial($admin,null),'assigned owner');
$firstNote=step('owner approves split shipment',fn()=>$partial($admin,'Customer request'));
check('deferred carton remains in retained stock',num(one('SELECT leftover_m FROM packing_slips WHERE note_id=?',[$firstNote]))===200.0
    && !one('SELECT label_id FROM packing_checks WHERE serial=?',[$later]));
$packed=Db::call('sp_delivery_note_get',[$admin,$firstNote]);
$c1=$packed[1][0] ?? null;
$c2=$packed[1][1] ?? null;
check('serials and weights linked on note',($c1['serial']??null)===$a1 && ($c2['serial']??null)===$a2 && num($packed[0][0]['weight_kg'])===10.41);
check('packing does not deduct stock',stock($fg)===500.0);
refuses('no duplicate notes',fn()=>$seal(2),'existing delivery');
refuses('no adding unverified cartons',fn()=>Db::row('sp_carton_quick_serialize',[$admin,$orderA,150,null]),'verified packing');
if ($c1 && $c2) {
    step('QC puts the packed batch on hold', fn () => $inspect($jc,'PENDING',['PIN'=>'4.05'],'Review required'));
    refuses('loading rechecks batch release', fn () => Db::row('sp_dispatch_scan', [$admin, $c1['carton_code'], 0, null]), 'QC must pass');
    check('blocked scan leaves inventory and carton unchanged', stock($fg) === 500.0
        && (int) one('SELECT scanned FROM carton_labels WHERE carton_code = ?', [$c1['carton_code']]) === 0);
    step('QC releases the batch again', fn () => $inspect($jc,'PASS',$readings+$capa,'Retested before dispatch'));
    $gstTrial = in_array('--gst', $argv, true);
    if ($gstTrial) {
        $priorGstin = one("SELECT setting_value FROM system_settings WHERE setting_key='company_gstin'",[]);
        Db::call('sp_settings_set',[$admin,'company_gstin','24AAAAA0000A1Z5']);
        register_shutdown_function(fn()=>Db::call('sp_settings_set',[$admin,'company_gstin',$priorGstin]));
        $otherBill=Db::callOut('sp_sales_invoice_create',[$admin,$customer,null,null,null,null])[0];
        Db::call('sp_sales_invoice_set_items',[$admin,$otherBill,json_encode([['itemId'=>$fg,'qty'=>1,'rate'=>50,'taxRate'=>18]])]);
        Db::call('sp_sales_invoice_submit',[$admin,$otherBill,null,null]);
        $orderNo=one('SELECT order_number FROM sales_orders WHERE id=?',[$orderA]);
        $advance=Db::callOut('sp_payment_create',[$admin,'CUSTOMER',$customer,'BANK_TRANSFER','ADVANCE-'.$orderNo,16000,null,null,null])[0];
        Db::call('sp_payment_submit',[$admin,$advance]);
        check('advance reserved for the specified order',one('SELECT order_id FROM order_advances WHERE payment_id=?',[$advance])===$orderA);
        check('a different open invoice cannot absorb reserved funds',num(one('SELECT outstanding FROM sales_invoices WHERE id=?',[$otherBill]))===59.0);
        refuses('manual allocation cannot cross orders',fn()=>Db::call('sp_advance_apply',[$admin,$advance,$otherBill]),'different order');
    }
    $s1 = step('scan carton 1', fn () => Db::row('sp_dispatch_scan', [$admin, $c1['carton_code'], 0, null]));
    check('not complete after first scan', (int) ($s1['is_complete'] ?? 1) === 0);
    refuses('DOUBLE SCAN is refused', fn () => Db::call('sp_dispatch_scan', [$admin, $c1['carton_code'], 0, null]), 'ALREADY_SCANNED');
    check('stock fell by one carton only', stock($fg) === 350.0, 'got ' . stock($fg));
    $s2 = step('scan carton 2', fn () => Db::row('sp_dispatch_scan', [$admin, $c2['carton_code'], 0, null]));
    check('complete after last scan', (int) ($s2['is_complete'] ?? 0) === 1);
    check('partial shipment leaves order open', one('SELECT status FROM sales_orders WHERE id = ?', [$orderA]) === 'READY_TO_DISPATCH');
    $a3=step('box remaining production after split',fn()=>$makeBox(3,100,'R-39'));
    step('restore previously deferred carton',fn()=>$verify($later,null,null,'INCLUDE'));
    check('remaining carton is ready without a manual check', !one('SELECT checked_by FROM packing_checks WHERE serial=?',[$a3]));
    $secondNote = step('pack the remaining 200 m on a new note', fn () => $seal(2));
    step('transport recorded on second note',fn()=>Db::call('sp_note_transport',[$admin,$secondNote,'Road','TEST-2','LR2']));
    check('first transport untouched',one('SELECT vehicle_number FROM delivery_notes WHERE id=?',[$secondNote])==='TEST-2' &&
        one('SELECT vehicle_number FROM delivery_notes WHERE id=?',[$firstNote])!=='TEST-2');
    foreach (Db::call('sp_delivery_note_get',[$admin,$secondNote])[1] as $lastCarton) {
        step('load the final shipment', fn () => Db::row('sp_dispatch_scan', [$admin, $lastCarton['carton_code'], 0, null]));
    }
    check('order A is DISPATCHED', one('SELECT status FROM sales_orders WHERE id = ?', [$orderA]) === 'DISPATCHED');
    if ($gstTrial) {
        $bills=Db::rows('sp_collection_list',[$admin,$orderA]);
        check('one posted invoice per shipment',count($bills)===2 && count(array_filter(array_column($bills,'invoice_id')))===2);
        $salesExport=Db::rows('sp_export_bookkeeper',[$admin,$orderA,'SALES_INVOICE']);
        check('split export uses both posted invoices',count(array_unique(array_column($salesExport,'voucher_no')))===2 && (float)array_sum(array_column($salesExport,'total_amount'))===23600.0);
        check('split Tally vouchers',count(array_unique(array_column(Db::rows('sp_export_tally',[$admin,$orderA,null]),'voucher_no')))===2);
        check('split invoices incl GST total 23600', (float)array_sum(array_column($bills,'total'))===23600.0);
        check('advance applied once across shipments', (float)array_sum(array_column($bills,'balance'))===7600.0);
        check('advance used by both shipments only', (int)one('SELECT COUNT(*) FROM advance_allocations WHERE payment_id=? AND reversed_at IS NULL',[$advance])===2);
        check('first shipment bills 300 m',num(one('SELECT subtotal_amount FROM sales_invoices WHERE delivery_note_id=?',[$firstNote]))===12000.0);
        check('second shipment bills 200 m',num(one('SELECT subtotal_amount FROM sales_invoices WHERE delivery_note_id=?',[$secondNote]))===8000.0);
        step('retry invoice safely',fn()=>Db::call('sp_bill_missing_note',[$admin,$firstNote]));
        check('exactly two invoice vouchers', (int)one("SELECT COUNT(*) FROM gl_vouchers g JOIN sales_invoices s ON s.id=g.source_id WHERE g.source_type='SALES_INVOICE' AND s.sales_order_id=?",[$orderA])===2);
        refuses('cannot bill same order manually',fn()=>Db::callOut('sp_sales_invoice_create',[$admin,null,$orderA,null,null,null]),'existing invoices');
        refuses('closed transport locked',fn()=>Db::call('sp_note_transport',[$admin,$secondNote,'X','X','X']),'locked');
        step('record proof after departure',fn()=>Db::call('sp_shipment_details',[$admin,$secondNote,null,'POD-123']));
        $shipmentId=one('SELECT id FROM sales_invoices WHERE delivery_note_id=?',[$secondNote]);
        step('attach issued waybill',fn()=>Db::call('sp_shipment_references',[$admin,$shipmentId,null,'123456789012']));
        refuses('issued waybill cannot be overwritten',fn()=>Db::call('sp_shipment_references',[$admin,$shipmentId,null,'123456789013']),'overwritten');
        check('waybill shown on delivery note',Db::call('sp_delivery_note_get',[$admin,$secondNote])[0][0]['eway_bill_number']==='123456789012');
        check('proof shown on delivery note',Db::call('sp_delivery_note_get',[$admin,$secondNote])[0][0]['pod']==='POD-123');
        Db::pdo()->beginTransaction();
        try {
            Db::pdo()->prepare("UPDATE customers SET name='Edited after shipment',gstin='27ABCDE1234F1Z5'
                WHERE id=(SELECT customer_id FROM sales_invoices WHERE id=?)")->execute([$shipmentId]);
            $posted=array_column(Db::rows('sp_gst_sales_register',[$admin,null,null]),null,'id')[$shipmentId];
            $issued=Db::row('sp_sales_invoice_get',[$admin,$shipmentId]);
            $export=Db::rows('sp_export_bookkeeper',[$admin,$orderA,'SALES_INVOICE'])[0];
            check('posted invoice and GST register keep original buyer', $posted['party']===$issued['customer_name']
                && $posted['party']!=='Edited after shipment' && $posted['gstin']===$issued['customer_gstin']);
            check('issued buyer details retained on export and delivery note', $export['party_name']===$posted['party']
                && $export['gstin']===($posted['gstin'] ?: 'Unregistered')
                && Db::call('sp_delivery_note_get',[$admin,$secondNote])[0][0]['customer_gstin']===$posted['gstin']);
        } finally {
            Db::pdo()->rollBack();
        }
        echo "$pass passed, $fail failed\n";
        exit($fail ? 1 : 0);
    }
    check('unbilled delivery is not a sales voucher',Db::rows('sp_export_tally',[$admin,$orderA,null])===[]);
    check('finished goods stock is 0', stock($fg) === 0.0, 'got ' . stock($fg));
}

echo "\n== Invoice and payment\n";
$inv = step('create invoice from order A', fn () => Db::callOut('sp_sales_invoice_create', [$admin, null, $orderA, null, null, null])[0]);
if ($inv) {
    $row = Db::pdo()->query("SELECT * FROM sales_invoices WHERE id = '$inv'")->fetch();
    check('subtotal 20000.00', num($row['subtotal_amount']) === 20000.0, (string) $row['subtotal_amount']);
    check('tax 3600.00 split CGST/SGST 1800 each', num($row['cgst_amount']) === 1800.0 && num($row['sgst_amount']) === 1800.0 && num($row['igst_amount']) === 0.0);
    check('total 23600.00', num($row['total_amount']) === 23600.0);
    refuses('payment before submit is refused', function () use ($admin, $customer, $inv) {
        $p = Db::callOut('sp_payment_create', [$admin, 'CUSTOMER', $customer, 'BANK_TRANSFER', 'X1', 1000, $inv, null, null])[0];
        Db::call('sp_payment_submit', [$admin, $p]);
    }, 'not open for payment');
    step('submit invoice', fn () => Db::call('sp_sales_invoice_submit', [$admin, $inv, null, null]));
    refuses('posted invoice lines are locked', fn () => Db::call('sp_sales_invoice_set_items', [$admin, $inv, '[]']), 'DRAFT');
    $p1 = step('part payment 10000', fn () => Db::callOut('sp_payment_create', [$admin, 'CUSTOMER', $customer, 'BANK_TRANSFER', 'UTR1', 10000, $inv, null, null])[0]);
    step('submit part payment', fn () => Db::call('sp_payment_submit', [$admin, $p1]));
    $row = Db::pdo()->query("SELECT status, outstanding FROM sales_invoices WHERE id = '$inv'")->fetch();
    check('invoice PARTIAL, outstanding 13600', $row['status'] === 'PARTIAL' && num($row['outstanding']) === 13600.0, json_encode($row));
    refuses('OVERPAYMENT is refused', function () use ($admin, $customer, $inv) {
        $p = Db::callOut('sp_payment_create', [$admin, 'CUSTOMER', $customer, 'CASH', null, 20000, $inv, null, null])[0];
        Db::call('sp_payment_submit', [$admin, $p]);
    }, 'exceeds');
    $p2 = step('final payment 13600', fn () => Db::callOut('sp_payment_create', [$admin, 'CUSTOMER', $customer, 'CASH', null, 13600, $inv, null, null])[0]);
    step('submit final payment', fn () => Db::call('sp_payment_submit', [$admin, $p2]));
    check('invoice PAID, outstanding 0', Db::pdo()->query("SELECT status FROM sales_invoices WHERE id = '$inv'")->fetchColumn() === 'PAID');
}

echo "\n== Integrity\n";
refuses('stock ledger rejects UPDATE', fn () => Db::pdo()->exec('UPDATE stock_ledger_entries SET quantity = 1 LIMIT 1'), 'append-only');
refuses('stock ledger rejects DELETE', fn () => Db::pdo()->exec('DELETE FROM stock_ledger_entries LIMIT 1'), 'append-only');
refuses('audit log rejects DELETE', fn () => Db::pdo()->exec('DELETE FROM audit_logs LIMIT 1'), 'append-only');

echo "\n== Permissions\n";
$roles = array_column(Db::rows('sp_role_list', [$admin]), 'id', 'name');
$op = step('create an Operator user', fn () => Db::callOut('sp_user_create', [
    $admin, "operator.$tag@test.local", "Operator $tag", Auth::hash('Operator-Pass-123'), null, json_encode([$roles['Operator']]), $ip,
])[0]);
if ($op) {
    refuses('Operator cannot confirm an order', fn () => Db::call('sp_sales_order_confirm', [$op, $orderB, 'WHATSAPP', null]), 'Forbidden');
    refuses('Operator cannot create a customer', fn () => Db::callOut('sp_customer_save', [$op, null, 'X', null, null, null]), 'Forbidden');
    refuses('Operator cannot list users', fn () => Db::call('sp_user_list', [$op]), 'Forbidden');
    refuses('Operator cannot adjust stock', fn () => Db::callOut('sp_stock_adjust', [$op, $rm, 'IN', 1, 'OPENING', null, $ip]), 'Forbidden');
    check('Operator can read work orders', Auth::class !== '' && (int) one('SELECT fn_can(?, ?, ?)', [$op, 'WorkOrders', 'read']) === 1);
    step('deactivate the Operator', fn () => Db::call('sp_user_update', [$admin, $op, 0, null, $ip]));
    refuses('inactive user is refused', fn () => Db::call('sp_sales_order_confirm', [$op, $orderB, 'WHATSAPP', null]), 'Forbidden');
}
refuses('unknown actor is refused', fn () => Db::call('sp_user_list', [null]), 'Forbidden');

echo "\n== Notifications\n";
putenv('HPOS_PUSH_DRY_RUN=1');   // the sender pretends the push service answered 201; nothing leaves this machine
$salesU = step('create a Sales user', fn () => Db::callOut('sp_user_create', [$admin, "sales.$tag@test.local", "Sales $tag", Auth::hash('Sales-Pass-12345'), null, json_encode([$roles['Sales']]), $ip])[0]);
$file = Db::row('sp_customer_po_file_add', [$salesU,'order.pdf','application/pdf',"sample-$tag",'{}']);
$import = static fn () => Db::callOut('sp_sales_order_create', [$salesU,$customer,null,$gstin,$due,'DOCUMENT',null,
    json_encode(['po'=>['file'=>$file['id'],'number'=>"IMPORT-$tag",'date'=>date('Y-m-d')],'lines'=>[['itemId'=>$fg,'qty'=>25,'rate'=>40]]])])[0];
$review = $import();
check('document intake enters approval', one('SELECT status FROM sales_orders WHERE id=?',[$review]) === 'PENDING_APPROVAL');
refuses('unapproved PO cannot be exported as an invoice', fn()=>Db::rows('sp_export_bookkeeper',[$admin,$review,'SALES_INVOICE']),'released orders');
check('unapproved PO has no Tally voucher', Db::rows('sp_export_tally',[$admin,$review,null]) === []);
refuses('duplicate customer PO refused', $import, 'already linked');
refuses('Sales cannot self-approve', fn()=> Db::call('sp_order_step',[$salesU,$review,'APPROVE',null,null,null,1,null]),'Forbidden');
Db::call('sp_order_step',[$admin,$review,'RETURN',null,null,null,1,'Check rate']);
Db::call('sp_order_step',[$salesU,$review,'SUBMIT',"IMPORT-$tag",date('Y-m-d'),null,1,null]);
refuses('stale approval refused', fn()=> Db::call('sp_order_step',[$admin,$review,'APPROVE',null,null,null,1,null]),'changed');
Db::call('sp_order_step',[$admin,$review,'REJECT',null,null,null,2,'Withdrawn']);
check('return and rejection retained', count(Db::call('sp_order_journey',[$admin,$review])[1]) === 5);
$acctU = step('create an Accounts user', fn () => Db::callOut('sp_user_create', [$admin, "acct.$tag@test.local", "Accounts $tag", Auth::hash('Accounts-Pass-123'), null, json_encode([$roles['Accounts']]), $ip])[0]);
$opU = step('create a second Operator', fn () => Db::callOut('sp_user_create', [$admin, "op2.$tag@test.local", "Operator two $tag", Auth::hash('Operator-Pass-123'), null, json_encode([$roles['Operator']]), $ip])[0]);
// Audience checks must include low priority payments even on reused test databases.
$titles = static fn (string $uid): array => array_column(Db::rows('sp_notification_list', [$uid, (int)one('SELECT COUNT(*) FROM notifications')]), 'status', 'title');
$unread = static fn (string $uid): int => (int) Db::row('sp_notification_unread_count', [$uid])['unread'];
$noteFor = static fn (string $src, string $like): ?array => Db::pdo()->query("SELECT * FROM notifications WHERE source_id = " . Db::pdo()->quote($src) . " AND title LIKE " . Db::pdo()->quote($like) . " ORDER BY created_at DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;

if ($salesU && $acctU && $opU) {
    $confirmed = $noteFor($orderA, '% confirmed');
    check('confirming an order raised "Order ... confirmed"', $confirmed !== null && str_contains($confirmed['title'], 'confirmed'));
    $paid = $noteFor($p1, 'Payment received%');
    check('a posted customer payment raised "Payment received"', $paid !== null && $paid['audience'] === 'Accounts');
    $dispatched = $noteFor($orderA, '% dispatched');
    check('dispatching the last carton raised "Order ... dispatched"', $dispatched !== null);

    check('audience: Accounts sees the payment', isset($titles($acctU)[$paid['title']]));
    check('audience: Sales does not see the payment (no Accounts right)', !isset($titles($salesU)[$paid['title']]));
    check('audience: an Operator does not see the payment', !isset($titles($opU)[$paid['title']]));
    check('audience: Sales sees the confirmed order', isset($titles($salesU)[$confirmed['title']]));
    check('audience: the administrator sees everything', isset($titles($admin)[$paid['title']]) && isset($titles($admin)[$confirmed['title']]));
    check('the unread count only counts what a person may see', $unread($acctU) >= 1 && $unread($salesU) >= 1 && $unread($opU) !== $unread($admin));

    $before = [$unread($salesU), $unread($acctU)];
    step('Sales reads the confirmed order', fn () => Db::call('sp_notification_set_status', [$salesU, $confirmed['id'], 'READ']));
    check('reading is per person: Sales has one fewer unread, Accounts is unchanged', $unread($salesU) === $before[0] - 1 && $unread($acctU) === $before[1]);
    check('the list shows READ for Sales and UNREAD for the administrator', ($titles($salesU)[$confirmed['title']] ?? '') === 'READ' && ($titles($admin)[$confirmed['title']] ?? '') === 'UNREAD');
    step('Sales marks it unread again', fn () => Db::call('sp_notification_set_status', [$salesU, $confirmed['id'], 'UNREAD']));
    check('marking unread puts it back', $unread($salesU) === $before[0]);
    refuses('a person cannot touch a notification they may not see', fn () => Db::call('sp_notification_set_status', [$salesU, $paid['id'], 'READ']), 'not found');
    step('Accounts marks everything read', fn () => Db::call('sp_notification_set_status', [$acctU, null, 'READ']));
    check('mark all read zeroes only that person\'s count', $unread($acctU) === 0 && $unread($admin) > 0);

    $poll = Db::call('sp_notification_poll', [$admin, null]);
    check('poll with no start point returns the count and the time, and no pop-up backlog', (int) $poll[0][0]['unread'] === $unread($admin) && ($poll[1] ?? []) === []);
    $poll = Db::call('sp_notification_poll', [$admin, '2000-01-01 00:00:00.000']);
    check('poll from an old time returns the newest unread (at most 10)', count($poll[1] ?? []) > 0 && count($poll[1]) <= 10);
    $poll = Db::call('sp_notification_poll', [$acctU, '2000-01-01 00:00:00.000']);
    check('poll skips what the person already read', array_filter($poll[1] ?? [], static fn (array $r): bool => $r['id'] === $paid['id']) === []);

    // stock goes low the moment it drops, with no cron
    $low = step('create a raw material with a minimum of 50', fn () => Db::callOut('sp_item_save', [$admin, null, "RML-$tag", "Low test $tag", 'RAW_MATERIAL', 'KG', null, 10, 50, null])[0]);
    Db::callOut('sp_stock_adjust', [$admin, $low, 'IN', 60, 'OPENING', null, $ip]);
    check('stock above the minimum raises no alert', $noteFor($low, '% stock low') === null);
    Db::callOut('sp_stock_adjust', [$admin, $low, 'OUT', 20, 'DAMAGE', null, $ip]);
    $lowNote = $noteFor($low, '% stock low');
    check('stock dropping below the minimum raises "stock low" at once (no cron)', $lowNote !== null && $lowNote['status'] === 'UNREAD' && $lowNote['priority'] === 'CRITICAL');
    check('the low-stock alert goes to Stock and Purchasing people, not to an Operator', $lowNote !== null && $lowNote['audience'] === 'Stock,PurchaseOrders' && isset($titles($salesU)[$lowNote['title']]) && !isset($titles($opU)[$lowNote['title']]));
    Db::callOut('sp_stock_adjust', [$admin, $low, 'OUT', 5, 'DAMAGE', null, $ip]);
    check('a second drop does not raise a second alert', (int) one("SELECT COUNT(*) FROM notifications WHERE source_id = ? AND title LIKE '% stock low' AND status <> 'RESOLVED'", [$low]) === 1);
    Db::callOut('sp_stock_adjust', [$admin, $low, 'IN', 30, 'COUNT', null, $ip]);
    check('topping the stock back up clears the alert', $noteFor($low, '% stock low')['status'] === 'RESOLVED');

    // a machine stop and a QC reject
    $stop = step('report a machine stop', fn () => Db::callOut('sp_downtime_start', [$admin, $ws, null, 'MECHANICAL', 'belt snapped'])[0]);
    $stopNote = $stop ? $noteFor($stop, '% stopped') : null;
    check('a machine stop raises "Machine ... stopped" for Production', $stopNote !== null && $stopNote['audience'] === 'Production' && str_contains($stopNote['message'], 'mechanical breakdown'));
    check('Accounts is not told about machine stops', $stopNote !== null && !isset($titles($acctU)[$stopNote['title']]));
    if ($stop) {
        Db::call('sp_downtime_end', [$admin, $stop]);
        check('ending the stop closes the stop alert and says the machine is back', $noteFor($stop, '% stopped')['status'] === 'RESOLVED' && $noteFor($stop, '% back in service') !== null);
    }
    $rawLot = one('SELECT batch_number FROM batches WHERE item_id=? LIMIT 1',[$rm]);
    $rej = step('record a rejected QC inspection', fn () => Db::callOut('sp_qc_submit', [$admin,$rawLot,'REJECT',5,'{}','Contamination',null])[0]);
    $rejNote = $rej ? $noteFor($rej, 'Batch % rejected') : null;
    check('a QC reject raises a CRITICAL "Batch ... rejected" for QC and Production', $rejNote !== null && $rejNote['priority'] === 'CRITICAL' && $rejNote['audience'] === 'QC,Production');
    $cancelOrder = step('cancel order B', fn () => Db::row('sp_sales_order_set_status', [$admin, $orderB, 'CANCELLED', null, null]));
    check('cancelling an order raises "Order ... cancelled"', $noteFor($orderB, '% cancelled') !== null);

    // standing alerts get the right audience, and the app can run the check itself
    Db::call('sp_generate_alerts');
    $qcWait = Db::pdo()->query("SELECT audience FROM notifications WHERE title LIKE '% QC inspections pending' AND status <> 'RESOLVED' LIMIT 1")->fetchColumn();
    check('the periodic check still raises standing alerts, with an audience', $qcWait === false || $qcWait === 'QC');
    Db::pdo()->exec("DELETE FROM job_runs WHERE job_name = 'alerts'");
    $r1 = Db::row('sp_alerts_run_if_due', [10]);
    $r2 = Db::row('sp_alerts_run_if_due', [10]);
    check('the alert check runs by itself when due, and not twice in a row', (int) $r1['ran'] === 1 && (int) $r2['ran'] === 0);

    // Web Push: who would be pushed to, without sending anything
    echo "\n== Web Push\n";
    $fcm = static fn (string $n): string => "https://fcm.googleapis.com/fcm/send/test-$n-$tag";
    $keys = ['p' => Push::generateKeyPair()['public'], 'a' => Push::b64u(random_bytes(16))];   // a real P-256 point, as a browser would send
    foreach (['acct' => $acctU, 'sales' => $salesU, 'op' => $opU] as $k => $u) {
        step("subscribe a browser for $k", fn () => Db::call('sp_push_subscribe', [$u, $fcm($k), $keys['p'], $keys['a'], 'Test browser']));
    }
    refuses('a non-https subscription is refused', fn () => Db::call('sp_push_subscribe', [$acctU, 'http://fcm.googleapis.com/x', $keys['p'], $keys['a'], null]), 'valid push subscription');
    refuses('a subscription without keys is refused', fn () => Db::call('sp_push_subscribe', [$acctU, $fcm('nokeys'), '', '', null]), 'valid push subscription');
    check('only known push services are allowed as endpoints', Push::isAllowedEndpoint('https://fcm.googleapis.com/fcm/send/x') && Push::isAllowedEndpoint('https://updates.push.services.mozilla.com/wpush/v2/x') && Push::isAllowedEndpoint('https://wns2-par02p.notify.windows.com/x')
        && !Push::isAllowedEndpoint('https://internal.example.test/x') && !Push::isAllowedEndpoint('http://fcm.googleapis.com/x') && !Push::isAllowedEndpoint('https://127.0.0.1/x') && !Push::isAllowedEndpoint('https://fcm.googleapis.com.evil.test/x'));
    $st = Db::row('sp_push_status', [$acctU, $fcm('acct')]);
    check('status: one browser registered, and it is this one', (int) $st['browsers'] === 1 && (int) $st['this_browser'] === 1);
    step('subscribing the same browser again does not duplicate it', fn () => Db::call('sp_push_subscribe', [$acctU, $fcm('acct'), $keys['p'], $keys['a'], 'Test browser 2']));
    check('the same endpoint stays one row', (int) one('SELECT COUNT(*) FROM push_subscriptions WHERE user_id = ?', [$acctU]) === 1);

    $payN = Db::pdo()->query("SELECT id FROM notifications WHERE audience = 'Accounts' ORDER BY created_at DESC LIMIT 1")->fetchColumn();
    Db::call('sp_notification_set_status', [$acctU, $payN, 'UNREAD']);   // Accounts read everything above; make this one unread again
    $who = array_column(Db::rows('sp_push_targets', [$payN]), 'endpoint');
    check('push targets: an Accounts-only alert goes to the Accounts browser, not Sales or the Operator', in_array($fcm('acct'), $who, true) && !in_array($fcm('sales'), $who, true) && !in_array($fcm('op'), $who, true));
    Db::call('sp_notification_set_status', [$acctU, $payN, 'READ']);
    check('push targets: someone who already read it is not pushed to', !in_array($fcm('acct'), array_column(Db::rows('sp_push_targets', [$payN]), 'endpoint'), true));
    check('pending: unsent notifications are listed', (int) count(Db::rows('sp_push_pending', [200])) > 0);
    $fresh=['id'=>one('SELECT UUID()')];
    Db::pdo()->prepare("INSERT INTO notifications(id,title,message,priority,source_type) VALUES(?,'Delivery test','Retry','UPDATE','SYSTEM')")->execute([$fresh['id']]);
    $targets=Db::rows('sp_push_targets',[$fresh['id']]);
    check('delivery test has multiple browsers',count($targets)>1);
    if (count($targets)>1) {
        Db::call('sp_push_record',[$fresh['id'],$targets[0]['id']]);
        $pendingIds=array_column(Db::rows('sp_push_targets',[$fresh['id']]),'id');
        check('retry skips successful browser only',!in_array($targets[0]['id'],$pendingIds,true) && in_array($targets[1]['id'],$pendingIds,true));
    }
    $res = Push::dispatchPending(500);
    check('dispatch (dry run): pushes go out and everything is marked sent', $res['sent'] > 0 && $res['failed'] === 0 && count(Db::rows('sp_push_pending', [200])) === 0, json_encode($res));
    check('dispatch marks a subscription as working', (int) one('SELECT COUNT(*) FROM push_subscriptions WHERE last_ok_at IS NOT NULL') >= 1);
    step('unsubscribe the Operator browser', fn () => Db::call('sp_push_unsubscribe', [$opU, $fcm('op')]));
    check('unsubscribing removes only that browser', (int) one('SELECT COUNT(*) FROM push_subscriptions WHERE user_id = ?', [$opU]) === 0 && (int) one('SELECT COUNT(*) FROM push_subscriptions WHERE user_id = ?', [$salesU]) === 1);
    step('deactivate Sales', fn () => Db::call('sp_user_update', [$admin, $salesU, 0, null, $ip]));
    $fresh = $noteFor($orderB, '% cancelled');
    Db::pdo()->exec('UPDATE notifications SET push_state = 0 WHERE id = ' . Db::pdo()->quote($fresh['id']));
    check('a deactivated person is never a push target', !in_array($fcm('sales'), array_column(Db::rows('sp_push_targets', [$fresh['id']]), 'endpoint'), true));
    Db::pdo()->exec('DELETE FROM push_subscriptions');
    Push::dispatchPending(500);

    // an encrypted message is something a browser can read
    $uaPair = Push::generateKeyPair();
    $authKey = Push::b64u(random_bytes(16));
    $wire = Push::encrypt(Push::payloadFor(['id' => 'x', 'title' => 'T', 'message' => 'M', 'priority' => 'UPDATE', 'action_url' => '/orders/1']), $uaPair['public'], $authKey);
    $back = json_decode(Push::decrypt($wire, openssl_pkey_get_private($uaPair['private_pem']), $authKey), true);
    check('the payload a browser reads has title, body and a link into the app', ($back['title'] ?? '') === 'T' && ($back['body'] ?? '') === 'M' && str_contains($back['url'] ?? '', '/orders/1'));
}
echo "\n== Line scheduling and order actions\n";
$freshEnquiry = Db::row('sp_enquiry_create', [$admin,$customer,'Sales contact','Email','Blue profile',50,$quoteDue])['id'];
step('edit open enquiry', fn()=>Db::call('sp_enquiry_update',[$admin,$freshEnquiry,$customer,'New contact','Email','Revised',55,$quoteDue]));
step('save a disposable quote',fn()=>$saveQuote($freshEnquiry,0,'25'));
refuses('quoted enquiry retained',fn()=>Db::call('sp_enquiry_delete',[$admin,$freshEnquiry]),'without quotations');
$draftNo = Db::call('sp_pipeline_detail',[$admin,$freshEnquiry,1])[1][0]['quote_number'];
step('discard only latest unsent draft',fn()=>Db::call('sp_quote_discard',[$admin,$freshEnquiry,$draftNo]));
step('delete unquoted enquiry',fn()=>Db::call('sp_enquiry_delete',[$admin,$freshEnquiry]));

$machine = Db::callOut('sp_workstation_save',[$admin,null,"PLAN-$tag",'Planning test',50,'IDLE'])[0];
$otherMachine = Db::callOut('sp_workstation_save',[$admin,null,"OTHER-$tag",'Second test',50,'IDLE'])[0];
$die = Db::callOut('sp_die_save',[$admin,null,"DIE-$tag",'Test die',500,'ACTIVE'])[0];
step('owner approves quoted order',fn()=>Db::call('sp_order_step',[$admin,$converted,'APPROVE',null,null,null,1,null]));
$detail = Db::call('sp_schedule_detail',[$admin,$converted]);
check('two same-product lines remain distinct',count($detail[1])===2 && $detail[1][0]['id']!==$detail[1][1]['id']);
$suggest = App\Core\SlotPlanner::suggest($detail[1],[['id'=>$machine,'status'=>'IDLE','stopped'=>0]],
    [['machine_id'=>$machine,'start_day'=>date('Y-m-d'),'end_day'=>date('Y-m-d')]],1000,date('Y-m-d'));
$day = App\Core\SlotPlanner::workingDay(date('Y-m-d',strtotime('+1 day')),[]);
$nextDay = App\Core\SlotPlanner::workingDay($day,[],1);
check('suggestions skip occupied days and other lines',array_column($suggest,'start')===[$day,$nextDay]);
check('calendar skips Sunday and configured holidays', App\Core\SlotPlanner::workingDay('2027-01-02',['2027-01-04'=>'Closed'],1)==='2027-01-05');
$slots = array_map(fn($line)=>['line'=>$line['id'],'machine'=>$machine,'die'=>$die,'start'=>$day,'end'=>$day],$detail[1]);
$saveSlots = fn($rows,$version=0)=>Db::call('sp_schedule_save',[$admin,$converted,1,$version,'Urgent',json_encode($rows)]);
refuses('refuse partial plan',fn()=>$saveSlots([$slots[0]]),'one slot');
refuses('no machine overlap within order',fn()=>$saveSlots($slots),'already booked');
$slots[1]['machine']=$otherMachine;
refuses('no die overlap across machines',fn()=>$saveSlots($slots),'already booked');
$slots[1]['start']=$slots[1]['end']=$nextDay;
step('save two scheduled lines',fn()=>$saveSlots($slots));
refuses('stale save blocked',fn()=>$saveSlots($slots),'changed');
check('planning holds no stock or executable work',!one('SELECT COUNT(*) FROM work_orders WHERE sales_order_id=?',[$converted])
    && !one('SELECT COUNT(*) FROM stock_reservations WHERE sales_order_id=?',[$converted]));
refuses('stale release blocked',fn()=>Db::call('sp_release_order',[$admin,$converted,0]),'Schedule changed');
Db::callOut('sp_stock_adjust',[$admin,$rm,'IN',100,'OPENING',null,$ip]);
step('release scheduled order',fn()=>Db::call('sp_release_order',[$admin,$converted,1]));
check('jobs match each line, date, machine and die', (int)one('SELECT COUNT(*) FROM production_slots s JOIN work_orders w ON w.id=s.work_order_id
  JOIN job_cards j ON j.work_order_id=w.id WHERE w.sales_order_id=? AND j.workstation_id=s.machine_id AND j.die_id=s.die_id
  AND j.planned_start=s.start_day AND j.planned_end=s.end_day AND j.status="QUEUED"',[$converted])===2);
refuses('no duplicate work on repeated release',fn()=>Db::call('sp_release_order',[$admin,$converted,1]),'Owner approval');
$partial = Db::callOut('sp_po_create',[$admin,$supplier,'Receipt balance test',json_encode([['itemId'=>$rm,'qty'=>20,'rate'=>50]])])[0];
Db::call('sp_po_set_status',[$admin,$partial,'SUBMITTED']);
$poLine = Db::row('sp_receipt_balance',[$admin,$partial])['id'];
$postReceipt = fn($previous,$ok,$bad) => Db::callOut('sp_grn_record',[$admin,$partial,null,json_encode([
    'previous'=>$previous,'lines'=>[['id'=>$poLine,'accepted'=>$ok,'rejected'=>$bad]],
    'photos'=>[['mime'=>'image/png','data'=>base64_encode('test fixture')]]
])])[0];
$beforeReceipt = stock($rm);
step('receive part of supplier order',fn()=>$postReceipt(0,10,2));
check('accepted only enters stock',stock($rm)===num($beforeReceipt+10));
check('rejected units stay on order',num(Db::row('sp_receipt_balance',[$admin,$partial])['remaining'])===10.0);
refuses('cannot repeat stale receipt',fn()=>$postReceipt(0,10,0),'already received');
refuses('cannot over-receive',fn()=>$postReceipt(1,11,0),'remaining PO balance');
step('receive last balance',fn()=>$postReceipt(1,10,0));
check('complete delivery closes PO',one('SELECT status FROM purchase_orders WHERE id=?',[$partial])==='CLOSED');
echo "\n== Material issues, production and provisional cartons\n";
$run = one('SELECT job_card_id FROM v_run_summary WHERE sales_order_id=? AND workstation_id=?',[$converted,$machine]);
$runSets = Db::call('sp_run_detail',[$admin,$run,0]);
$planned = (float)$runSets[0][0]['planned_qty'];
$target = (float)$runSets[1][0]['target'];
$lot = $runSets[2][0]['batch_id'];
$lot2 = $runSets[2][1]['batch_id'];
$transfer = fn($kind,$qty,$version,$batch)=>Db::call('sp_run_transfer',[$admin,$run,$kind,$rm,$batch,$qty,$version]);
$startRun = fn()=>Db::call('sp_job_card_set_status',[$admin,$run,'ACTIVE']);
$record = fn($qty,$prev)=>Db::call('sp_production_record',[$admin,$run,'METERS',$qty,$prev]);
$beforeRun=stock($rm);
refuses('cannot start without material',$startRun,'issue each');
refuses('reject cross-item lot',fn()=>$transfer('ISSUE',0.5,0,$fg),'lot');
refuses('cannot issue beyond line',fn()=>$transfer('ISSUE',$target+1,0,$lot),'remaining');
Db::pdo()->prepare("UPDATE sales_orders SET status='READY_TO_DISPATCH' WHERE id=?")->execute([$converted]);
step('issue a receipt lot',fn()=>$transfer('ISSUE',0.5,0,$lot));
refuses('repeated issue refused',fn()=>$transfer('ISSUE',0.5,0,$lot),'reload');
refuses('generic return cannot move job stock',fn()=>Db::callOut('sp_machine_stock_return',[$admin,$machine,$rm,0.5,null]),'only has');
step('return some of that lot',fn()=>$transfer('RETURN',0.1,1,$lot));
check('transfers preserve total stock',stock($rm)===$beforeRun);
refuses('setup checks required',$startRun,'setup checks');
foreach (array_keys(App\Controllers\JobChecklistController::STEPS) as $key) {
    Db::call('sp_job_step_set',[$admin,$run,$key,'DONE',$key==='AIR_PRESSURE'?5:null,null]);
    if ($key==='AIR_PRESSURE') {
        step('start prepared machine',$startRun);
        refuses('trial and quality checks required',fn()=>$record(5,0),'quality checklist');
    }
}
refuses('cannot draw from the store implicitly',fn()=>$record($planned,0),'issue enough');
$issueAll = fn($lines)=>Db::call('sp_run_transfers',[$admin,$run,'ISSUE_ALL',json_encode($lines)]);
$splitLots = [
    ['item'=>$rm,'batch'=>$lot,'qty'=>'0.010','version'=>2],
    ['item'=>$rm,'batch'=>$lot2,'qty'=>num($target-0.41),'version'=>3],
];
refuses('incomplete automatic issue rolls back',fn()=>$issueAll([$splitLots[0]]),'remaining quantities');
$staleLots=$splitLots;
$staleLots[1]['version']=2;
refuses('stale second lot rolls back the whole issue',fn()=>$issueAll($staleLots),'reload');
check('no partial transfer left after failure',num(one('SELECT held FROM v_run_need WHERE job_id=?',[$run]))===0.4);
step('issue outstanding requirement across lots together',fn()=>$issueAll($splitLots));
refuses('repeating issue cannot charge twice',fn()=>$issueAll($splitLots),'reload');
$availableBeforeRun=num($inventory()['available_stock']);
refuses('old metre shortcut cannot bypass run',fn()=>Db::call('sp_production_log',[$admin,$run,'METERS',10]),'current production');
step('post first 10 metres',fn()=>$record(10,0));
check('production consumes reserved stock without deducting availability again',
    stock($rm)<$beforeRun && num($inventory()['available_stock'])===$availableBeforeRun);
refuses('stale output form cannot post twice',fn()=>$record(10,0),'latest total');
step('post scrap to run',fn()=>Db::call('sp_production_record',[$admin,$run,'SCRAP',0.1,0]));
$box = fn($rev,$length,$serial)=>Db::row('sp_run_carton',[$admin,$run,$rev,$serial,$length,1.25,null,null])['serial'];
refuses('excess carton length refused',fn()=>$box(0,11,'R-36'),'remaining output');
$pc=step('record production carton',fn()=>$box(0,8,'R-36'));
refuses('duplicate submit blocked',fn()=>$box(0,1,'R-37'),'cartons changed');
refuses('printed serial unique within batch',fn()=>$box(1,1,'R-36'),'printed serial');
$tapeUsage=num(one('SELECT used_30d FROM v_rm_usage WHERE item_id=?',[$tape]));
$tapeBefore=stock($tape);
$configure($tape,0.05);
step('void carton with audit reason',fn()=>Db::call('sp_run_carton',[$admin,$run,1,null,null,null,$pc,'Weight correction']));
check('returned tape is excluded from buying advice',num(one('SELECT used_30d FROM v_rm_usage WHERE item_id=?',[$tape]))===round($tapeUsage-0.025,3));
check('void returns original tape quantity',stock($tape)===round($tapeBefore+0.025,3));
step('corrected carton gets new identity',fn()=>$box(2,9,'R-36'));
step('post balance of line',fn()=>$record($planned-10,10));
check('exact recipe and lots consumed',abs(stock($rm)-($beforeRun-$target))<0.0001
    && (int)one('SELECT COUNT(*) FROM v_run_lots WHERE job_id=? AND held=0 AND used_qty>0',[$run])===2);
$unboxed=$planned-9;
refuses('cannot close with unaccounted metres',fn()=>Db::call('sp_job_card_set_status',[$admin,$run,'COMPLETED']),'unboxed');
step('store unboxed metres',fn()=>Db::call('sp_run_retain',[$admin,$run,3,'REMNANT',$unboxed,'Shelf B',null]));
refuses('stored output cannot be boxed twice',fn()=>$box(4,1,'R-38'),'remaining output');
Db::pdo()->prepare("UPDATE sales_orders SET status='DISPATCH_PREP' WHERE id=?")->execute([$converted]);
step('complete scheduled run',fn()=>Db::call('sp_job_card_set_status',[$admin,$run,'COMPLETED']));
Db::pdo()->prepare("UPDATE sales_orders SET status='IN_PRODUCTION' WHERE id=?")->execute([$converted]);
$heldId=one('SELECT id FROM run_retained WHERE job_id=?',[$run]);
step('return stored metres for boxing',fn()=>Db::call('sp_run_retain',[$admin,$run,4,null,null,null,$heldId]));
check('remaining output stays unboxed', (float)one('SELECT boxed FROM v_run_summary WHERE job_card_id=?',[$run])===9.0);
// Simulate an already running scheduled job whose initial output predates lot tracking.
$old = one('SELECT job_card_id FROM v_run_summary WHERE sales_order_id=? AND workstation_id=?',[$converted,$otherMachine]);
Db::pdo()->prepare("UPDATE job_cards SET status='ACTIVE',good_qty=10 WHERE id=?")->execute([$old]);
Db::pdo()->prepare("UPDATE work_orders SET produced_qty=10 WHERE id=(SELECT work_order_id FROM job_cards WHERE id=?)")->execute([$old]);
foreach (array_keys(App\Controllers\JobChecklistController::STEPS) as $key) {
    Db::call('sp_job_step_set',[$admin,$old,$key,'DONE',$key==='AIR_PRESSURE'?5:null,null]);
}
$balance = Db::call('sp_run_detail',[$admin,$old,0])[1][0];
check('earlier output excluded from issue balance', $balance['to_issue']>0 && $balance['to_issue']<$balance['target']);
$beforeOld=stock($rm);
step('issue only outstanding recipe quantity', fn()=>Db::call('sp_run_transfer',[$admin,$old,'ISSUE',$rm,$lot,$balance['to_issue'],0]));
step('finish earlier job', fn()=>Db::call('sp_production_record',[$admin,$old,'METERS',$balance['planned_qty']-10,10]));
check('old metres are not charged again',num($beforeOld-stock($rm))===num($balance['to_issue']));
echo "\n== Stage 7 inspections and rework\n";
$qualityBatch=one('SELECT batch_id FROM v_run_summary WHERE job_card_id=?',[$run]);
$qualityNo=one('SELECT batch_number FROM batches WHERE id=?',[$qualityBatch]);
$currentSerial=one('SELECT serial FROM production_cartons WHERE job_id=? AND void_at IS NULL',[$run]);
$queue = fn()=>Db::call('sp_qc_batch',[$admin,$qualityNo])[0][0];
check('released batch waits for inspection',$queue()['verdict']==='WAITING');
$oldRevision=$queue()['revision'];
Db::pdo()->prepare("INSERT INTO qc_specs(item_id,parameter,min_value,max_value) VALUES(?,'PIN',4,4.05)")->execute([$fg]);
refuses('legacy path cannot approve production',fn()=>Db::callOut('sp_qc_submit',[$admin,$qualityNo,'PASS',5,'{}',null,null]),'production inspection');
refuses('no approval with missing readings',fn()=>$inspect($run,'PASS',[]),'every active');
refuses('no approval with bad fitting',fn()=>$inspect($run,'PASS',['FITTING'=>'NOT_OK']+$readings),'out-of-spec');
refuses('no approval with out-of-range pin',fn()=>$inspect($run,'PASS',['PIN'=>'4.051']+$readings),'out-of-spec');
refuses('cannot sample a voided carton',fn()=>$inspect($run,'PASS',$readings,'',$pc),'current carton');
$firstQC=step('approve sampled carton and batch',fn()=>$inspect($run,'PASS',$readings,'',$currentSerial));
refuses('duplicate verdict blocked',fn()=>$inspect($run,'PASS',$readings,'',null,null,$oldRevision),'decision changed');
refuses('approved sample stays on record',fn()=>Db::call('sp_run_carton',[$admin,$run,5,null,null,null,$currentSerial,'Correction']),'QC hold');
$sheet=Db::callOut('sp_qc_sheet_open',[$admin,$run,null,null,null,null,null,null,null,null])[0];
$addReading=fn($values)=>Db::callOut('sp_qc_sheet_add_row',[$admin,$sheet,null,json_encode(array_map(fn($k,$v)=>['code'=>$k,'value'=>$v],array_keys($values),array_values($values)))])[0];
$badRow=step('record out of range sheet reading',fn()=>$addReading(['PIN'=>'9.9']));
check('bad sheet puts approved batch on hold',$queue()['verdict']==='HOLD');
refuses('hold blocks packing',fn()=>Db::call('sp_dispatch_check_batch',[$converted,$qualityBatch,1,1]),'QC must pass');
step('reject with measured defect',fn()=>$inspect($run,'REJECT',[],'Pin oversized',$currentSerial,$badRow));
refuses('rejection cannot be overwritten by pass',fn()=>$inspect($run,'PASS',$readings),'needs rework');
$rework=step('open a correction run',fn()=>$inspect($run,'REWORK',[],'Correct pin',$currentSerial));
$runStep=fn($action,$qty=null,$note=null)=>Db::call('sp_rework_step',[$admin,$rework,$action,$qty,$note]);
$beforeRework=stock($fg);
refuses('cannot finish before starting',fn()=>$runStep('FINISH',1,'Test'),'status changed');
step('start rework',fn()=>$runStep('START'));
refuses('QC cannot override running rework',fn()=>$inspect($run,'PASS',$readings),'finish rework');
refuses('correction bounded by batch',fn()=>$runStep('FINISH',999,'Test'),'within the batch');
step('submit corrected batch',fn()=>$runStep('FINISH',9,'Pin corrected'));
check('rework needs reinspection and preserves stock',$queue()['verdict']==='RECHECK' && stock($fg)===$beforeRework);
refuses('failed old reading cannot sign reinspection',fn()=>$inspect($run,'PASS',[],'',null,$badRow),'fresh reading');
$daily=fn($first,$supervisor)=>Db::callOut('sp_qc_daily_open',[$admin,$run,null,900,'Black',$first,$supervisor,'[]'])[0];
refuses('supervisor required',fn()=>$daily(36,''),'supervisor name');
$todaySheet=step('start daily QC at R-36',fn()=>$daily(36,'Shift Lead'));
check('same job resumes today’s sheet',$daily(36,'Shift Lead')===$todaySheet);
$dailyHeader=Db::call('sp_qc_sheet_get',[$admin,$todaySheet])[0][0];
$dailyReading=fn($serial)=>Db::callOut('sp_qc_sheet_add_row',[$admin,$todaySheet,null,json_encode([
    'serial'=>$serial,'supervisor'=>'Shift Lead','carton'=>$currentSerial,
    'readings'=>array_map(fn($k,$v)=>['code'=>$k,'value'=>$v],array_keys($readings),array_values($readings))
])])[0];
$freshRow=step('record fresh readings',fn()=>$dailyReading(36));
refuses('cannot reuse reading serial',fn()=>$dailyReading(36),'latest serial');
refuses('cannot reuse linked carton',fn()=>$dailyReading(37),'unlinked carton');
refuses('sample follows the reading',fn()=>$inspect($run,'PASS',[],'Corrected',null,$freshRow),'carton linked');
$newReport=step('fresh inspection closes rework',fn()=>$inspect($run,'PASS',$capa,'Corrected',$currentSerial,$freshRow));
$detail=Db::call('sp_qc_report',[$admin,$newReport])[0][0];
check('report has daily serial and supervisor',(int)$detail['serial_no']===36 && $detail['supervisor']==='Shift Lead');
try {
    Db::pdo()->exec('SET timestamp=UNIX_TIMESTAMP()+86400');
    refuses('prior sheet cannot receive next day readings',fn()=>$dailyReading(37),'today');
    refuses('next day cannot reuse R-36',fn()=>$daily(36,'Shift Lead'),'already been used');
    $nextSheet=step('start next daily sheet',fn()=>$daily(37,'Shift Lead'));
    $nextHeader=Db::call('sp_qc_sheet_get',[$admin,$nextSheet])[0][0];
    check('MANF changes while order DTD stays fixed',$dailyHeader['dtd']===$nextHeader['dtd']
        && $dailyHeader['mfg_date']!==$nextHeader['mfg_date'] && (int)$nextHeader['start_serial']===37);
    step('approved batch passes packing gate',fn()=>Db::call('sp_dispatch_check_batch',[$converted,$qualityBatch,1,1]));
    step('new daily reading fails fitting',fn()=>Db::callOut('sp_qc_sheet_add_row',[$admin,$nextSheet,null,json_encode([
        'serial'=>37,'supervisor'=>'Second Lead','carton'=>'','readings'=>[['code'=>'FITTING','value'=>'NOT_OK']]
    ])]));
    $hold=Db::call('sp_qc_report',[$admin,$queue()['previous_id']]);
    check('automatic hold links serial, supervisor and failing value',$hold[0][0]['status']==='PENDING'
        && $hold[0][0]['sheet_id']===$nextSheet && $hold[0][0]['supervisor']==='Second Lead'
        && str_contains($hold[0][0]['rework_notes'],'R-37') && $hold[2][0]['reading']==='NOT_OK');
} finally {
    Db::pdo()->exec('SET timestamp=DEFAULT');
}
check('linked rework history and QC result',one('SELECT result_id FROM qc_rework WHERE report_id=?',[$rework])===$newReport && $queue()['verdict']==='HOLD');
$scrapped=step('scrap scheduled batch',fn()=>$inspect($run,'SCRAP',[],'Batch destroyed'));
Db::pdo()->prepare("INSERT INTO stock_ledger_entries(item_id,warehouse,quantity,movement_type,notes) VALUES(?,'MAIN',1000,'ADJUSTMENT_IN','Replacement test')")->execute([$rm]);
$replacementDay=App\Core\SlotPlanner::workingDay(date('Y-m-d',strtotime('+100 days')),[]);
$replace=fn()=>Db::call('sp_replace_scrap',[$admin,$scrapped,$replacementDay,App\Core\SlotPlanner::workingDay($replacementDay,[],1)]);
step('owner replaces scrapped batch',$replace);
refuses('scrap replaced only once',$replace,'unreplaced');
$replacementJob=one('SELECT j.id FROM replacement_runs r JOIN job_cards j ON j.work_order_id=r.replacement_wo WHERE r.report_id=?',[$scrapped]);
check('replacement needs fresh material',(float)one('SELECT SUM(to_issue) FROM v_run_need WHERE job_id=?',[$replacementJob])>0);
refuses('released dates cannot be cleared',fn()=>Db::call('sp_job_card_unplan',[$admin,$replacementJob]),'Reschedule');
foreach (['WORK ORDER'=>'SELECT work_order_number FROM work_orders','CARTON'=>'SELECT serial FROM production_cartons',
    'QC'=>'SELECT report_number FROM quality_inspections','SHEET'=>'SELECT sheet_number FROM qc_sheets',
    'DISPATCH'=>'SELECT dn_number FROM delivery_notes','LABEL'=>'SELECT carton_code FROM carton_labels',
    'PAYMENT'=>'SELECT payment_number FROM payment_entries'] as $kind=>$sql) {
    $term=one($sql.' LIMIT 1');
    foreach (['sp_search','sp_search_suggest'] as $search) {
        check("$search finds $kind",in_array($kind,array_column(Db::rows($search,[$admin,$term]),'kind'),true));
    }
}
check('dispatch cannot find payment records', !in_array('PAYMENT',array_column(Db::rows('sp_search',[$packer,$term]),'kind'),true));
$home=Db::row('sp_dashboard',[$admin]);
$books=Db::row('sp_books_dashboard',[$admin]);
check('Home matches Books', $home['receivables']===$books['receivables'] && $home['payables']===$books['payables']
    && $home['sales_this_month']===$books['sales_month']);
putenv('HPOS_PUSH_DRY_RUN');

printf("\n%d passed, %d failed\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
