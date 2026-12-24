<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AppError;
use App\Core\Db;
use App\Core\Flash;
use App\Core\SlotPlanner;

/**
 * The production planning board: machines down the side, days across the top, each planned job card a bar.
 * The database checks both machines and dies again under lock before saving.
 */
final class PlanningController extends Controller
{
    public const DAYS = 14;

    public function board(): void
    {
        $monday = $this->monday($this->dateParam('from', date('Y-m-d')));
        $sets = Db::call('sp_plan_board', [$this->uid(), $monday, self::DAYS]);
        $today = date('Y-m-d');
        $days = [];
        $holidays = array_column($sets[3] ?? [], 'reason', 'closed_day');
        for ($i = 0; $i < self::DAYS; $i++) {
            $d = strtotime("$monday +$i day");
            $days[] = ['date' => date('Y-m-d', $d), 'dow' => date('D', $d), 'day' => date('d', $d), 'closed' => $holidays[date('Y-m-d', $d)] ?? (date('w',$d)==='0' ? 'Sunday' : ''), 'today' => date('Y-m-d', $d) === $today];
        }
        [$queue,$proposals] = can('SalesOrders','read') ? Db::call('sp_schedule_queue', [$this->uid()]) : [[],[]];
        $byMachine = [];
        foreach ($proposals as $j) {
            if ($j['planned_start'] <= $days[self::DAYS-1]['date'] && $j['planned_end'] >= $monday) {
                $byMachine[$j['workstation_id']][] = $j;
            }
        }
        foreach ($sets[1] ?? [] as $j) {
            $byMachine[$j['workstation_id']][] = $j;
        }
        $rows = [];
        foreach ($sets[0] ?? [] as $ws) {
            $jobs = $byMachine[$ws['id']] ?? [];
            usort($jobs, static fn($a,$b) => $a['planned_start'] <=> $b['planned_start']);
            $rows[] = ['ws' => $ws, 'lanes' => $this->lanes($jobs, $monday, $today)];
        }
        $canQuality = can('QC', 'read');
        $canDispatch = can('Dispatch', 'read');
        $jobIds = array_column(array_merge($sets[1] ?? [], $sets[2] ?? []), 'job_card_id');
        $progress = ($canQuality || $canDispatch) && $jobIds
            ? Db::rows('sp_planning_progress', [$this->uid(), json_encode($jobIds, JSON_THROW_ON_ERROR)])
            : [];
        $this->render('planning/board', [
            'title' => 'Planning board', 'days' => $days, 'rows' => $rows, 'unplanned' => $sets[2] ?? [], 'from' => $monday,
            'prev' => date('Y-m-d', strtotime("$monday -7 day")), 'next' => date('Y-m-d', strtotime("$monday +7 day")),
            'thisWeek' => $this->monday($today), 'today' => $today,
            'holidays'=>$holidays, 'canEditCalendar'=>!empty($sets[4][0]['can_edit']) && can('WorkOrders','update'),
            'progress' => $progress, 'canQuality' => $canQuality, 'canDispatch' => $canDispatch, 'queue'=>$queue,
        ]);
    }

