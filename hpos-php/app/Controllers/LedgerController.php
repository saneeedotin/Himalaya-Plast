<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Db;
use App\Core\Csv;

/** Receivables (with ageing) and payables. */
final class LedgerController extends Controller
{
    public const BUCKETS = ['NOT_DUE' => 'Not yet due', '1-30' => '1-30 days late', '31-60' => '31-60 days late', '61-90' => '61-90 days late', '90+' => 'Over 90 days late'];

    public function receivables(): void
    {
        $sets = Db::call('sp_receivables', [$this->uid()]);
        $this->export('receivables', $sets[0] ?? []);
        $buckets = [];
        foreach ($sets[1] ?? [] as $b) {
            $buckets[$b['aging_bucket']] = $b;
        }
        $this->render('ledgers/receivables', ['title' => 'Receivables', 'rows' => $sets[0] ?? [], 'buckets' => $buckets]);
    }

    public function payables(): void
    {
        $rows = Db::rows('sp_payables', [$this->uid()]);
        $this->export('payables', $rows);
        $this->render('ledgers/payables', ['title'=>'Payables','rows'=>$rows]);
    }

    private function export(string $name, array $rows): void
    {
        if (($_GET['format'] ?? '') !== 'csv' || !$rows) return;
        foreach ($rows as &$row) unset($row['id'], $row['supplier_id'], $row['customer_id']);
        unset($row);
        Csv::send($name.'_'.date('Y-m-d').'.csv',array_keys($rows[0]),array_map('array_values',$rows));
    }
}
