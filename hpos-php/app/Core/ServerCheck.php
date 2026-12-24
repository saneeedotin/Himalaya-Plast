<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use Throwable;

/** Checks the host before anything depends on it. Used by /setup (web) and tools/setup.php (CLI). */
final class ServerCheck
{
    public const OK = 'ok';
    public const WARN = 'warn';
    public const FAIL = 'fail';

    /** @return list<array{label:string,status:string,detail:string}> */
    public static function run(): array
    {
        $r = [];
        $add = static function (string $label, string $status, string $detail) use (&$r): void {
            $r[] = ['label' => $label, 'status' => $status, 'detail' => $detail];
        };

        $add('PHP version', version_compare(PHP_VERSION, '8.0.0', '>=') ? self::OK : self::FAIL, PHP_VERSION . ' (8.0 or newer needed)');

        foreach (['pdo_mysql', 'mbstring', 'json', 'openssl', 'fileinfo'] as $ext) {
            $add("Extension $ext", extension_loaded($ext) ? self::OK : self::FAIL, extension_loaded($ext) ? 'loaded' : 'missing');
        }

        $argon = defined('PASSWORD_ARGON2ID');
        $add('Password hashing', self::OK, $argon
            ? 'argon2id available (matches existing hashes)'
            : 'argon2id missing, new passwords will use bcrypt. Existing argon2id hashes cannot be verified here.');
        if (!$argon) {
            $r[array_key_last($r)]['status'] = self::WARN;
        }

        $savePath = session_save_path() ?: sys_get_temp_dir();
        $add('Session folder writable', is_writable($savePath) ? self::OK : self::FAIL, $savePath);

        $add('Config file', Config::exists() ? self::OK : self::FAIL,
            Config::exists() ? 'found' : 'config/config.php missing (copy config.example.php)');

        if (function_exists('apache_get_modules')) {
            $has = in_array('mod_rewrite', apache_get_modules(), true);
            $add('mod_rewrite', $has ? self::OK : self::WARN, $has ? 'enabled' : 'not enabled; pretty URLs will not work without it');
        } else {
            $add('mod_rewrite', self::WARN, 'cannot be detected from this server API (' . PHP_SAPI . ')');
        }

        $add('HTTPS', is_https() ? self::OK : self::WARN, is_https() ? 'yes' : 'no, the session cookie will not carry the Secure flag');

        self::checkDatabase($add);
        return $r;
    }

    /** @param callable(string,string,string):void $add */
    private static function checkDatabase(callable $add): void
    {
        if (!Config::exists()) {
            return;
        }
        try {
            $pdo = Db::connect(Config::get('db', []));
        } catch (Throwable $e) {
            $add('Database connection', self::FAIL, $e->getMessage());
            return;
        }
        $add('Database connection', self::OK, 'connected to ' . Config::get('db.name'));

        $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
        $isMaria = stripos($version, 'mariadb') !== false;
        $num = preg_match('/(\d+\.\d+\.\d+)/', $version, $m) ? $m[1] : '0.0.0';
        $ok = $isMaria ? version_compare($num, '10.6.0', '>=') : version_compare($num, '8.0.16', '>=');
        $add('Database version', $ok ? self::OK : self::FAIL, $version . ($isMaria ? ' (MariaDB 10.6+ needed)' : ' (MySQL 8.0.16+ needed)'));

        try {
            $pdo->query("SELECT 1 FROM JSON_TABLE('[1]', '\$[*]' COLUMNS (a INT PATH '\$')) t")->fetchAll();
            $add('JSON_TABLE', self::OK, 'works');
        } catch (Throwable $e) {
            $add('JSON_TABLE', self::FAIL, 'not supported: ' . $e->getMessage());
        }

        try {
            $names = $pdo->query("SELECT LOWER(routine_name) FROM information_schema.routines WHERE routine_schema = DATABASE() AND routine_type = 'PROCEDURE'")->fetchAll(\PDO::FETCH_COLUMN);
            $missing = array_diff(['sp_order_step', 'sp_release_order', 'sp_qc_daily_open', 'sp_packing_get', 'sp_packing_finish',
                'sp_order_detail_page','sp_order_journey_page','sp_packing_get_page','sp_packing_shipment','sp_run_detail_page','sp_production_cartons_page',
                'sp_carton_material_save','sp_carton_standard_save','sp_run_retain','sp_run_transfers','sp_delivery_note_page','sp_search_records',
                'sp_training_order','sp_check_po_reference','sp_calendar_save','sp_qc_release_check','sp_apply_advances','sp_bill_save','sp_customer_save_terms','sp_buying_pack_save',
                'sp_bill_shipment','sp_bill_missing_note','sp_shipment_details','sp_shipment_references','sp_operations_report',
                'sp_check_booking','sp_replace_scrap','sp_shortage_draft','sp_note_transport','sp_push_record',
                'sp_collection_page','sp_collection_lookup','sp_collection_archive','sp_collection_list','sp_collection_save','sp_collection_upload','sp_collection_file','sp_collection_reminders'], $names);
            $add('Stored procedures', count($names) > 50 && !$missing ? self::OK : self::FAIL,
                count($names) . ' visible' . ($missing ? '. Missing ' . implode(', ', $missing) : ''));
        } catch (Throwable $e) {
            $add('Stored procedures', self::FAIL, $e->getMessage());
        }

        try {
            $pdo->query("SELECT fn_can('none', 'none', 'none')")->fetchAll();
            $add('EXECUTE privilege', self::OK, 'functions callable');
        } catch (Throwable $e) {
            $add('EXECUTE privilege', self::FAIL, $e->getMessage());
        }

        try {
            $ev = (string) $pdo->query('SELECT @@event_scheduler')->fetchColumn();
            $add('MySQL events', self::OK, "event_scheduler = $ev. " . (strtoupper($ev) === 'ON' ? '' : 'Use tools/cron.php for alerts and session purge.'));
        } catch (Throwable) {
            $add('MySQL events', self::WARN, 'unknown; use tools/cron.php');
        }
    }

    public static function failed(array $results): bool
    {
        foreach ($results as $r) {
            if ($r['status'] === self::FAIL) {
                return true;
            }
        }
        return false;
    }
}
