<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AppError;
use App\Core\Db;
use App\Core\Flash;

/** Tablet-first shop-floor board, production logging and downtime. */
final class ShopFloorController extends Controller
{
    public const REASONS = [
        'MECHANICAL' => 'Mechanical breakdown', 'ELECTRICAL' => 'Electrical fault', 'MATERIAL' => 'Waiting for material',
        'CHANGEOVER' => 'Die or colour change', 'QUALITY' => 'Quality problem', 'POWER' => 'Power cut',
        'CLEANING' => 'Cleaning', 'OTHER' => 'Other',
    ];

    public function board(): void
    {
        $sets = Db::call('sp_shop_floor', [$this->uid()]);
        $open = [];
        foreach (Db::rows('sp_downtime_list', [$this->uid(), 2]) as $d) {
            if ($d['end_time'] === null) {
                $open[$d['workstation_id']] = $d;
            }
        }
        $atMachine = [];
        foreach (Db::rows('sp_machine_stock_levels', [$this->uid()]) as $l) {
            $atMachine[$l['workstation_id']][] = $l;
        }
        $stepsDone = [];
        foreach (Db::rows('sp_job_steps_summary', [$this->uid()]) as $s) {
            $stepsDone[$s['job_card_id']] = (int) $s['steps_done'];
        }
        $this->render('shop_floor/board', [
            'reworks' => Db::rows('sp_rework_queue', [$this->uid()]),
            'title' => 'Shop floor', 'cards' => $sets[0] ?? [], 'workstations' => $sets[1] ?? [], 'openStops' => $open, 'reasons' => self::REASONS,
            'stepsDone' => $stepsDone, 'atMachine' => $atMachine,
        ]);
    }

    public function rework(array $p): void
    {
        $finish = $this->str('action') === 'FINISH';
        if (mb_strlen($this->str('notes'))>500) throw new AppError('Use up to 500 characters for the correction.');
        Db::call('sp_rework_step', [$this->uid(), $p['id'], $this->str('action'),
            $finish ? $this->quantity('metres') : null, $this->nul('notes')]);
        Flash::success($finish ? 'Correction recorded. Awaiting a fresh QC inspection.' : 'Rework started.');
        redirect('/shop-floor#rework');
    }

    public function cartons(): void
    {
        $query = mb_substr(trim((string)($_GET['q'] ?? '')),0,100);
        $this->render('shop_floor/cartons', [
            'title' => 'Production cartons', 'query' => $query,
            'page' => $this->pageNumber(),
            'rows' => Db::rows('sp_production_cartons_page', [$this->uid(), $query, ($this->pageNumber()-1)*100]),
        ]);
    }

    public function run(array $p): void
    {
        $this->showRun($p['id'], false);
    }

    public function storeRun(array $p): void
    {
        $this->showRun($p['id'], true);
    }

    private function showRun(string $id, bool $store): void
    {
        $serial = $store ? null : mb_substr(trim((string)($_GET['carton'] ?? '')),0,60);
        $page = $serial ? 1 : $this->pageNumber();
        $sets = Db::call('sp_run_detail_page', [$this->uid(), $id, (int)$store, ($page-1)*100, $serial ?: null]);
        $job = $this->must($sets[0][0] ?? null);
        $lots = $held = [];
        foreach ($sets[2] ?? [] as $lot) $lots[$lot['item_id']][] = $lot;
        foreach ($sets[3] ?? [] as $lot) $held[$lot['item_id']][] = $lot;
        $this->render('shop_floor/run', [
            'title' => ($store ? 'Issue material' : 'Production') . ' · ' . $job['work_order_number'],
            'job' => $job, 'store' => $store, 'needs' => $sets[1] ?? [], 'lots' => $lots, 'held' => $held,
            'issuePlan' => $this->issuePlan($sets[1] ?? [], $lots),
            'page'=>$page, 'serial'=>$serial, 'previousBox'=>$sets[7][0] ?? null, 'retained'=>$sets[8] ?? [],
            'moves' => $sets[4] ?? [], 'boxes' => $sets[5] ?? [], 'entries' => $sets[6] ?? [],
        ]);
    }

    /** Propose remaining quantities from the oldest receipt lots, then unbatched stock. */
    private function issuePlan(array $needs, array $lots): array
    {
        $plan = [];
        foreach ($needs as $need) {
            $item = $need['item_id'];
            $left = round((float)$need['to_issue'], 3);
            if ($left <= 0) continue;
            if ($left > (float)$need['in_store']) return [];
            $version = (int)$need['moves'];
            foreach ($lots[$item] ?? [] as $lot) {
                $take = min($left, (float)$lot['remaining']);
                $plan[] = [
                    'item' => $item, 'batch' => $lot['batch_id'], 'version' => $version++,
                    'qty' => number_format($take, 3, '.', ''),
                    'code' => $need['code'], 'unit' => $need['uom'], 'lot' => $lot['batch_number'],
                ];
                $left = round($left - $take, 3);
                if ($left <= 0) break;
            }
            if ($left > 0) return [];
        }
        return $plan;
    }

    private function quantity(string $key, bool $zero = false): string
    {
        $value = $this->str($key);
        if (!preg_match('/^\d{1,13}(\.\d{1,3})?$/D', $value) || (!$zero && (float)$value <= 0)) {
            throw new AppError('Check the quantity. Use up to three decimal places.');
        }
        return $value;
    }

