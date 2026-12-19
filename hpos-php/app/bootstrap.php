<?php
declare(strict_types=1);

define('HPOS_ROOT', dirname(__DIR__));

spl_autoload_register(static function (string $class): void {
    if (strncmp($class, 'App\\', 4) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require __DIR__ . '/helpers.php';

use App\Core\Config;

if (PHP_SAPI !== 'cli') {
    ini_set('display_errors', '0');
}
Config::load();

date_default_timezone_set(Config::get('timezone', 'Asia/Kolkata'));

if (!headers_sent()) {
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; frame-ancestors 'none'; form-action 'self'; base-uri 'self'; object-src 'none'");
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    if (is_https()) {
        header('Strict-Transport-Security: max-age=15552000');
    }
}

$secure = is_https();
session_name('hpos_flash');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => $secure,
    'httponly' => true,
    'samesite' => 'Lax',
]);
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
if (PHP_SAPI !== 'cli') {
    session_start();
}

// Delivery runs in tools/cron.php so slow push services cannot block requests.
set_exception_handler(static function (Throwable $e): void {
    error_log('[hpos] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    if (PHP_SAPI === 'cli') {
        // command-line tools: a plain message and a failing exit code, never an HTML page
        fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
        exit(1);
    }
    if (!headers_sent()) {
        http_response_code(500);
    }
    try {
        App\Core\View::render('errors/500', ['title' => 'Something went wrong', 'detail' => Config::get('debug') ? $e->getMessage() : null], 'bare');
    } catch (Throwable) {
        echo 'Something went wrong.';
    }
});
