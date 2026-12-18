<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AppError;
use App\Core\Csv;
use App\Core\Db;
use App\Core\Flash;
use App\Core\View;

/**
 * The production QC sheet: one per batch run on a job card (so one per machine at a time), with a reading about every half
 * hour. What is measured and what things are called comes from the QC sheet setup. The person signed in signs each reading;
 * readings outside the product's limits are flagged. Readings are never edited, only voided with a reason.
 */
final class QcSheetController extends Controller
{
    public static function serial(array $row): string
    {
        return ($row['serial_no'] !== null ? 'R-' : 'L-') . str_pad((string)($row['serial_no'] ?? $row['sr_no']),2,'0',STR_PAD_LEFT);
    }

    public static function columns(array $fields): array
    {
        $order = [];
        foreach ($fields as $f) {
            if ($f['code']==='FITTING') $order[] = null;
            $order[] = $f;
        }
        if (!in_array(null,$order,true)) $order[] = null;
        return $order;
    }

    /** Header items in order, and where each comes from on the sheet row */
    public const HEADER = ['DIE_NO' => 'die_code', 'MFG_DATE' => 'mfg_date', 'BATCH_NO' => 'batch_number', 'DTD' => 'dtd', 'M_NO' => 'm_no',
        'PRODUCT_CODE' => 'item_code', 'COLOUR' => 'colour', 'METRES' => 'metres', 'X1' => 'x1', 'X2' => 'x2', 'X3' => 'x3'];

    public function index(): void
    {
        $status = (string) ($_GET['status'] ?? '');
        $status = in_array($status, ['OPEN', 'CLOSED'], true) ? $status : null;
        $machine = $this->idParam('machine');
        $this->render('quality/sheets/index', ['title' => 'QC sheets', 'sheets' => Db::rows('sp_qc_sheet_list', [$this->uid(), $status, $machine ?: null]), 'status' => $status, 'machine' => $machine]);
    }

    public function create(): void
    {
        $this->render('quality/sheets/form', $this->formData(['job_card_id' => $this->idParam('job_card')]));
    }

    public function store(): void
    {
        $row = ['job_card_id' => $this->str('job_card_id'), 'first'=>$this->str('first'), 'supervisor'=>$this->str('supervisor'), 'm_no' => $this->str('m_no'),
            'metres' => $this->str('metres'), 'colour' => $this->str('colour'), 'x1' => $this->str('x1'), 'x2' => $this->str('x2'), 'x3' => $this->str('x3')];
        $this->saving(function () use ($row) {
            if ($row['job_card_id'] === '') {
                throw new AppError('Choose the job card this sheet is for.');
            }
            if (!is_numeric($row['metres']) || (float) $row['metres'] <= 0) {
                throw new AppError('Enter a positive length in metres per serial.');
            }
            if (!ctype_digit($row['first']) || (int)$row['first']<1 || (int)$row['first']>999999 || mb_strlen($row['supervisor'])>100) throw new AppError('Check serial and supervisor name.');
            $id = (string) Db::callOut('sp_qc_daily_open', [$this->uid(), $row['job_card_id'], $row['m_no'] ?: null,
                $row['metres'], $row['colour'] ?: null, $row['first'],
                $row['supervisor'], json_encode([$row['x1'],$row['x2'],$row['x3']],JSON_THROW_ON_ERROR)])[0];
            Flash::success('Today’s QC sheet is open.');
            redirect('/quality/sheets/' . $id);
        }, 'quality/sheets/form', $this->formData($row));
    }

    public function show(array $p): void
    {
        $d = $this->load($p['id']);
        $this->render('quality/sheets/show', ['title' => $d['s']['sheet_number']] + $d);
    }

    public function addRow(array $p): void
    {
        $at = $this->str('measured_at');
        $when = $at === '' ? null : $this->dt('measured_at');
        if ($at !== '' && $when === null) {
            throw new AppError('The time is not a valid date and time.');
        }
        $values = [];
        foreach ((array) ($_POST['v'] ?? []) as $code => $value) {
            $value = trim(is_array($value) ? '' : (string) $value);
            if ($value !== '') {
                $values[] = ['code' => (string) $code, 'value' => $value];
            }
        }
        $payload = isset($_POST['serial']) ? ['supervisor'=>$this->str('supervisor'),'serial'=>(int)$this->str('serial'),
            'carton'=>$this->str('carton'),'readings'=>$values] : $values;
        Db::callOut('sp_qc_sheet_add_row', [$this->uid(), $p['id'], $when, json_encode($payload,JSON_THROW_ON_ERROR)]);
        Flash::success('Reading added.');
        redirect('/quality/sheets/' . $p['id']);
    }

    public function voidRow(array $p): void
    {
        Db::call('sp_qc_sheet_void_row', [$this->uid(), $p['row'], $this->str('reason')]);
        Flash::success('Reading voided. It stays on the sheet, struck through.');
        redirect('/quality/sheets/' . $p['id']);
    }

    public function close(array $p): void
    {
        Db::call('sp_qc_sheet_close', [$this->uid(), $p['id']]);
        Flash::success('Sheet closed.');
        redirect('/quality/sheets/' . $p['id']);
    }

    public function print(array $p): void
    {
        $d = $this->load($p['id']);
        View::render('quality/sheets/print', ['title' => $d['s']['sheet_number']] + $d, 'bare');
    }

