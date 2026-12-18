<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AppError;
use App\Core\Db;
use App\Core\Flash;

/** The receiving page and intake of raw material without a purchase order. */
final class ScanController extends Controller
{
    public function receiveForm(): void
    {
        $canReceive = can('Stock', 'create');
        $canReadOrders = can('PurchaseOrders', 'read');
        if (!$canReceive && !$canReadOrders) {
            throw new AppError('Forbidden: you do not have access to receiving.');
        }

        $items = $orders = [];
        if ($canReceive) {
            foreach (Db::rows('sp_item_list', [$this->uid(), 'RAW_MATERIAL']) as $i) {
                $items[$i['code']] = $i['code'] . ' ' . $i['name'] . ' (' . $i['uom'] . ')';
            }
        }
        if ($canReadOrders && can('PurchaseOrders', 'update')) {
            foreach (Db::rows('sp_po_list', [$this->uid()]) as $po) {
                if (in_array($po['status'], ['SUBMITTED','PARTIAL'], true)) {
                    $orders[$po['id']] = $po['po_number'] . ' · ' . $po['supplier_name'];
                }
            }
        }
        $selected = $this->idParam('po');
        $this->render('scan/receive', [
            'balance'=>isset($orders[$selected]) ? Db::rows('sp_receipt_balance',[$this->uid(),$selected]) : [],
            'title' => 'Receive materials', 'canReceive' => $canReceive, 'canReadOrders' => $canReadOrders,
            'item' => (string) ($_GET['item'] ?? ''), 'order' => $this->idParam('po'), 'items' => $items, 'orders' => $orders,
            'receipts' => $canReadOrders ? Db::rows('sp_grn_list', [$this->uid()]) : [],
        ]);
    }

    /**
     * Receive a lot of raw material: a number of bags of one weight each. The lot reference (the supplier's lot or bill
     * number, or a barcode if the bag has one) is optional; without it the lot gets the next serial number.
     */
    public function receive(): void
    {
        $code = $this->str('item_code');
        $lot = $this->str('lot') ?: $this->str('barcode');
        $weight = $this->str('qty');
        $bags = $this->str('bags') === '' ? '1' : $this->str('bags');
        if ($code === '') {
            throw new AppError('Choose the raw material.');
        }
        if (!ctype_digit($bags) || (int) $bags < 1 || (int) $bags > 1000) {
            throw new AppError('The number of bags is a whole number from 1 to 1,000.');
        }
        if (!is_numeric($weight) || (float) $weight <= 0) {
            throw new AppError('Enter the weight of one bag above zero.');
        }
        if (mb_strlen($lot) > 60) {
            throw new AppError('The lot reference can be up to 60 characters.');
        }
        $total = (string) round((int) $bags * (float) $weight, 3);
        $res = Db::row('sp_stock_receive_rm_bag', [$this->uid(), $lot, $code, $total]);
        Flash::success('Received ' . trim_zeros($res['qty'] ?? $total) . ' of ' . ($res['material'] ?? $code) . ' as lot ' . ($res['batch_number'] ?? $lot) . '.');
        redirect('/stock/receive?item=' . rawurlencode($code));
    }

}
