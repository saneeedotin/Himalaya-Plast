<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AppError;
use App\Core\Db;
use App\Core\Flash;

final class PackingController extends Controller
{
    public function index(): void
    {
        $sets = Db::call('sp_packing_queue', [$this->uid()]);
        $this->render('packing/index', ['title'=>'Finished goods and packing', 'orders'=>$sets[0], 'history'=>$sets[1]]);
    }

    private function detail(string $id): array
    {
        $page = $this->pageNumber();
        $sets = Db::call('sp_packing_get_page', [$this->uid(),$id,($page-1)*100]);
        $order = $this->must($sets[0][0] ?? null);
        return ['title'=>'Packing · '.$order['order_number'], 'order'=>$order, 'lines'=>$sets[1],
            'batches'=>$sets[2], 'page'=>$page, 'cartons'=>$sets[3], 'jobs'=>$sets[4], 'notes'=>$sets[5]];
    }

    public function show(array $p): void
    {
        $this->render('packing/show', $this->detail($p['id']));
    }

    public function check(array $p): void
    {
        $id = $p['id'];
        $this->saving(function () use ($id) {
            $action = $this->str('action');
            if (mb_strlen($this->str('serial'))>60 || mb_strlen($this->str('reason'))>200) {
                throw new AppError('Check the serial or correction reason.');
            }
            if (!in_array($action, ['RESET','DEFER','INCLUDE'], true)) {
                foreach (['metres','weight'] as $field) {
                    if (!preg_match('/^\d{1,9}(\.\d{1,3})?$/D',$this->str($field)) || (float)$this->str($field)<=0) {
                        throw new AppError('Enter positive length and weight with up to three decimal places.');
                    }
                }
            }
            $row = Db::row('sp_packing_check', [$this->uid(),$id,$this->str('serial'),$this->num('metres'),
                $this->num('weight'),$action,$this->nul('reason')]);
            Flash::success($row['serial'].match($action) {
                'DEFER'=>' saved for later.', 'INCLUDE'=>' included in this shipment.',
                'RESET'=>' reopened for checking.', 'KEEP'=>' set aside in stock.', default=>' verified for packing.',
            });
            redirect('/packing/'.$id.'#check');
        }, 'packing/show', fn() => $this->detail($id)+['input'=>$_POST]);
    }

    public function finish(array $p): void
    {
        $id = $p['id'];
        $this->saving(function () use ($id) {
            if (!preg_match('/^[1-9]\d{0,7}$/D',$this->str('count'))) throw new AppError('Enter the physical carton count.');
            if (mb_strlen($this->str('storage'))>240 || mb_strlen($this->str('split'))>240) {
                throw new AppError('Use up to 240 characters for each note.');
            }
            $note = Db::callOut('sp_packing_shipment', [$this->uid(),$id,(int)$this->str('count'),
                $this->nul('storage'),$this->nul('split'), (int)($this->str('partial')==='1')])[0];
            Flash::success('Packing verified. The delivery note and barcode labels are ready.');
            redirect('/dispatch/'.$note);
        }, 'packing/show', fn() => $this->detail($id)+['input'=>$_POST]);
    }
}