    /** The sheet in the client's own column order and words. */
    public function csv(array $p): void
    {
        $d = $this->load($p['id']);
        $s = $d['s'];
        $L = $d['labels'];
        $out = [];
        $line = [];
        foreach (self::HEADER as $key => $col) {
            if ($L[$key]['visible']) {
                $line[] = strtoupper($L[$key]['label']);
                $line[] = $this->headerValue($key, $s);
            }
        }
        $out[] = $line;
        $out[] = [];
        $head = [strtoupper($L['SR_NO']['label'])];
        foreach (self::columns($d['fields']) as $f) {
            $head[] = strtoupper($f ? $f['label'] . ($f['unit'] ? ' (' . $f['unit'] . ')' : '') : $L['DATE_TIME']['label']);
        }
        array_push($head, strtoupper($L['AUTHORISED']['label']), 'CARTON','RECORDED BY','OUT OF RANGE', 'VOID');
        $out[] = $head;
        foreach ($d['rows'] as $r) {
            $row = [self::serial($r)];
            foreach (self::columns($d['fields']) as $f) {
                $row[] = $f ? self::cell($f, $d['values'][$r['id']][$f['code']] ?? null) : substr((string)$r['measured_at'],0,16);
            }
            $row[] = $r['supervisor'] ?: $r['authorised_name'];
            $row[] = $r['carton_serial'] ?? '';
            $row[] = $r['authorised_name'];
            $row[] = $r['out_params'] ? str_replace(',', ' ', (string) $r['out_params']) : '';
            $row[] = (int) $r['is_void'] === 1 ? 'VOID: ' . $r['void_reason'] : '';
            $out[] = $row;
        }
        if ($s['start_serial']) $out[] = ['TOTAL METRES',$d['total']];
        Csv::send('qc_sheet_' . $s['sheet_number'] . '.csv', ['QC FORMAT', $s['sheet_number']], $out);
    }

    /** A reading as text: a number without trailing zeros, a choice by its name, or the text. */
    public static function cell(array $field, ?array $v): string
    {
        if ($v === null) {
            return '';
        }
        if ($field['kind'] === 'NUMBER') {
            return $v['num_value'] === null ? '' : trim_zeros($v['num_value']);
        }
        $text = (string) ($v['text_value'] ?? '');
        if ($field['kind'] === 'CHOICE') {
            foreach (explode(';', (string) $field['choices']) as $pair) {
                [$val, $name] = array_pad(explode('=', $pair, 2), 2, '');
                if ($val === $text) {
                    return $name;
                }
            }
        }
        return $text;
    }

    /** The value shown next to a header label. */
    public function headerValue(string $key, array $s): string
    {
        $v = $s[self::HEADER[$key]] ?? null;
        if ($v === null || $v === '') {
            return '';
        }
        return match ($key) {
            'MFG_DATE', 'DTD' => date('d-m-Y',strtotime((string)$v)),
            'METRES' => trim_zeros(fmt_num($v, 3)),
            default => (string) $v,
        };
    }

    /** @return array{s:array,rows:list<array>,specs:array<string,array>,values:array<string,array<string,array>>,fields:list<array>,labels:array<string,array>,ctl:self} */
    private function load(string $id): array
    {
        $sets = Db::call('sp_qc_sheet_get', [$this->uid(), $id]);
        $specs = [];
        foreach ($sets[2] ?? [] as $sp) {
            $specs[$sp['parameter']] = $sp;
        }
        $values = [];
        foreach ($sets[3] ?? [] as $v) {
            $values[$v['row_id']][$v['field_code']] = $v;
        }
        $sheet = $this->must($sets[0][0] ?? null);
        $rows = $sets[1] ?? [];
        $count = count(array_filter($rows,static fn($r)=>!$r['is_void']));
        return ['s'=>$sheet,'rows'=>$rows,'specs'=>$specs,'values'=>$values,'fields'=>$sets[4] ?? [],
            'cartons'=>$sets[5] ?? [],'count'=>$count,'total'=>round($count*(float)$sheet['metres'],3),
            'labels'=>$this->labels(),'ctl'=>$this];
    }

    /** @return array<string,array{label:string,visible:bool}> */
    private function labels(): array
    {
        $out = [];
        foreach (Db::rows('sp_qc_labels_list', [$this->uid()]) as $l) {
            $out[$l['label_key']] = ['label' => $l['label'], 'visible' => (int) $l['is_visible'] === 1];
        }
        return $out;
    }

    private function formData(array $row): array
    {
        $jobs=Db::rows('sp_qc_daily_jobs',[$this->uid()]);
        $active=array_values(array_filter($jobs,static fn($j)=>$j['status']==='ACTIVE' && $j['batch_number']));
        if (!$row['job_card_id'] && count($active)===1) $row['job_card_id']=$active[0]['job_card_id'];
        $job=array_column($jobs,null,'job_card_id')[$row['job_card_id']] ?? [];
        $row+=['m_no'=>$job['last_machine'] ?? $job['workstation_code'] ?? '', 'colour'=>$job['last_colour'] ?? $job['colour'] ?? '',
            'first'=>$job['first_serial'] ?? 1,'supervisor'=>$job['supervisor'] ?? '',
            'metres'=>trim_zeros($job['last_metres'] ?? $job['carton_m'] ?? '')];
        return ['title'=>'Start a QC sheet','row'=>$row,'jobCards'=>$jobs,'job'=>$job,'labels'=>$this->labels(),'ctl'=>$this,
            'fields'=>array_filter(Db::rows('sp_qc_field_list',[$this->uid()]),static fn($f)=>$f['is_active'])];
    }
}
