<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AppError;
use App\Core\Db;
use App\Core\Flash;
use App\Core\PoReader;

/** Sales cockpit: orders, the material check, the confirm gate, shortage purchase orders. */
final class OrderController extends Controller
{
    public const APPROVAL = ['WHATSAPP' => 'WhatsApp', 'EMAIL' => 'Email', 'PHONE' => 'Phone', 'VERBAL' => 'Verbal', 'DOCUMENT' => 'Customer PO'];

    /** Statuses an order can be edited or deleted in. */
    private const OPEN = ['DRAFT', 'PROFORMA_SENT'];

    public function index(): void
    {
        $status = (string) ($_GET['status'] ?? '');
        $statuses = ['DRAFT', 'PROFORMA_SENT', 'PENDING_APPROVAL', 'PO_APPROVED', 'PLANNED', 'CONFIRMED', 'IN_PRODUCTION', 'READY_TO_DISPATCH', 'DISPATCH_PREP', 'DISPATCHED', 'COMPLETED', 'CANCELLED'];
        if (can('SalesOrders','delete')) $statuses[] = 'ARCHIVE';
        $status = in_array($status, $statuses, true) ? $status : null;
        $this->render('orders/index', [
            'title'    => 'Sales orders',
            'orders'   => array_values(array_filter(Db::rows('sp_order_list', [$this->uid(), $status]), static fn($row) => ($_GET['booked'] ?? '') !== 'today' || (substr($row['transaction_date'],0,10) === date('Y-m-d') && !in_array($row['status'],['DRAFT','CANCELLED','PROFORMA_SENT'],true)))),
            'status'   => $status,
            'statuses' => $statuses,
        ]);
    }

    public function training(array $p): void
    {
        $hide = $this->str('action') === 'archive';
        Db::call('sp_training_order',[$this->uid(),$p['id'],(int)$hide,$this->nul('reason')]);
        Flash::success($hide ? 'Test order archived.' : 'Test order restored.');
        redirect('/orders'.($hide ? '?status=ARCHIVE' : '/'.$p['id']));
    }

    public function upload(): void
    {
        $this->render('orders/upload', ['title'=>'Upload customer PO', 'orderId'=>$this->idParam('order'),
            'quoteId'=>$this->idParam('quote'), 'revision'=>(int) ($_GET['v'] ?? 0)]);
    }

    public function readPo(): void
    {
        $file = PoReader::upload($_FILES['document'] ?? []);
        $saved = Db::row('sp_customer_po_file_add', [$this->uid(), ...$file]);
        if ($saved['order_id']) {
            Flash::success('This file is already linked. Opened the existing order.');
            redirect('/orders/' . $saved['order_id']);
        }
        $quote = $this->str('quote_id');
        if (preg_match('/^[a-f0-9-]{36}$/i', $quote)) {
            redirect('/quotations/' . $quote . '?v=' . (int)$this->str('revision') . '&file=' . $saved['id']);
        }
        $order = $this->str('order_id');
        if (preg_match('/^[a-f0-9-]{36}$/i', $order)) {
            redirect('/orders/' . $order . '?file=' . $saved['id']);
        }
        redirect('/orders/new?file=' . $saved['id']);
    }

