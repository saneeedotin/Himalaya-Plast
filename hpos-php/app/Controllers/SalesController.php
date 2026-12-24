<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AppError;
use App\Core\Db;
use App\Core\Flash;
use App\Core\PoReader;

final class SalesController extends Controller
{
    public function enquiries(): void
    {
        $this->listing(false);
    }

    public function quotations(): void
    {
        $this->listing(true);
    }

    private function listing(bool $quotes): void
    {
        $rows = Db::rows('sp_pipeline_list', [$this->uid()]);
        $q = trim((string) ($_GET['q'] ?? ''));
        $rows = array_filter($rows, static fn($r) => (!$quotes || $r['revision'])
            && stripos(implode(' ', [$r['customer'], $r['contact'], $r['enquiry_number'], $r['quote_number'], $r['order_number']]), $q) !== false);
        $this->render('sales/index', compact('rows','quotes','q') + ['title'=>$quotes ? 'Quotations' : 'Customer enquiries']);
    }

    private function enquiryForm(): array
    {
        return ['title'=>'New enquiry', 'row'=>$_POST,
            'customers'=>array_column(Db::rows('sp_customer_list', [$this->uid()]), 'name', 'id')];
    }

    public function create(): void
    {
        $this->render('sales/create', $this->enquiryForm());
    }

    public function edit(array $p): void
    {
        $row = $this->detail($p['id'])['enquiry'];
        if ($row['revision']) redirect('/enquiries/' . $row['id']);
        $this->render('sales/create', ['title'=>'Edit enquiry', 'id'=>$row['id'], 'row'=>$row] + $this->enquiryForm());
    }

    public function destroy(array $p): void
    {
        Db::call('sp_enquiry_delete', [$this->uid(),$p['id']]);
        Flash::success('Enquiry deleted.');
        redirect('/enquiries');
    }

    public function discard(array $p): void
    {
        Db::call('sp_quote_discard', [$this->uid(),$p['id'],$p['number']]);
        Flash::success('Draft quotation deleted.');
        redirect('/enquiries/' . $p['id']);
    }

    public function store(): void
    {
        $this->saveEnquiry(null);
    }

    public function update(array $p): void
    {
        $this->saveEnquiry($p['id']);
    }

    private function saveEnquiry(?string $id): void
    {
        $this->saving(function () use ($id) {
            $metres = $this->nul('metres');
            if ($metres !== null && !preg_match('/^\d{1,13}(\.\d{1,3})?$/D', $metres)) {
                throw new AppError('Enter estimated metres with up to three decimal places.');
            }
            $args = [$this->str('customer_id'), $this->str('contact'),
                $this->str('channel'), $this->str('requirement'), $metres, $this->nul('requested_date')];
            if ($id) {
                Db::call('sp_enquiry_update', [$this->uid(),$id,...$args]);
                Flash::success('Enquiry updated.');
                redirect('/enquiries/' . $id);
            }
            $saved = Db::row('sp_enquiry_create', [$this->uid(), ...$args]);
            if ($this->str('next') === 'quote') {
                Flash::success('Enquiry recorded. Review the quotation details.');
                redirect('/quotations/'.$saved['id'].'/new');
            }
            Flash::success('Enquiry recorded. Prepare a quotation when the specifications are ready.');
            redirect('/enquiries/' . $saved['id']);
        }, 'sales/create', ['id'=>$id,'title'=>$id ? 'Edit enquiry' : 'New enquiry'] + $this->enquiryForm());
    }

    private function detail(string $id, ?int $revision = null): array
    {
        [$header, $versions, $lines] = Db::call('sp_pipeline_detail', [$this->uid(), $id, $revision]);
        $enquiry = $this->must($header[0] ?? null);
        $quote = array_column($versions, null, 'revision')[$revision ?? $enquiry['revision']] ?? null;
        return compact('enquiry','versions','lines','quote','id');
    }

    public function show(array $p): void
    {
        $data = $this->detail($p['id']);
        $this->render('sales/enquiry', $data + ['title'=>$data['enquiry']['enquiry_number']]);
    }

