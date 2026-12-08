<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AppError;
use App\Core\Db;
use App\Core\Flash;

/** Hourly handover notes between operators, with historical shift records. */
final class HandoverController extends Controller
{
    public const SHIFTS = ['MORNING' => 'Morning', 'AFTERNOON' => 'Afternoon', 'NIGHT' => 'Night'];

    public function index(): void
    {
        $status = (string) ($_GET['status'] ?? '');
        $status = in_array($status, ['PENDING', 'ACCEPTED'], true) ? $status : null;
        $this->render('handovers/index', ['title' => 'Hourly handovers', 'rows' => Db::rows('sp_shift_handover_list', [$this->uid(), $status]), 'status' => $status]);
    }

    public function create(): void
    {
        $this->render('handovers/form', $this->formData(['hour' => date('Y-m-d\TH:00')]));
    }

    public function store(): void
    {
        $row = ['hour' => $this->str('hour'), 'workstation_id' => $this->str('workstation_id'), 'scrap_qty' => $this->str('scrap_qty'), 'notes' => $this->str('notes')];
        $this->saving(function () use ($row) {
            $hour = preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:00$/D', $row['hour'])
                ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $row['hour']) : false;
            if (!$hour || $hour->format('Y-m-d\TH:00') !== $row['hour']) {
                throw new AppError('Choose the start of an hour, for example 14:00.');
            }
            if ($row['workstation_id'] === '') {
                throw new AppError('Choose the workstation.');
            }
            if ($row['scrap_qty'] !== '' && (!is_numeric($row['scrap_qty']) || (float) $row['scrap_qty'] < 0)) {
                throw new AppError('Scrap must be a number, zero or more.');
            }
            Db::call('sp_hourly_handover_create', [$this->uid(), $hour->format('Y-m-d H:i:s'), $row['workstation_id'], $row['scrap_qty'] === '' ? 0 : $row['scrap_qty'], $row['notes'] ?: null]);
            Flash::success('Hourly handover recorded. The next operator can accept it.');
            redirect('/handovers');
        }, 'handovers/form', $this->formData($row));
    }

    public function accept(array $p): void
    {
        Db::call('sp_shift_handover_accept', [$this->uid(), $p['id']]);
        Flash::success('Handover accepted.');
        redirect('/handovers');
    }

    private function formData(array $row): array
    {
        $ws = [];
        foreach (Db::rows('sp_workstation_list', [$this->uid()]) as $w) {
            $ws[$w['id']] = $w['code'] . ' ' . $w['name'];
        }
        return ['title' => 'New hourly handover', 'row' => $row, 'workstations' => $ws];
    }
}
