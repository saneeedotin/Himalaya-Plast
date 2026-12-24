<?php
declare(strict_types=1);

namespace App\Core;

/** Find working days on the earliest free machine. Dates are inclusive. */
final class SlotPlanner
{
    public static function suggest(array $lines, array $machines, array $busy, float $speed, string $today, array $holidays=[]): array
    {
        $byMachine = [];
        foreach ($machines as $w) {
            if ($w['status'] !== 'MAINTENANCE' && !$w['stopped']) {
                $byMachine[$w['id']] = [];
            }
        }
        foreach ($busy as $slot) {
            if (isset($byMachine[$slot['machine_id']])) {
                $byMachine[$slot['machine_id']][] = [$slot['start_day'], $slot['end_day']];
            }
        }

        $suggested = [];
        foreach ($lines as $line) {
            $days = max(1, (int) ceil((float)$line['qty'] / max(1, $speed)));
            // Limit the search even for intentionally oversized order quantities.
            if ($days > 121) continue;
            $best = null;
            foreach ($byMachine as $id => $ranges) {
                sort($ranges);
                $start = self::workingDay($today, $holidays);
                $end = self::workingDay($start, $holidays, $days - 1);
                foreach ($ranges as [$from, $to]) {
                    if ($to < $start) continue;
                    if ($end < $from) break;
                    if ($to === '9999-12-31') continue 2;
                    $start = self::workingDay(self::plus($to, 1), $holidays);
                    $end = self::workingDay($start, $holidays, $days - 1);
                }
                if (!$best || $start < $best['start']) {
                    $best = ['machine'=>$id, 'start'=>$start, 'end'=>$end, 'die'=>''];
                }
            }
            if ($best) {
                $byMachine[$best['machine']][] = [$best['start'], $best['end']];
                $suggested[$line['id']] = $best;
            }
        }
        return $suggested;
    }

    /** Closed dates are pauses within a reservation. They contribute no capacity. */
    public static function workingDay(string $date, array $holidays, int $offset=0): string
    {
        while (true) {
            if (date('w', strtotime($date)) !== '0' && !isset($holidays[$date]) && $offset-- === 0) return $date;
            $date = self::plus($date, 1);
        }
    }

    private static function plus(string $date, int $days): string
    {
        return (new \DateTimeImmutable($date))->modify("+$days days")->format('Y-m-d');
    }
}