    private function revision(): int
    {
        if (!ctype_digit($this->str('revision'))) throw new AppError('Reload the current job first.');
        return (int)$this->str('revision');
    }

    public function transfer(array $p): void
    {
        $kind = $this->str('kind');
        if ($kind === 'ISSUE_ALL') {
            $plan = $this->str('plan');
            if (!is_array(json_decode($plan, true))) throw new AppError('Reload the job to review the material issue.');
            Db::call('sp_run_transfers', [$this->uid(), $p['id'], $kind, $plan]);
            Flash::success('All remaining materials issued to the job.');
            redirect($this->backTo('/machine-stock'));
        }
        $batch = $this->str('batch');
        if ($batch === '') throw new AppError('Select a material lot.');
        Db::call('sp_run_transfer', [$this->uid(), $p['id'], $kind, $this->str('item'),
            $batch === 'unbatched' ? null : $batch, $this->quantity('qty'), $this->revision()]);
        Flash::success($kind === 'ISSUE' ? 'Material issued to the job.' : 'Unused material returned to Stores.');
        redirect($this->backTo('/machine-stock'));
    }

    public function output(array $p): void
    {
        $type = $this->str('type');
        $qty = $this->quantity('amount');
        Db::call('sp_production_record', [$this->uid(), $p['id'], $type, $qty, $this->quantity('previous', true)]);
        Flash::success($type === 'METERS' ? "Recorded $qty m and updated material balances." : "Recorded $qty kg of scrap.");
        redirect('/job-cards/' . $p['id'] . '/run');
    }

    public function retain(array $p): void
    {
        $release = $this->nul('release');
        if (($release !== null && !ctype_digit($release)) || mb_strlen($this->str('location'))>150) {
            throw new AppError('Check the storage location or lot.');
        }
        Db::call('sp_run_retain', [$this->uid(), $p['id'], $this->revision(), $this->nul('kind'),
            $release === null ? $this->quantity('stored_m') : null, $this->nul('location'), $release]);
        Flash::success($release === null ? 'Stored against this batch.' : 'Metres available for boxing on this run.');
        redirect('/job-cards/' . $p['id'] . '/run#cartons');
    }

    public function carton(array $p): void
    {
        if (($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json') {
            header('Content-Type: application/json');
            try {
                echo json_encode($this->saveCarton($p), JSON_THROW_ON_ERROR);
            } catch (AppError $e) {
                http_response_code(422);
                echo json_encode(['error'=>$e->getMessage()]);
            }
            return;
        }
        $row = $this->saveCarton($p);
        Flash::success($row['serial'] . ($this->nul('void_serial') ? ' voided. Its metres are available again.' : ' recorded.'));
        redirect('/job-cards/' . $p['id'] . '/run#cartons');
    }

    private function saveCarton(array $p): array
    {
        $void = $this->nul('void_serial');
        if (mb_strlen($this->str('printed')) > 60 || mb_strlen($this->str('reason')) > 200) {
            throw new AppError('Check the printed serial or correction reason.');
        }
        $row = Db::row('sp_run_carton', [$this->uid(), $p['id'], $this->revision(), $this->nul('printed'),
            $void ? null : $this->quantity('metres'), $void ? null : $this->quantity('weight'),
            $void, $this->nul('reason')]);
        return $row;
    }

    /** Add metres or kg of scrap to a job card. */
    public function log(): void
    {
        $type = $this->str('type');
        $amount = $this->str('amount');
        if (!in_array($type, ['METERS', 'SCRAP'], true)) {
            throw new AppError('Choose metres or scrap.');
        }
        if (!is_numeric($amount) || (float) $amount <= 0) {
            throw new AppError('Enter an amount above zero.');
        }
        $jc = $this->str('job_card_id');
        if ($jc === '') {
            throw new AppError('No job card selected.');
        }
        Db::call('sp_production_log', [$this->uid(), $jc, $type, $amount]);
        Flash::success($type === 'METERS' ? "Logged +$amount m." : "Logged $amount kg of scrap.");
        redirect($this->backTo('/shop-floor'));
    }

    public function downtime(): void
    {
        $days = (int) ($_GET['days'] ?? 30);
        $days = in_array($days, [7, 30, 90], true) ? $days : 30;
        $this->render('shop_floor/downtime', ['title' => 'Downtime', 'rows' => Db::rows('sp_downtime_list', [$this->uid(), $days]), 'days' => $days, 'reasons' => self::REASONS]);
    }

    public function startStop(): void
    {
        $reason = $this->str('reason_code');
        if (!isset(self::REASONS[$reason])) {
            throw new AppError('Choose why the machine stopped.');
        }
        $ws = $this->str('workstation_id');
        if ($ws === '') {
            throw new AppError('No workstation selected.');
        }
        Db::callOut('sp_downtime_start', [$this->uid(), $ws, $this->nul('job_card_id'), $reason, $this->nul('notes')]);
        Flash::success('Stop logged. The machine is marked as in maintenance.');
        redirect($this->backTo('/shop-floor'));
    }

    public function endStop(array $p): void
    {
        Db::call('sp_downtime_end', [$this->uid(), $p['id']]);
        Flash::success('Machine back in service.');
        redirect($this->backTo('/shop-floor'));
    }
}
