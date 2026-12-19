<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AppError;
use App\Core\Db;
use App\Core\Flash;
use App\Core\PoReader;

final class CollectionController extends Controller
{
    public function index(): void
    {
        $order = $this->idParam('order');
        $page = max(1,min(1000000,(int)($_GET['page'] ?? 1)));
        $filePage = max(1,min(1000000,(int)($_GET['files'] ?? 1)));
        $archive = !empty($_GET['archive']);
        $filter = is_string($_GET['view'] ?? null) ? substr($_GET['view'],0,16) : 'all';
        $sets = $order ? Db::call('sp_collection_list', [$this->uid(), $order])
            : Db::call('sp_collection_page',[$this->uid(),$filter,($page-1)*50,(int)$archive,($filePage-1)*20]);
        $rows = $sets[0];
        $owner = $order ? $this->must($rows[0] ?? null)['is_owner'] : $sets[1][0]['is_owner'];
        $this->render('collections/index', [
            'title'=>'BookKeeper follow-up', 'rows'=>$rows, 'order'=>$order,
            'editable'=>$owner && can('Accounts','update'),
            'summary'=>$order ? null : $sets[1][0], 'storage'=>$sets[3][0]['storage_bytes'] ?? null,
            'page'=>$page,'filePage'=>$filePage,'archive'=>$archive,'filter'=>$filter,
            'pending'=>$sets[2] ?? [], 'history'=>$order ? $sets[1] : [],
        ]);
    }

    public function archive(array $p): void
    {
        $hide = $this->str('hide')==='1';
        Db::call('sp_collection_archive', [$this->uid(),$p['id'],(int)$hide]);
        Flash::success($hide ? 'Upload archived. The original is retained.' : 'Upload restored.');
        redirect('/collections');
    }

    public function upload(): void
    {
        $file = PoReader::upload($_FILES['document'] ?? [], true);
        $saved = Db::row('sp_collection_upload', [$this->uid(), ...$file]);
        if ($saved['order_id']) {
            Flash::success('This document is already recorded. Opened its history.');
            redirect('/collections?order='.$saved['order_id']);
        }
        redirect('/collections/review?file='.$saved['id']);
    }

    public function original(array $p): void
    {
        $doc = $this->must(Db::row('sp_collection_file', [$this->uid(), $p['id']]));
        header('Content-Type: '.$doc['mime']);
        header("Content-Disposition: attachment; filename*=UTF-8''".rawurlencode($doc['filename']));
        header('Cache-Control: private, no-store');
        echo $doc['content'];
        exit;
    }

    private function reviewData(string $fid, string $entry, string $order): array
    {
        $doc = $fid ? $this->must(Db::row('sp_collection_file', [$this->uid(),$fid])) : null;
        if ($doc && $doc['order_id']) {
            redirect('/collections?order='.$doc['order_id']);
        }
        $parsed = $doc ? json_decode($doc['parsed'], true, 512, JSON_THROW_ON_ERROR) : [];
        $search = is_string($_GET['search'] ?? null) ? mb_substr(trim($_GET['search']),0,120) : '';
        [$recent,$matches] = Db::call('sp_collection_lookup',[$this->uid(),$order ?: null,$entry ?: null,$search,
            json_encode(array_intersect_key($parsed,array_flip(['order','po','note','invoice_no'])),JSON_THROW_ON_ERROR)]);
        $rows = array_merge($recent, $matches);
        $orders = array_column($rows, null, 'id');
        $options = [];
        foreach ($orders as $id=>$o) {
            $options[$id] = implode(' · ', array_filter([$o['order_number'],$o['customer_name'],$o['po_number'],$o['notes']]));
        }
        $old = $entry ? $this->must(array_column($rows,null,'entry_id')[$entry] ?? null) : null;
        [$values,$parsed,$old] = \App\Core\CollectionReview::suggest($matches,$parsed,$order,$old,$doc);
        return ['title'=>'Review collection','options'=>$options,'old'=>$old,'values'=>$values,
            'file'=>$fid,'filename'=>$doc['filename'] ?? '', 'parsed'=>$parsed,
            'search'=>$search,'existing'=>array_column(array_filter($rows,static fn($row)=>$row['entry_id']!==null),null,'entry_id')];
    }

    public function review(): void
    {
        $this->render('collections/review', $this->reviewData($this->idParam('file'), (string)($_GET['entry'] ?? ''), $this->idParam('order')));
    }

    public function save(): void
    {
        $file = $this->str('file');
        $previous = $this->str('previous');
        $order = $this->str('order_id');
        $data = $this->reviewData($file,$previous,$order);
        $data['values'] = array_filter($_POST,'is_string');
        $this->saving(function () use ($file,$previous,$order,$data) {
            if (!$this->str('verified') || !isset($data['options'][$order]) ||
                ($data['old'] && $data['old']['id'] !== $order)) {
                throw new AppError('Verify the dispatched order and evidence before confirming.');
            }
            foreach (['invoice_date','due_date','received_on'] as $k) {
                $v = $this->str($k);
                if (!$v && $k==='received_on') continue;
                if (!preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D',$v,$m) || !checkdate((int)$m[2],(int)$m[3],(int)$m[1])) {
                    throw new AppError('Enter valid dates.');
                }
            }
            foreach (['total','received'] as $k) {
                if ($k==='received' && $this->nul($k)===null) continue;
                if (!preg_match('/^\d{1,14}(\.\d{1,2})?$/D',$this->str($k))) {
                    throw new AppError('Use rupees with up to two decimal places.');
                }
            }
            if (mb_strlen($this->str('invoice_no'))>100 || mb_strlen($this->str('reason'))>500 || mb_strlen($this->str('reference_no'))>120) {
                throw new AppError('Shorten the invoice number, reference or reason.');
            }
            Db::call('sp_collection_save',[$this->uid(),$order,$previous ?: null,$file ?: null,
                $this->str('invoice_no'),$this->str('invoice_date'),$this->str('due_date'),$this->str('total'),
                $this->nul('received'),$this->nul('received_on'),$this->nul('reference_no'),$this->str('reason'),
                $this->str('void')==='1' ? 1 : 0]);
            Flash::success('Follow-up saved. Accounting entries are unchanged.');
            redirect('/collections?order='.$order);
        },'collections/review',$data);
    }
}