    public function calendar(): void
    {
        $day = $this->str('day');
        $reason = $this->str('remove') === '1' ? null : $this->str('reason');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day) || date('Y-m-d', (int)strtotime($day)) !== $day
            || mb_strlen((string)$reason)>100) {
            throw new AppError('Check the date and keep the name within 100 characters.');
        }
        Db::call('sp_calendar_save', [$this->uid(), $day, $reason]);
        Flash::success('Calendar updated. Review any existing bookings across this date.');
        redirect('/planning?from='.$day);
    }

    public function schedule(array $p): void
    {
        $data = $this->scheduleData($p['id']);
        $this->render('planning/schedule', $data);
    }

    public function scheduleSave(array $p): void
    {
        $id = $p['id'];
        $data = $this->scheduleData($id);
        $slots = [];
        foreach ($data['lines'] as $l) {
            $slot = ['line'=>$l['id']];
            foreach (['machine','die','start','end'] as $key) {
                $slot[$key] = (string)($_POST[$key][$l['id']] ?? '');
            }
            $slots[] = $slot;
            $data['values'][$l['id']] = $slot;
        }
        $data['priority'] = $this->str('priority');
        $data['plan']['plan_version'] = (int)$this->str('version');
        $data['plan']['revision'] = (int)$this->str('revision');
        $this->saving(function () use ($id, $data, $slots) {
            $plan = $data['plan'];
            Db::call('sp_schedule_save', [$this->uid(),$id,$plan['revision'],$plan['plan_version'],
                $data['priority'],json_encode($slots, JSON_THROW_ON_ERROR)]);
            if ($this->str('next') === 'release' && can('SalesOrders','update')) {
                // The plan is saved first. A later edit must invalidate this release attempt.
                try {
                    Db::call('sp_release_order',[$this->uid(),$id,$plan['plan_version']+1]);
                    Flash::success('Plan saved and released to production. Materials reserved.');
                } catch (AppError $e) {
                    if ($e->isForbidden()) throw $e;
                    Flash::error('Plan saved. Release blocked. '.$e->getMessage());
                }
            } else {
                Flash::success('Schedule saved. Stock will be reserved when the order is released.');
            }
            redirect('/orders/' . $id);
        }, 'planning/schedule', $data);
    }

    private function scheduleData(string $id): array
    {
        [$header,$lines,$machines,$dies,$busy,$materials,$purchases,$closed] = Db::call('sp_schedule_detail', [$this->uid(),$id]);
        if (!$header) {
            throw new AppError('Only approved or planned orders can be scheduled. Reopen the planning board.');
        }
        $plan = $header[0];
        $priority = $plan['priority'] ?: 'Normal';
        $holidays = array_column($closed, 'reason', 'closed_day');
        $suggestions = SlotPlanner::suggest($lines,$machines,$busy,(float)$plan['speed'],date('Y-m-d'),$holidays);
        $values = $suggestions;
        foreach ($lines as $line) {
            if ($line['machine_id'] && empty($_GET['suggest'])) {
                $values[$line['id']] = ['machine'=>$line['machine_id'], 'die'=>$line['die_id'],
                    'start'=>$line['start_day'], 'end'=>$line['end_day']];
            }
        }
        return compact('plan','holidays','priority','lines','machines','dies','busy','materials','purchases','id','values')
            + ['title'=>'Schedule ' . $plan['order_number']];
    }

    public function edit(array $p): void
    {
        $this->render('planning/form', $this->formData($p['id'], null));
    }

    public function save(array $p): void
    {
        $row = ['workstation_id' => $this->str('workstation_id'), 'planned_start' => $this->str('planned_start'), 'planned_end' => $this->str('planned_end')];
        $this->saving(function () use ($p, $row) {
            foreach (['planned_start', 'planned_end'] as $k) {
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $row[$k]) || strtotime($row[$k]) === false) {
                    throw new AppError('Give both a start and an end date.');
                }
            }
            Db::call('sp_job_card_plan', [$this->uid(), $p['id'], $row['workstation_id'] ?: null, $row['planned_start'], $row['planned_end']]);
            Flash::success('Planned.');
            redirect('/planning?from=' . $row['planned_start']);
        }, 'planning/form', $this->formData($p['id'], $row));
    }

    public function clear(array $p): void
    {
        Db::call('sp_job_card_unplan', [$this->uid(), $p['id']]);
        Flash::success('Plan removed. The job is in the unplanned list again.');
        redirect('/planning');
    }

    /**
     * Lays one machine's jobs into rows that do not overlap. Each row is a list of cells to draw across the window:
     * ['gap', days] for empty days and ['bar', days, job, cutBefore, cutAfter] for a job.
     *
     * @return list<list<array>>
     */
    private function lanes(array $jobs, string $from, string $today): array
    {
        $startTs = strtotime($from);
        $last = self::DAYS - 1;
        $lanes = [];
        foreach ($jobs as $j) {
            $s = max(0, (int) round((strtotime((string) $j['planned_start']) - $startTs) / 86400));
            $e = min($last, (int) round((strtotime((string) $j['planned_end']) - $startTs) / 86400));
            $j['late'] = $j['status'] !== 'COMPLETED' && (string) $j['planned_end'] < $today;
            $bar = ['s' => $s, 'e' => $e, 'job' => $j, 'before' => (string) $j['planned_start'] < $from, 'after' => (int) round((strtotime((string) $j['planned_end']) - $startTs) / 86400) > $last];
            $placed = false;
            foreach ($lanes as &$lane) {
                if ($lane[count($lane) - 1]['e'] < $s) {
                    $lane[] = $bar;
                    $placed = true;
                    break;
                }
            }
            unset($lane);
            if (!$placed) {
                $lanes[] = [$bar];
            }
        }
        $out = [];
        foreach ($lanes ?: [[]] as $lane) {
            $cells = [];
            $at = 0;
            foreach ($lane as $b) {
                if ($b['s'] > $at) {
                    $cells[] = ['gap', $b['s'] - $at];
                }
                $cells[] = ['bar', $b['e'] - $b['s'] + 1, $b['job'], $b['before'], $b['after']];
                $at = $b['e'] + 1;
            }
            if ($at < self::DAYS) {
                $cells[] = ['gap', self::DAYS - $at];
            }
            $out[] = $cells;
        }
        return $out;
    }

    private function monday(string $date): string
    {
        $t = strtotime($date);
        return date('Y-m-d', strtotime('-' . ((int) date('N', $t) - 1) . ' day', $t));
    }

    private function formData(string $id, ?array $row): array
    {
        $sets = Db::call('sp_job_card_plan_get', [$this->uid(), $id]);
        $job = $this->must($sets[0][0] ?? null);
        $machines = [];
        foreach ($sets[1] ?? [] as $w) {
            $machines[$w['id']] = $w['code'] . ' ' . $w['name'] . (in_array($w['status'], ['MAINTENANCE','STOPPED'], true) ? ' (unavailable)' : '');
        }
        $holidays = array_column($sets[2] ?? [], 'reason', 'closed_day');
        $start = $job['planned_start'] ? substr((string) $job['planned_start'], 0, 10) : SlotPlanner::workingDay(date('Y-m-d'),$holidays);
        $row ??= ['workstation_id' => $job['current_workstation_id'], 'planned_start' => $start,
            'planned_end' => $job['planned_end'] ? substr((string) $job['planned_end'], 0, 10) : SlotPlanner::workingDay($start,$holidays,2)];
        return ['holidays'=>$holidays,'title' => 'Plan ' . $job['work_order_number'], 'job' => $job, 'machines' => $machines, 'row' => $row];
    }
}
