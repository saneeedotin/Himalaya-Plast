<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AppError;
use App\Core\Db;
use App\Core\Flash;

/** Quality inspections against a batch. */
final class QualityController extends Controller
{
    public const STATUSES = ['PASS' => 'Pass', 'REWORK' => 'Rework', 'REJECT' => 'Reject', 'SCRAP' => 'Scrap', 'PENDING' => 'On hold', 'DRAFT' => 'Draft'];

    public function index(): void
    {
        $status = (string) ($_GET['status'] ?? '');
        $status = isset(self::STATUSES[$status]) ? $status : null;
        $queue = Db::rows('sp_qc_queue', [$this->uid()]);
        $this->render('quality/index', ['title' => 'Quality control', 'queue' => $queue,
            'reports' => Db::rows('sp_qc_list', [$this->uid(), $status]), 'status' => $status]);
    }

    public function replace(array $p): void
    {
        Db::call('sp_replace_scrap', [$this->uid(), $p['id'], $this->str('start'), $this->str('end')]);
        Flash::success('Replacement scheduled. Issue fresh material from the production queue.');
        redirect('/quality/'.$p['id']);
    }

    public function show(array $p): void
    {
        $sets = Db::call('sp_qc_report', [$this->uid(), $p['id']]);
        $report = $this->must($sets[0][0] ?? null);
        $data = json_decode((string) $report['qc_data'], true);
        if (!empty($sets[2])) $data = array_column($sets[2], 'reading', 'label');
        $this->render('quality/show', ['title' => $report['report_number'], 'report' => $report,
            'measurements' => json_decode((string)$report['measurements'],true) ?: [],
            'reworks' => $sets[1] ?? [], 'readings' => self::readingRows(is_array($data) ? $data : [])]);
    }

    /** Older inspections used a free-form reading map, sometimes grouped by sample. */
    private static function readingRows(array $values, string $prefix = ''): array
    {
        $rows = [];
        foreach ($values as $key => $value) {
            $name = preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', ' ', str_replace('_', ' ', (string)$key));
            $label = $prefix . (is_int($key) ? 'Sample ' . ($key + 1) :
                (str_contains((string)$key, ' ') || strtoupper($name) === $name ? $name : ucfirst(strtolower($name))));
            if (is_array($value)) {
                array_push($rows, ...self::readingRows($value, $label . ' · '));
            } else {
                $rows[] = [$label, is_bool($value) ? ($value ? 'Yes' : 'No') : ($value ?? '—')];
            }
        }
        return $rows;
    }

    public function create(): void
    {
        $batch = (string) ($_GET['batch'] ?? '');
        if ($batch !== '') {
            $sets = Db::call('sp_qc_batch', [$this->uid(), $batch]);
            if (!empty($sets[0])) {
                $this->render('quality/inspect', $this->inspectionData($sets, [], $this->idParam('row')));
                return;
            }
        }
        $this->render('quality/form', $this->formData(['batch_number' => $batch, 'status' => 'PENDING', 'sample_size' => '5'], $this->templateRows($batch)));
    }

    private function inspectionData(array $sets, array $post, string $rowId): array
    {
        $batch = $this->must($sets[0][0] ?? null);
        $sheets = array_column($sets[5] ?? [], null, 'id');
        $source = $rowId !== '' ? $this->must($sheets[$rowId] ?? null) : null;
        $values = $source ? json_decode($source['readings'],true) : ($post['reading'] ?? []);
        return ['title'=>'Inspect ' . $batch['batch_number'], 'batch'=>$batch, 'jobs'=>$sets[1] ?? [],
            'cartons'=>$sets[2] ?? [], 'fields'=>$sets[3] ?? [], 'history'=>$sets[4] ?? [],
            'sheets'=>$sheets, 'source'=>$source, 'values'=>is_array($values) ? $values : [],
            'reworks'=>$sets[6] ?? [], 'post'=>$post];
    }

    private function capa(): array
    {
        return ['corrective'=>$this->str('corrective'), 'preventive'=>$this->str('preventive')];
    }

