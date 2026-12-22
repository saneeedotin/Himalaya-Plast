<?php
declare(strict_types=1);

namespace App\Core;

/** Only the redirect carrying this request’s receipt may display its messages. */
final class Flash
{
    private static array $pending = [];

    public static function add(string $type, string $message): void
    {
        self::$pending[] = ['type' => $type, 'message' => $message];
    }

    public static function success(string $message): void { self::add('success', $message); }
    public static function error(string $message): void   { self::add('error', $message); }

    public static function destination(string $path): string
    {
        if (!self::$pending) {
            return $path;
        }
        $key = bin2hex(random_bytes(16));
        $_SESSION['receipts'][$key] = [Auth::tokenHash(), time(), self::$pending];
        $_SESSION['receipts'] = array_slice($_SESSION['receipts'], -32, null, true);
        self::$pending = [];

        [$url, $fragment] = array_pad(explode('#', $path, 2), 2, null);
        return $url . (str_contains($url, '?') ? '&' : '?') . '_flash=' . $key
            . ($fragment === null ? '' : '#' . $fragment);
    }

    /** @return list<array{type:string,message:string}> */
    public static function take(): array
    {
        $messages = self::$pending;
        self::$pending = [];
        $key = $_GET['_flash'] ?? null;
        if (is_string($key) && isset($_SESSION['receipts'][$key])) {
            [$login, $created, $saved] = $_SESSION['receipts'][$key];
            unset($_SESSION['receipts'][$key]);
            if ($login === Auth::tokenHash() && time() - $created < 300) {
                return array_merge($saved, $messages);
            }
        }
        return $messages;
    }
}
