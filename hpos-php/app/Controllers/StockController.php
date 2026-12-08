<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Db;

/** Stock position, the stock ledger and batches. */
final class StockController extends Controller
{
    public const TIERS = ItemController::CATEGORIES;

    public function index(): void
    {
        $tier = (string) ($_GET['tier'] ?? '');
        $tier = isset(self::TIERS[$tier]) ? $tier : null;
        $low = ($_GET['low'] ?? '') === '1';
        $rows = Db::rows('sp_inventory_status', [$this->uid()]);
        $rows = array_values(array_filter($rows, static fn (array $r): bool => ($tier === null || $r['tier'] === $tier) && (!$low || (int) $r['reorder_alert'] === 1)));
        $atMachines = [];
        foreach (Db::rows('sp_stock_locations', [$this->uid()]) as $l) {
            $atMachines[$l['item_id']] = (float) $l['at_machines'];
        }
        $this->render('stock/index', ['title' => 'Stock', 'rows' => $rows, 'tier' => $tier, 'low' => $low, 'atMachines' => $atMachines]);
    }

    public function ledger(): void
    {
        $item = (string) ($_GET['item'] ?? '');
        $item = preg_match('/^[0-9a-f-]{36}$/i', $item) ? $item : null;
        $limit = (int) ($_GET['limit'] ?? 100);
        $limit = in_array($limit, [50, 100, 500], true) ? $limit : 100;
        $items = [];
        foreach (Db::rows('sp_inventory_status', [$this->uid()]) as $i) {
            $items[$i['item_id']] = $i['code'] . ' ' . $i['name'];
        }
        $this->render('stock/ledger', ['title' => 'Stock ledger', 'rows' => Db::rows('sp_stock_ledger', [$this->uid(), $item, $limit]), 'items' => $items, 'item' => $item, 'limit' => $limit]);
    }

    public function batches(): void
    {
        $source = (string) ($_GET['source'] ?? '');
        $source = in_array($source, ['PURCHASE', 'EXTRUSION', 'ADJUSTMENT'], true) ? $source : null;
        $q = trim((string) ($_GET['q'] ?? ''));
        $rows = Db::rows('sp_batch_list', [$this->uid(), $source]);
        if ($q !== '') {
            $rows = array_values(array_filter($rows, static fn (array $b): bool => stripos($b['batch_number'] . ' ' . $b['item_name'] . ' ' . $b['item_code'], $q) !== false));
        }
        $this->render('stock/batches', ['title' => 'Batches', 'rows' => $rows, 'source' => $source, 'q' => $q]);
    }
}
