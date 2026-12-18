<?php
declare(strict_types=1);

namespace App\Core;

/** Find consecutive calendar days on the earliest free machine. Dates are inclusive. */
final class SlotPlanner
{
    public static function suggest(array $lines, array $machines, array $busy, float $speed, string $today): array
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
            $best = null;
            foreach ($byMachine as $id => $ranges) {
                sort($ranges);
                $start = $today;
                foreach ($ranges as [$from, $to]) {
                    if ($to < $start) continue;
                    if (self::plus($start, $days - 1) < $from) break;
                    if ($to === '9999-12-31') continue 2;
                    $start = self::plus($to, 1);
                }
                if (!$best || $start < $best['start']) {
                    $best = ['machine'=>$id, 'start'=>$start, 'end'=>self::plus($start, $days - 1), 'die'=>''];
                }
            }
            if ($best) {
                $byMachine[$best['machine']][] = [$best['start'], $best['end']];
                $suggested[$line['id']] = $best;
            }
        }
        return $suggested;
    }

    private static function plus(string $date, int $days): string
    {
        return (new \DateTimeImmutable($date))->modify("+$days days")->format('Y-m-d');
    }
}
