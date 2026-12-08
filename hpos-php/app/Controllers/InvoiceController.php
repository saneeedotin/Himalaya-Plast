<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Db;
use App\Core\View;

/** Read-only access to existing sales invoices. */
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
