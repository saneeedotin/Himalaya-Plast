<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\AppError;
use App\Core\Db;

/** One search box across orders, invoices, customers, suppliers, items, batches, purchase orders, work orders and staff. */
final class SearchController extends Controller
{
    private const LABELS = [
        'PAGE' => 'Pages', 'CUSTOMER' => 'Customers', 'SUPPLIER' => 'Suppliers',
        'ORDER' => 'Sales orders', 'INVOICE' => 'Invoices',
        'ITEM' => 'Items', 'BATCH' => 'Batches', 'USER' => 'Staff', 'PO' => 'Purchase orders', 'WORK ORDER' => 'Work orders',
    ];

    /** Match menu labels, common synonyms and workflow stages without exposing hidden links. */
    private function pages(string $q): array
    {
        $nav = require HPOS_ROOT . '/app/nav.php';
        $stages = require HPOS_ROOT . '/app/order_stages.php';
        $aliases = [
            '/customers' => 'clients', '/suppliers' => 'vendors', '/items' => 'products',
            '/purchase-orders' => 'purchase orders', '/orders' => 'sales orders',
            '/stock' => 'inventory', '/boms' => 'boms', '/users' => 'staff',
            '/workstations' => 'machines', '/collections' => 'collections invoices',
        ];
        $query = trim(mb_strtolower(preg_replace('/[\s-]+/u', ' ', $q) ?? $q));
        if (mb_strlen($query) < 2) {
            return [];
        }
        $matches = [];
        foreach ($nav as $group) {
            $section = $stages[$group['stage'] ?? 0] ?? $group['group'] ?? '';
            foreach (visible_nav_items($group) as $item) {
                $title = mb_strtolower(str_replace('-', ' ', $item['label']));
                $path = $item['path'];
                $rank = match (true) {
                    $title === $query, $title === $query . 's' => 0,
                    str_starts_with($title, $query) => 1,
                    str_contains($title, $query) => 2,
                    str_contains($aliases[$path] ?? '', $query) => 3,
                    str_contains(mb_strtolower(str_replace('-', ' ', $section)), $query) => 4,
                    default => null,
                };
                if ($rank !== null) {
                    $matches[$rank][] = ['kind' => 'PAGE', 'title' => $item['label'], 'subtitle' => $section, 'url' => $path];
                }
            }
        }
        ksort($matches);
        return array_merge(...array_values($matches));
    }

    /** Both views use the same ordering, with contacts before transactions. */
    private function groups(string $q, bool $suggest): array
    {
        $q = mb_substr($q, 0, 100);
        $args = [$this->uid(), $q];
        $rows = Db::rows($suggest ? 'sp_search_suggest' : 'sp_search', $args);
        // The full query stops at 60 rows. Orders alone can exhaust that limit.
        if (!$suggest && count($rows) === 60) {
            $seen = array_column($rows, 'url');
            foreach (Db::rows('sp_search_suggest', $args) as $row) {
                if (in_array($row['kind'], ['CUSTOMER', 'SUPPLIER'], true) && !in_array($row['url'], $seen, true)) {
                    $rows[] = $row;
                }
            }
        }
        $pages = $this->pages($q);
        $groups = array_fill_keys(array_keys(self::LABELS), []);
        $groups['PAGE'] = $suggest ? array_slice($pages, 0, 4) : $pages;
        foreach ($rows as $row) {
            $groups[$row['kind']][] = $row;
        }
        return array_filter($groups);
    }

    public function index(): void
    {
        $q = trim((string) ($_GET['q'] ?? ''));
        $groups = [];
        $message = null;
        if ($q !== '') {
            try {
                $groups = $this->groups($q, false);
            } catch (AppError $e) {
                if ($e->isForbidden()) {
                    throw $e;
                }
                $message = $e->getMessage();
            }
        }
        $count = array_sum(array_map('count', $groups));
        $this->render('search/index', ['title' => 'Search', 'q' => $q, 'groups' => $groups, 'message' => $message, 'count' => $count, 'labels' => self::LABELS]);
    }

    /** JSON for the header's search-as-you-type: a few matches per kind, only what this user may read. */
    public function suggest(): void
    {
        $q = trim((string) ($_GET['q'] ?? ''));
        $out = ['q' => $q, 'groups' => [], 'message' => null];
        try {
            foreach ($this->groups($q, true) as $kind => $rows) {
                $items = [];
                foreach ($rows as $r) {
                    $items[] = ['title' => (string) $r['title'], 'subtitle' => (string) $r['subtitle'], 'url' => url($r['url'])];
                }
                $out['groups'][] = ['label' => self::LABELS[$kind] ?? $kind, 'items' => $items];
            }
        } catch (AppError $e) {
            if ($e->isForbidden()) {
                http_response_code(403);
            }
            $out['message'] = $e->getMessage();
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
