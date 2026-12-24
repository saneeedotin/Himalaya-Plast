<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Db;
use App\Core\View;

/** Posted lines are immutable. Accounts may attach official document references. */
final class InvoiceController extends Controller
{
    public const STATUSES = ['DRAFT' => 'Draft', 'UNPAID' => 'Unpaid', 'PARTIAL' => 'Part paid', 'PAID' => 'Paid', 'CANCELLED' => 'Cancelled'];

    public function index(): void
    {
        $status = (string) ($_GET['status'] ?? '');
        $status = isset(self::STATUSES[$status]) ? $status : null;
        $this->render('invoices/index', ['title' => 'Invoice history', 'invoices' => Db::rows('sp_sales_invoice_list', [$this->uid(), $status]), 'status' => $status]);
    }

    public function show(array $p): void
    {
        [$inv, $lines, $payments] = $this->load($p['id']);
        $this->render('invoices/show', ['title' => $inv['invoice_number'], 'inv' => $inv, 'lines' => $lines, 'payments' => $payments]);
    }

    public function references(array $p): void
    {
        $eway = $this->nul('eway');
        $irn = $this->nul('irn');
        if (($eway === null && $irn === null) || ($eway !== null && !preg_match('/^[0-9]{12}$/D',$eway))
            || ($irn !== null && !preg_match('/^[a-fA-F0-9]{64}$/D',$irn))) {
            throw new \App\Core\AppError('Enter the issued 12-digit e-way bill number or 64-character invoice reference.');
        }
        Db::call('sp_shipment_references',[$this->uid(),$p['id'],$irn,$eway]);
        \App\Core\Flash::success('Invoice references saved.');
        redirect('/invoices/'.$p['id']);
    }

    public function print(array $p): void
    {
        [$inv, $lines] = $this->load($p['id']);
        $settings = [];
        foreach (Db::rows('sp_settings_list', [$this->uid()]) as $s) {
            $settings[$s['setting_key']] = $s['setting_value'];
        }
        View::render('invoices/print', ['title' => $inv['invoice_number'], 'inv' => $inv, 'lines' => $lines, 'settings' => $settings], 'bare');
    }

    /** @return array{0:array,1:list<array>,2:list<array>} */
    private function load(string $id): array
    {
        $sets = Db::call('sp_sales_invoice_get', [$this->uid(), $id]);
        return [$this->must($sets[0][0] ?? null), $sets[1] ?? [], $sets[2] ?? []];
    }
}
