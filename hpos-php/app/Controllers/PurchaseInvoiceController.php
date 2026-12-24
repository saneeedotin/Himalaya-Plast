<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AppError;
use App\Core\Db;
use App\Core\Flash;

/** Supplier bills. */
final class PurchaseInvoiceController extends Controller
{
    public function index(): void
    {
        $status = (string) ($_GET['status'] ?? '');
        $status = isset(InvoiceController::STATUSES[$status]) ? $status : null;
        $this->render('purchase_invoices/index', ['title' => 'Purchase invoices', 'invoices' => Db::rows('sp_purchase_invoice_list', [$this->uid(), $status]), 'status' => $status]);
    }

    public function create(): void
    {
        $this->render('purchase_invoices/form', $this->formData([
            'supplier_id' => $this->idParam('supplier'), 'receipt_id' => $this->idParam('receipt'),
            'request_key' => bin2hex(random_bytes(16)),
        ], [], true));
    }

    public function store(): void
    {
        $row = ['receipt_id'=>$this->str('receipt_id'), 'request_key'=>$this->str('request_key') ?: bin2hex(random_bytes(16)),
                'supplier_id' => $this->str('supplier_id'), 'invoice_date' => $this->str('invoice_date'), 'due_date' => $this->str('due_date'), 'total_amount' => $this->str('total_amount')];
        $ids = (array) ($_POST['item_id'] ?? []);
        $qtys = (array) ($_POST['qty'] ?? []);
        $rates = (array) ($_POST['rate'] ?? []);
        $taxes = (array) ($_POST['tax_rate'] ?? []);
        $lines = [];
        foreach ($ids as $i => $id) {
            $l = ['item_id' => trim((string) $id), 'qty' => trim((string) ($qtys[$i] ?? '')), 'rate' => trim((string) ($rates[$i] ?? '')), 'tax_rate' => trim((string) ($taxes[$i] ?? ''))];
            if ($l['item_id'] !== '' || $l['qty'] !== '' || $l['rate'] !== '') {
                $lines[] = $l;
            }
        }
        $this->saving(function () use ($row, $lines) {
            if ($row['supplier_id'] === '') {
                throw new AppError('Choose a supplier.');
            }
            if (!preg_match('/^[a-f0-9]{32}$/D',$row['request_key'])) {
                throw new AppError('Open a new bill form and retry.');
            }
            $items = [];
            foreach ($lines as $l) {
                if ($l['item_id'] === '' || !preg_match('/^\d{1,13}(\.\d{1,3})?$/D', $l['qty']) || (float) $l['qty'] <= 0 || !preg_match('/^\d{1,14}(\.\d{1,2})?$/D', $l['rate'])
                    || ($l['tax_rate'] !== '' && (!preg_match('/^\d{1,3}(\.\d{1,2})?$/D', $l['tax_rate']) || (float) $l['tax_rate'] > 100))) {
                    throw new AppError('Every line needs an item, a quantity above zero, a rate and a tax rate from 0 to 100. Use up to three decimal places for quantity and two for rates.');
                }
                $items[] = ['itemId' => $l['item_id'], 'qty' => $l['qty'], 'rate' => $l['rate'], 'taxRate' => $l['tax_rate'] === '' ? '18' : $l['tax_rate']];
            }
            if (!$items && (!preg_match('/^\d{1,14}(\.\d{1,2})?$/D', $row['total_amount']) || (float) $row['total_amount'] <= 0)) {
                throw new AppError('Enter the lines from the bill, or just its total amount.');
            }
            try {
                $id = (string) Db::callOut('sp_bill_save', [
                    $this->uid(), $row['supplier_id'], $this->dt('invoice_date'), $this->dt('due_date'),
                    $items ? null : $row['total_amount'], json_encode($items, JSON_THROW_ON_ERROR),
                    $row['receipt_id'] ?: null, $row['request_key'],
                ])[0];
            } catch (\PDOException $e) {
                error_log('Supplier bill save failed. SQLSTATE '.$e->getCode().' / '.($e->errorInfo[1] ?? ''));
                throw new AppError('Could not confirm the save. Retry with the same form to avoid a duplicate.');
            }
            if ($this->str('post_now') === '1' && can('Accounts', 'update')) {
                $this->postSavedBill($id);
            } else {
                Flash::success('Supplier bill saved.');
            }
            redirect('/purchase-invoices/' . $id);
        }, 'purchase_invoices/form', fn() => $this->formData($row, $lines));
    }

    /** A lost redirect can cause a browser to retry the original save and post. */
    private function postSavedBill(string $id): void
    {
        try {
            Db::call('sp_purchase_invoice_submit', [$this->uid(), $id]);
            Flash::success('Supplier bill posted.');
        } catch (AppError $e) {
            $bill = Db::row('sp_purchase_invoice_get', [$this->uid(), $id]);
            if (in_array($bill['status'] ?? null, ['UNPAID', 'PARTIAL', 'PAID'], true)) {
                Flash::success('This bill was already posted. No duplicate was created.');
            } else {
                Flash::error('Bill saved. Posting failed. ' . $e->getMessage());
            }
        } catch (\PDOException $e) {
            error_log('Supplier bill posting failed. SQLSTATE '.$e->getCode().' / '.($e->errorInfo[1] ?? ''));
            Flash::error('Bill saved. Check its status before posting again.');
        }
    }

    public function show(array $p): void
    {
        $sets = Db::call('sp_purchase_invoice_get', [$this->uid(), $p['id']]);
        $inv = $this->must($sets[0][0] ?? null);
        $this->render('purchase_invoices/show', ['title' => $inv['invoice_number'], 'inv' => $inv, 'lines' => $sets[1] ?? [], 'payments' => $sets[2] ?? []]);
    }

    public function submit(array $p): void
    {
        Db::call('sp_purchase_invoice_submit', [$this->uid(), $p['id']]);
        Flash::success('Bill posted. It now shows under payables.');
        redirect('/purchase-invoices/' . $p['id']);
    }

    public function cancel(array $p): void
    {
        Db::call('sp_purchase_invoice_cancel', [$this->uid(), $p['id']]);
        Flash::success('Bill cancelled.');
        redirect('/purchase-invoices/' . $p['id']);
    }

    private function formData(array $row, array $lines, bool $prefill=false): array
    {
        $sets=Db::call('sp_bill_receipts',[$this->uid(),$row['receipt_id'] ?: null]);
        $receipts=[];
        foreach ($sets[0] as $receipt) {
            $receipts[$receipt['id']]=$receipt['receipt_number'].' · '.$receipt['po_number'].' · '.$receipt['name'];
            if ($prefill && $receipt['id']===$row['receipt_id']) {
                $row['supplier_id']=$receipt['supplier_id'];
                $lines=$sets[1];
            }
        }
        $suppliers = [];
        foreach (Db::rows('sp_supplier_list', [$this->uid()]) as $s) {
            $suppliers[$s['id']] = $s['name'];
        }
        $items = [];
        if (can('Items', 'read')) {
            foreach (Db::rows('sp_item_list', [$this->uid(), null]) as $i) {
                $items[$i['id']] = $i['code'] . ' ' . $i['name'] . ' (' . $i['uom'] . ')';
            }
        }
        return ['title' => 'New supplier bill', 'receipts'=>$receipts, 'row' => $row, 'suppliers' => $suppliers, 'items' => $items, 'lines' => $lines ?: [['item_id' => '', 'qty' => '', 'rate' => '', 'tax_rate' => '']]];
    }
}