    private function quoteForm(string $id): array
    {
        $data = $this->detail($id);
        $items = [];
        foreach (Db::rows('sp_item_list', [$this->uid(), 'FINISHED_GOODS']) as $item) {
            if (in_array(strtolower(trim($item['uom'])), ['m','mtr','mtrs','metre','meter','metres','meters'], true)) {
                $items[$item['id']] = $item['code'] . ' · ' . $item['name'];
            }
        }
        $days = (int)$data['enquiry']['credit_days'];
        $data['row'] = $data['quote'] ?? [
            'delivery_date'=>$data['enquiry']['requested_date'],
            'terms'=>$days ? "Payment within $days days of invoice." : 'Payment in advance.',
        ];
        $data['title'] = $data['quote'] ? 'Revise quotation' : 'New quotation';
        $data['items'] = $items;
        return $data;
    }

    public function prepare(array $p): void
    {
        $data = $this->quoteForm($p['id']);
        if ($data['enquiry']['order_id']) {
            redirect('/orders/' . $data['enquiry']['order_id']);
        }
        if (!$data['quote'] && mb_strlen($data['enquiry']['requirement']) <= 500) {
            $data['lines'] = [['qty'=>$data['enquiry']['metres'], 'specification'=>$data['enquiry']['requirement']]];
        }
        $this->render('sales/prepare', $data);
    }

    public function save(array $p): void
    {
        $data = $this->quoteForm($p['id']);
        $lines = [];
        foreach ((array) ($_POST['item_id'] ?? []) as $i => $item) {
            $lines[] = ['item_id'=>$item, 'specification'=>trim((string) ($_POST['specification'][$i] ?? '')),
                'qty'=>trim((string) ($_POST['qty'][$i] ?? '')), 'rate'=>trim((string) ($_POST['rate'][$i] ?? ''))];
        }
        $data['lines'] = $lines;
        $data['row'] = $_POST;
        $this->saving(function () use ($p, $lines) {
            $saved = Db::row('sp_quote_save', [$this->uid(), $p['id'], (int) $this->str('revision'),
                $this->nul('delivery_date'), $this->nul('valid_until'), $this->str('terms'), json_encode($lines, JSON_THROW_ON_ERROR)]);
            Flash::success('Quotation saved. Review it before sharing with the customer.');
            redirect('/quotations/' . $p['id'] . '?v=' . $saved['revision']);
        }, 'sales/prepare', $data);
    }

    public function quote(array $p): void
    {
        $data = $this->detail($p['id'], isset($_GET['v']) ? (int) $_GET['v'] : null);
        $quote = $this->must($data['quote']);
        $doc = null;
        if ($fileId = $this->idParam('file')) {
            $doc = $this->must(Db::row('sp_customer_po_file_get', [$this->uid(), $fileId, 0]));
            if ($doc['order_id']) {
                redirect('/orders/' . $doc['order_id']);
            }
            $doc['data'] = json_decode($doc['extracted'], true, 512, JSON_THROW_ON_ERROR);
        }
        $this->render('sales/quote', $data + ['title'=>$quote['quote_number'], 'doc'=>$doc,
            'differences'=>$doc ? PoReader::compare($doc['data'], $quote, $data['lines']) : []]);
    }

    public function sent(array $p): void
    {
        Db::call('sp_quote_sent', [$this->uid(), $p['id'], (int) $this->str('revision')]);
        Flash::success('Recorded as sent. Attach the customer PO when it arrives.');
        redirect('/quotations/' . $p['id']);
    }

    public function order(array $p): void
    {
        if (!$this->str('verified')) {
            throw new AppError('Verify the PO against the quotation before submitting.');
        }
        $saved = Db::row('sp_quote_order', [$this->uid(), $p['id'], (int) $this->str('revision'),
            $this->str('reference'), $this->nul('po_date'), $this->nul('file_id')]);
        Flash::success('Sales order created from the agreed quotation. Awaiting owner approval.');
        redirect('/orders/' . $saved['id']);
    }
}
