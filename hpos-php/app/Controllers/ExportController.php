<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AppError;
use App\Core\Csv;
use App\Core\Db;

/** Accounting exports: Book Keeper CSV and a TallyPrime XML voucher. The database returns rows; this formats them. */
final class ExportController extends Controller
{
    public function index(): void
    {
        $orders = array_values(array_filter(
            Db::rows('sp_order_list', [$this->uid(), null]),
            static fn (array $o): bool => in_array($o['status'], ['CONFIRMED', 'APPROVED', 'IN_PRODUCTION', 'READY_TO_DISPATCH', 'DISPATCH_PREP', 'DISPATCHED', 'COMPLETED'], true)
        ));
        $this->render('exports/index', ['title' => 'Accounting exports', 'orders' => $orders]);
    }

    public function bookkeeper(): void
    {
        $order = $this->orderId();
        $type = ($_GET['type'] ?? '') === 'MATERIAL_CONSUMPTION' ? 'MATERIAL_CONSUMPTION' : 'SALES_INVOICE';
        $rows = Db::rows('sp_export_bookkeeper', [$this->uid(), $order, $type]);
        if (!$rows) {
            throw new AppError($type === 'MATERIAL_CONSUMPTION' ? 'No raw material has been consumed for this order yet.' : 'There is no posted invoice for this order. Check Dispatch and Collections.');
        }
        $header = array_keys($rows[0]);
        $label = $rows[0]['voucher_no'] ?? $order;
        Csv::send(strtolower($type) . '_' . $label . '.csv', $header, array_map('array_values', $rows));
    }

    public function tally(): void
    {
        $order = $this->orderId();
        $rows = Db::rows('sp_export_tally', [$this->uid(), $order, null]);
        if (!$rows) {
            throw new AppError('There is no posted invoice for this order. Check Dispatch and Collections.');
        }
        // The procedure returns each order line once, even if two lines look identical.
        $lines = $rows;
        $first = $lines[0];
        $company = 'Himalaya Plast';
        foreach (Db::rows('sp_settings_list', [$this->uid()]) as $s) {
            if ($s['setting_key'] === 'company_name' && $s['setting_value'] !== '') {
                $company = $s['setting_value'];
            }
        }
        $xml = $this->tallyXml($company, $lines);

        try {
            Db::call('sp_tally_sync_log', [$this->uid(), 'SALES_ORDER', $order, $xml, 'EXPORTED', null]);
        } catch (\Throwable $e) {
            error_log('[hpos] tally log failed: ' . $e->getMessage());
        }
        header('Content-Type: application/xml; charset=UTF-8');
        header('Content-Disposition: attachment; filename="tally_' . preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $first['voucher_no']) . '.xml"');
        echo $xml;
        exit;
    }

    private function orderId(): string
    {
        $id = (string) ($_GET['order'] ?? '');
        if (!preg_match('/^[0-9a-f-]{36}$/i', $id)) {
            throw new AppError('Choose an order.');
        }
        return $id;
    }

    /**
     * Emit a separate balanced voucher for each posted invoice, including split shipments.
     *
     * @param list<array<string,mixed>> $lines
     */
    private function tallyXml(string $company, array $lines): string
    {
        $w = new \XMLWriter();
        $w->openMemory();
        $w->setIndent(true);
        $w->startDocument('1.0', 'UTF-8');
        $w->startElement('ENVELOPE');
        $w->startElement('HEADER');
        $w->writeElement('TALLYREQUEST', 'Import Data');
        $w->endElement();
        $w->startElement('BODY');
        $w->startElement('IMPORTDATA');
        $w->startElement('REQUESTDESC');
        $w->writeElement('REPORTNAME', 'Vouchers');
        $w->startElement('STATICVARIABLES');
        $w->writeElement('SVCURRENTCOMPANY', $company);
        $w->endElement();
        $w->endElement();
        $w->startElement('REQUESTDATA');
        $vouchers = [];
        foreach ($lines as $line) {
            $vouchers[$line['voucher_no']][] = $line;
        }
        foreach ($vouchers as $voucher) {
            $this->writeVoucher($w, $voucher);
        }
        $w->endElement(); // REQUESTDATA
        $w->endElement(); // IMPORTDATA
        $w->endElement(); // BODY
        $w->endElement(); // ENVELOPE
        $w->endDocument();
        return $w->outputMemory();
    }

    private function writeVoucher(\XMLWriter $w, array $lines): void
    {
        $first = $lines[0];
        $w->startElement('TALLYMESSAGE');
        $w->writeAttribute('xmlns:UDF', 'TallyUDF');
        $w->startElement('VOUCHER');
        $w->writeAttribute('VCHTYPE', 'Sales');
        $w->writeAttribute('ACTION', 'Create');
        $w->writeAttribute('OBJVIEW', 'Invoice Voucher View');
        $w->writeElement('DATE', str_replace('-', '', $first['voucher_date']));
        $w->writeElement('VOUCHERTYPENAME', 'Sales');
        $w->writeElement('VOUCHERNUMBER', (string) $first['voucher_no']);
        $w->writeElement('REFERENCE', (string) $first['order_number']);
        $w->writeElement('PARTYLEDGERNAME', (string) $first['party_name']);
        $w->writeElement('PERSISTEDVIEW', 'Invoice Voucher View');
        $total = (float)$first['total_amount'];
        $w->startElement('ALLLEDGERENTRIES.LIST');
        $w->writeElement('LEDGERNAME', (string) $first['party_name']);
        $w->writeElement('ISDEEMEDPOSITIVE', 'Yes');
        $w->writeElement('ISPARTYLEDGER', 'Yes');
        $w->writeElement('AMOUNT', number_format(-$total, 2, '.', ''));
        $w->endElement();
        foreach (['cgst_amount'=>'Output CGST','sgst_amount'=>'Output SGST','igst_amount'=>'Output IGST'] as $key=>$ledger) {
            if ((float)$first[$key]<=0) continue;
            $w->startElement('ALLLEDGERENTRIES.LIST');
            $w->writeElement('LEDGERNAME', $ledger);
            $w->writeElement('ISDEEMEDPOSITIVE', 'No');
            $w->writeElement('AMOUNT', (string)$first[$key]);
            $w->endElement();
        }
        foreach ($lines as $l) {
            $w->startElement('ALLINVENTORYENTRIES.LIST');
            $w->writeElement('STOCKITEMNAME', (string) $l['stock_item_name']);
            $w->writeElement('ISDEEMEDPOSITIVE', 'No');
            $w->writeElement('RATE', number_format((float) $l['rate'], 2, '.', '') . '/' . $l['uom']);
            $w->writeElement('AMOUNT', number_format((float) $l['amount'], 2, '.', ''));
            $w->writeElement('ACTUALQTY', trim_zeros($l['qty']) . ' ' . $l['uom']);
            $w->writeElement('BILLEDQTY', trim_zeros($l['qty']) . ' ' . $l['uom']);
            $w->startElement('ACCOUNTINGALLOCATIONS.LIST');
            $w->writeElement('LEDGERNAME', 'Sales');
            $w->writeElement('ISDEEMEDPOSITIVE', 'No');
            $w->writeElement('AMOUNT', number_format((float) $l['amount'], 2, '.', ''));
            $w->endElement();
            $w->endElement();
        }
        $w->endElement(); // VOUCHER
        $w->endElement(); // TALLYMESSAGE
    }
}