    public function decide(): void
    {
        $sets = Db::call('sp_qc_batch', [$this->uid(), $this->str('batch_number')]);
        $d = $this->inspectionData($sets, $_POST, $this->str('row_id'));
        $this->saving(function () use ($d) {
            $result = $this->str('result');
            if (!ctype_digit($this->str('sample_size')) || (int)$this->str('sample_size') < 1) {
                throw new AppError('Enter a positive whole sample size.');
            }
            if ($result === 'SCRAP' && $this->str('write_off') !== '1') {
                throw new AppError('Confirm the whole batch write-off before scrapping it.');
            }
            if (mb_strlen($this->str('notes')) > 500) throw new AppError('Use up to 500 characters for the notes.');
            $readings = [];
            foreach ($d['fields'] as $f) {
                $v = $d['values'][$f['code']] ?? '';
                if (!is_scalar($v)) throw new AppError('Check each reading.');
                $readings[$f['code']] = trim((string)$v);
            }
            $readings['_capa'] = $this->capa();
            $report = Db::callOut('sp_qc_decide', [$this->uid(),$d['batch']['batch_id'],$this->str('revision'),
                $this->str('job'),$this->nul('serial'),$this->nul('row_id'),(int)$this->str('sample_size'),
                json_encode((object)$readings,JSON_THROW_ON_ERROR),$result,$this->nul('notes')])[0];
            Flash::success(match ($result) {
                'PASS'=>'Batch approved for the inspected quantity.',
                'REWORK'=>'Rework sent to the shop floor. A new inspection is required.',
                'SCRAP'=>'The batch was written off.',
                default=>'Decision saved. This batch is blocked from packing.',
            });
            redirect('/quality/' . $report);
        }, 'quality/inspect', $d);
    }

    public function store(): void
    {
        $row = [
            'batch_number' => $this->str('batch_number'), 'status' => $this->str('status'), 'sample_size' => $this->str('sample_size'),
            'rework_notes' => $this->str('rework_notes'), 'capa' => $this->capa(),
        ];
        $names = (array) ($_POST['param'] ?? []);
        $values = (array) ($_POST['value'] ?? []);
        $rows = [];
        foreach ($names as $i => $n) {
            $rows[] = ['name' => trim((string) $n), 'value' => trim((string) ($values[$i] ?? ''))];
        }
        $this->saving(function () use ($row, $rows) {
            if ($row['batch_number'] === '') {
                throw new AppError('Choose the batch.');
            }
            if (!isset(self::STATUSES[$row['status']])) {
                throw new AppError('Choose the result.');
            }
            if (!ctype_digit($row['sample_size']) || (int) $row['sample_size'] < 1) {
                throw new AppError('The sample size must be a whole number, 1 or more.');
            }
            $data = [];
            foreach ($rows as $r) {
                if ($r['name'] === '' && $r['value'] === '') {
                    continue;
                }
                if ($r['name'] === '') {
                    throw new AppError('Every measurement needs a name.');
                }
                $data[$r['name']] = is_numeric($r['value']) ? $r['value'] + 0 : $r['value'];
            }
            if (in_array($row['status'], ['REWORK', 'REJECT'], true) && $row['rework_notes'] === '') {
                throw new AppError('Say what is wrong in the notes when the result is rework or reject.');
            }
            $data['_capa'] = $this->capa();
            Db::callOut('sp_qc_submit', [$this->uid(), $row['batch_number'], $row['status'], (int) $row['sample_size'], json_encode((object) $data), $row['rework_notes'] ?: null, null]);
            Flash::success($row['status'] === 'SCRAP' ? 'Inspection saved. The whole batch was written off.' : 'Inspection saved.');
            redirect('/quality');
        }, 'quality/form', $this->formData($row, $rows ?: [['name' => '', 'value' => '']]));
    }

    /**
     * Measurement names from the item's QC template. The template is a JSON list whose entries are
     * names, or objects with a name / label / key / parameter field.
     *
     * @return list<array{name:string,value:string}>
     */
    private function templateRows(string $batch): array
    {
        if ($batch === '') {
            return [['name' => '', 'value' => '']];
        }
        $tpl = Db::row('sp_qc_get_template', [$this->uid(), $batch]);
        $list = json_decode((string) ($tpl['template'] ?? ''), true);
        $rows = [];
        foreach (is_array($list) ? $list : [] as $k => $entry) {
            $name = is_string($entry) ? $entry : (is_array($entry) ? (string) ($entry['name'] ?? $entry['label'] ?? $entry['key'] ?? $entry['parameter'] ?? '') : '');
            if ($name === '' && is_string($k)) {
                $name = $k;
            }
            if ($name !== '') {
                $rows[] = ['name' => $name, 'value' => ''];
            }
        }
        return $rows ?: [['name' => '', 'value' => '']];
    }

    private function formData(array $row, array $rows): array
    {
        $batches = [];
        foreach (Db::rows('sp_batch_list', [$this->uid(), null]) as $b) {
            if ($b['source'] === 'EXTRUSION') continue;
            $batches[$b['batch_number']] = $b['batch_number'] . ' - ' . $b['item_name'] . ' (' . trim_zeros($b['quantity']) . ' ' . $b['uom'] . ')';
        }
        return ['title' => 'New inspection', 'row' => $row, 'rows' => $rows, 'batches' => $batches,
            'queue' => Db::rows('sp_qc_queue', [$this->uid()])];
    }
}