    public function original(array $p): void
    {
        $file = $this->must(Db::row('sp_customer_po_file_get', [$this->uid(), $p['id'], 1]));
        header('Content-Type: ' . $file['mime']);
        header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($file['original_name']));
        header('Cache-Control: private, no-store');
        echo $file['content'];
    }

    private function document(string $id): array
    {
        $doc = $this->must(Db::row('sp_customer_po_file_get', [$this->uid(), $id, 0]));
        $doc['data'] = json_decode($doc['extracted'], true, 512, JSON_THROW_ON_ERROR);
        return $doc;
    }

    public function create(): void
    {
        $fileId = $this->idParam('file');
        if (!$fileId) {
            $manual = ($_GET['po'] ?? '') === '1' && can('SalesOrders','update');
            $this->render('orders/form', $this->formData(null, ['approval_method' => $manual ? 'DOCUMENT' : 'WHATSAPP'], [],
                ['title' => $manual ? 'Enter customer PO' : 'New order', 'manual' => $manual]));
            return;
        }
        $doc = $this->document($fileId);
        if ($doc['order_id']) {
            redirect('/orders/' . $doc['order_id']);
        }
        $data = $doc['data'];
        $matches = array_filter(Db::rows('sp_customer_list', [$this->uid()]),
            static fn($c) => in_array($c['gstin'], $data['gstins'] ?? [], true));
        $row = [
            'customer_id'=>count($matches) === 1 ? reset($matches)['id'] : '',
            'delivery_date'=>$data['delivery'] ?? '', 'po_date'=>$data['date'] ?? '',
            'reference'=>$data['number'] ?? '', 'approval_method'=>'DOCUMENT',
            'notes'=>implode("\n", array_filter([$data['terms'] ?? '', ...($data['schedule'] ?? [])])),
        ];
        $items = array_column(Db::rows('sp_item_list', [$this->uid(), 'FINISHED_GOODS']), 'id', 'code');
        $lines = [];
        foreach ($data['lines'] ?? [] as $line) {
            $lines[] = ['item_id'=>$items[$line['code']] ?? '', 'qty'=>$line['qty'], 'rate'=>trim_zeros($line['rate'])];
        }
        $quotes = array_filter(Db::rows('sp_pipeline_list', [$this->uid()]), static fn($q) =>
            $q['stage'] === 'SENT' && (!$row['customer_id'] || $q['customer_id'] === $row['customer_id']));
        $this->render('orders/form', $this->formData(null, $row, $lines, ['title'=>'Review customer PO', 'doc'=>$doc, 'quotes'=>$quotes]));
    }

    public function store(): void
    {
        [$row, $lines] = $this->readForm();
        $doc = $this->str('file_id') ? $this->document($this->str('file_id')) : null;
        $manual = !$doc && $this->str('manual_po') === '1';
        $this->saving(function () use ($row, $lines, $doc, $manual) {
            $customer = $this->customer($row['customer_id']);
            $items = $this->itemLines($lines);
            if ($doc || $manual) {
                if (!empty($doc['order_id'])) {
                    redirect('/orders/' . $doc['order_id']);
                }
                if ($doc && !$this->str('verified')) {
                    throw new AppError('Verify the document and supply its reference and date.');
                }
                if ($row['reference'] === '' || !$this->dt('po_date')) {
                    throw new AppError('Enter the customer PO number and date.');
                }
                $source = $doc ? ['file'=>$doc['id']] : ['source'=>'manual'];
                $items = ['po'=>$source + ['number'=>$row['reference'],'date'=>$row['po_date']], 'lines'=>$items];
            }
            $id = (string) Db::callOut('sp_sales_order_create', [
                $this->uid(), $customer['id'], $customer['name'], $customer['gstin'], $this->deliveryDate($row), $row['approval_method'],
                $row['notes'] ?: null, json_encode($items),
            ])[0];
            Flash::success(($doc || $manual) ? 'PO submitted for owner approval.' : 'Draft saved. Record a quotation or submit the customer PO for approval.');
            redirect('/orders/' . $id);
        }, 'orders/form', fn() => $this->formData(null, $row, $lines, [
            'title' => $manual ? 'Enter customer PO' : 'New order', 'doc'=>$doc, 'manual'=>$manual,
        ]));
    }

    public function show(array $p): void
    {
        $page = $this->pageNumber();
        $historyPage = $this->pageNumber('history');
        $sets = Db::call('sp_order_detail_page', [$this->uid(), $p['id'], ($page-1)*100]);
        $order = $this->must($sets[0][0] ?? null);
        $material = $sets[2] ?? [];
        // what is already on order, so a shortage can say "covered by a purchase order" (the hard gate is unchanged)
        $incoming = [];
        if (array_filter($material, static fn (array $m): bool => $m['status'] === 'DEFICIT')) {
            foreach (Db::rows('sp_incoming_by_item', [$this->uid()]) as $i) {
                $incoming[$i['item_id']] = $i;
            }
        }
        $journey = Db::call('sp_order_journey_page', [$this->uid(), $p['id'], ($historyPage-1)*100]);
        $pendingFile = can('SalesOrders', 'update') && in_array($order['status'], self::OPEN, true)
            ? $this->idParam('file') : '';
        $fileId = $pendingFile ?: $journey[0][0]['file_id'];
        $doc = $fileId ? $this->document($fileId) : null;
        if ($doc && $doc['order_id'] && $doc['order_id'] !== $order['id']) {
            redirect('/orders/' . $doc['order_id']);
        }
        [$source, $quotedLines] = Db::call('sp_order_quote', [$this->uid(), $p['id']]);
        [$schedule,$slots,$purchases,$needs,$vendors] = Db::call('sp_order_schedule', [$this->uid(),$p['id']]);
        $this->render('orders/show', [
            'collections'=>can('Accounts') ? Db::rows('sp_collection_list', [$this->uid(),$p['id']]) : [],
            'schedule'=>$schedule[0] ?? null, 'slots'=>$slots, 'purchases'=>$purchases,'needs'=>$needs,'vendors'=>$vendors,
            'po' => $journey[0][0],
            'sourceQuote' => $source[0] ?? null,
            'quotedLines' => $quotedLines,
            'quoteWarnings' => $doc && $source ? PoReader::compare($doc['data'], $source[0], $quotedLines) : [],
            'doc' => $doc,
            'pendingFile' => $pendingFile,
            'events' => $journey[1], 'page'=>$page, 'historyPage'=>$historyPage,
            'incoming'     => $incoming,
            'projection'   => Db::row('sp_order_projection', [$this->uid(), $p['id']]),
            'title'        => $order['order_number'],
            'order'        => $order,
            'lines'        => $sets[1] ?? [],
            'material'     => $material,
            'hasDeficit'   => (bool) array_filter($material, static fn (array $m): bool => $m['status'] === 'DEFICIT'),
            'workOrders'   => $sets[3] ?? [],
            'jobCards'     => $sets[4] ?? [],
            'reservations' => $sets[5] ?? [],
            'deliveries'   => $sets[6] ?? [],
            'cartons'      => $sets[7] ?? [],
            'qc'           => $sets[8] ?? [],
            'invoices'     => can('Accounts', 'read') ? ($sets[9] ?? []) : [],
            'editable'     => in_array($order['status'], self::OPEN, true),
        ]);
    }

    public function edit(array $p): void
    {
        $sets = Db::call('sp_order_detail', [$this->uid(), $p['id']]);
        $order = $this->must($sets[0][0] ?? null);
        if (!in_array($order['status'], self::OPEN, true)) {
            throw new AppError('Submitted orders cannot be edited. Return the PO for correction first.');
        }
        $row = [
            'customer_id'     => $order['customer_id'],
            'delivery_date'   => substr((string) $order['delivery_date'], 0, 10),
            'approval_method' => $order['approval_method'],
            'notes'           => (string) ($order['notes'] ?? ''),
        ];
        $lines = array_map(static fn (array $l): array => ['item_id' => $l['item_id'], 'qty' => trim_zeros($l['qty']), 'rate' => trim_zeros($l['rate'])], $sets[1] ?? []);
        $this->render('orders/form', $this->formData($order, $row, $lines, ['title' => 'Edit ' . $order['order_number']]));
    }

    public function update(array $p): void
    {
        $order = $this->must(Db::row('sp_order_detail', [$this->uid(), $p['id']]));
        [$row, $lines] = $this->readForm();
        $this->saving(function () use ($order, $row, $lines) {
            $customer = $this->customer($row['customer_id']);
            Db::call('sp_sales_order_update', [
                $this->uid(), $order['id'], $customer['id'], $customer['name'], $customer['gstin'], $this->deliveryDate($row),
                $row['approval_method'], $row['notes'] ?: null, json_encode($this->itemLines($lines)),
            ]);
            Flash::success('Order saved.');
            redirect('/orders/' . $order['id']);
        }, 'orders/form', $this->formData($order, $row, $lines, ['title' => 'Edit ' . $order['order_number']]));
    }

    public function destroy(array $p): void
    {
        Db::call('sp_sales_order_delete', [$this->uid(), $p['id']]);
        Flash::success('Order deleted.');
        redirect('/orders');
    }

    public function step(array $p): void
    {
        $step = $this->str('step');
        $messages = [
            'SUBMIT' => 'PO sent for owner approval.', 'APPROVE' => 'PO approved. Ready for production planning.',
            'RETURN' => 'Returned to Sales for correction.', 'REJECT' => 'PO rejected. The history is retained.',
            'REOPEN' => 'Approval withdrawn for correction. Submit the updated PO for approval again.',
            'PLAN' => 'Production plan saved. Review the material check before release.',
        ];
        if (!isset($messages[$step])) {
            throw new AppError('Unknown order action.');
        }
        if ($step === 'SUBMIT' && $this->str('file_id') && !$this->str('verified')) {
            throw new AppError('Check the PO against the existing order before submitting.');
        }
        Db::call('sp_order_step', [
            $this->uid(), $p['id'], $step, $this->nul('reference'), $this->nul('po_date'),
            $this->nul('file_id'), (int) $this->str('revision'), $this->nul('reason'),
        ]);
        Flash::success($messages[$step]);
        if (in_array($step,['RETURN','REOPEN'],true) && $this->str('edit_after_return')) {
            redirect('/orders/' . $p['id'] . '/edit');
        }
        redirect('/orders/' . $p['id']);
    }

    /** Only planned orders with sufficient material can be released. */
    public function confirm(array $p): void
    {
        Db::call('sp_release_order', [$this->uid(), $p['id'], $this->nul('version')]);
        Flash::success('Released to production. Materials are reserved and work orders created.');
        redirect('/orders/' . $p['id']);
    }

    public function setStatus(array $p): void
    {
        $status = $this->str('status');
        if (!in_array($status, ['PROFORMA_SENT', 'CANCELLED'], true)) {
            throw new AppError('That status cannot be set here.');
        }
        Db::call('sp_sales_order_set_status', [$this->uid(), $p['id'], $status, $this->nul('proforma_ref'), null]);
        Flash::success($status === 'CANCELLED' ? 'Order cancelled and its reservations released.' : 'Marked as proforma sent.');
        redirect('/orders/' . $p['id']);
    }

    /** Draft purchase order for whatever raw material the order is short of. */
    public function shortagePo(array $p): void
    {
        $poId = (string) Db::callOut('sp_shortage_draft', [$this->uid(), $p['id'],$this->nul('supplier')])[0];
        $po = can('PurchaseOrders', 'read') ? Db::row('sp_po_get', [$this->uid(), $poId]) : null;
        Flash::success('Draft purchase order ' . ($po['po_number'] ?? '') . ' created for the shortage.');
        redirect('/orders/' . $p['id']);
    }

    private function readForm(): array
    {
        $row = [
            'customer_id'     => $this->str('customer_id'),
            'po_date'         => $this->str('po_date'),
            'reference'       => $this->str('reference'),
            'delivery_date'   => $this->str('delivery_date'),
            'approval_method' => $this->str('approval_method') ?: 'WHATSAPP',
            'notes'           => $this->str('notes'),
        ];
        $items = (array) ($_POST['item_id'] ?? []);
        $qtys = (array) ($_POST['qty'] ?? []);
        $rates = (array) ($_POST['rate'] ?? []);
        $lines = [];
        foreach ($items as $i => $itemId) {
            $line = ['item_id' => trim((string) $itemId), 'qty' => trim((string) ($qtys[$i] ?? '')), 'rate' => trim((string) ($rates[$i] ?? ''))];
            if ($line['item_id'] !== '' || $line['qty'] !== '' || $line['rate'] !== '') {
                $lines[] = $line;
            }
        }
        return [$row, $lines];
    }

    /** @return array{id:string,name:string,gstin:?string} */
    private function customer(string $id): array
    {
        if ($id === '') {
            throw new AppError('Choose a customer.');
        }
        foreach (Db::rows('sp_customer_list', [$this->uid()]) as $c) {
            if ($c['id'] === $id) {
                return ['id' => $c['id'], 'name' => $c['name'], 'gstin' => $c['gstin']];
            }
        }
        throw new AppError('That customer does not exist.');
    }

    private function deliveryDate(array $row): string
    {
        $t = $row['delivery_date'] === '' ? false : strtotime($row['delivery_date']);
        if ($t === false) {
            throw new AppError('Enter the delivery date.');
        }
        if (!isset(self::APPROVAL[$row['approval_method']])) {
            throw new AppError('Choose how the customer approved the order.');
        }
        return date('Y-m-d 00:00:00', $t);
    }

    /** @return list<array{itemId:string,qty:float,rate:float}> */
    private function itemLines(array $lines): array
    {
        if (!$lines) {
            throw new AppError('Add at least one item.');
        }
        $out = [];
        foreach ($lines as $l) {
            if ($l['item_id'] === '' || !is_numeric($l['qty']) || (float) $l['qty'] <= 0 || !is_numeric($l['rate']) || (float) $l['rate'] <= 0) {
                throw new AppError('Every line needs an item, a quantity and rate above zero.');
            }
            $out[] = ['itemId' => $l['item_id'], 'qty' => (float) $l['qty'], 'rate' => (float) $l['rate']];
        }
        return $out;
    }

    private function formData(?array $order, array $row, array $lines, array $extra): array
    {
        $customers = [];
        foreach (Db::rows('sp_customer_list', [$this->uid()]) as $c) {
            $customers[$c['id']] = $c['name'];
        }
        $items = [];
        foreach (Db::rows('sp_item_list', [$this->uid(), 'FINISHED_GOODS']) as $i) {
            $items[$i['id']] = $i['code'] . ' ' . $i['name'] . ' (' . $i['uom'] . ')';
        }
        return $extra + [
            'order' => $order, 'row' => $row, 'customers' => $customers, 'items' => $items,
            'lines' => $lines ?: [['item_id' => '', 'qty' => '', 'rate' => '']],
        ];
    }
}
