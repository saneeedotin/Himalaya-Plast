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
        $sets = Db::call('sp_collection_list', [$this->uid(), $order ?: null]);
        $rows = $sets[0];
        $owner = $order ? $this->must($rows[0] ?? null)['is_owner'] : $sets[1][0]['is_owner'];
        $this->render('collections/index', [
            'title'=>'BookKeeper follow-up', 'rows'=>$rows, 'order'=>$order,
            'editable'=>$owner && can('Accounts','update'),
            'pending'=>$sets[2] ?? [], 'history'=>$order ? $sets[1] : [],
        ]);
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
        [$rows,$access] = Db::call('sp_collection_list', [$this->uid(), null]);
        if (!$access[0]['is_owner']) {
            throw new AppError('Forbidden: only the workflow owner can review collections.');
        }
        $orders = array_column($rows, null, 'id');
        $options = [];
        foreach ($orders as $id=>$o) {
            $options[$id] = implode(' · ', array_filter([$o['order_number'],$o['customer_name'],$o['po_number'],$o['notes']]));
        }
        $doc = $fid ? $this->must(Db::row('sp_collection_file', [$this->uid(),$fid])) : null;
        if ($doc && $doc['order_id']) {
            redirect('/collections?order='.$doc['order_id']);
        }
        $parsed = $doc ? json_decode($doc['parsed'], true, 512, JSON_THROW_ON_ERROR) : [];
        $old = null;
        if ($entry) {
            $old = $this->must(array_column($rows,null,'entry_id')[$entry] ?? null);
        } elseif ($doc) {
            $matches = [];
            foreach ($orders as $id=>$o) {
                if ((!empty($parsed['order']) && !strcasecmp($parsed['order'],$o['order_number'])) ||
                    (!empty($parsed['po']) && !strcasecmp($parsed['po'],(string)$o['po_number'])) ||
                    (!empty($parsed['note']) && in_array($parsed['note'],explode(',',(string)$o['notes']),true))) {
                    $matches[$id] = true;
                }
            }
            $invoices = array_values(array_filter($rows, static fn($r) => $r['invoice_no'] &&
                !strcasecmp($r['invoice_no'],$parsed['invoice_no'] ?? '') &&
                (empty($parsed['invoice_date']) || $parsed['invoice_date']===$r['invoice_date'])));
            foreach ($invoices as $i) {
                $matches[$i['id']] = true;
            }
            $order = count($matches)===1 ? array_key_first($matches) : '';
            $buyer = $orders[$order]['gstin'] ?? '';
            if ($buyer && !empty($parsed['gstins']) && !in_array($buyer,$parsed['gstins'],true)) {
                $order = '';
                $parsed['warnings'][] = 'Customer GSTIN differs. Check the buyer before selecting an order.';
            }
            if ($order && count($invoices)===1) {
                $old = $invoices[0];
            } elseif (!$order || $invoices) {
                $parsed['warnings'][] = 'No unique match. Verify the invoice and choose the correct dispatched order.';
            }
        }
        $values = $parsed + ($old ?? []);
        if ($doc) {
            $values['reason'] = 'Verified against '.$doc['filename'];
        }
        $values['order_id'] = $old['id'] ?? $order;
        $values['previous'] = $old['entry_id'] ?? '';
        if ($old && isset($parsed['receipt']) && !isset($parsed['received'])) {
            $values['received'] = '';
        }
        if ($doc && !empty($parsed['total']) && $old && (float)$parsed['total'] !== (float)$old['total']) {
            $parsed['warnings'][] = 'The invoice amount has changed. Check the previous amount below.';
        }
        return ['title'=>'Review collection','options'=>$options,'old'=>$old,'values'=>$values,
            'file'=>$fid,'filename'=>$doc['filename'] ?? '', 'parsed'=>$parsed,
            'existing'=>array_filter($rows,static fn($row)=>$row['entry_id']!==null)];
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
