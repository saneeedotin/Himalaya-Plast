<?php
declare(strict_types=1);

namespace App\Core;

/** CSV download. A UTF-8 byte-order mark is written so Excel reads rupee signs and accents correctly. */
final class Csv
{
    /** Preserve signed decimals while treating spreadsheet instructions as text. */
    public static function cell(mixed $value): mixed
    {
        if (!is_string($value) || preg_match('/^-\d+(?:\.\d+)?$/D', $value)) {
            return $value;
        }
        return preg_match('/^(?:[\t\r\n]|[\x00-\x20\p{Z}\x{FEFF}]*[=+@-])/u', $value) ? "'" . $value : $value;
    }

    /**
     * @param list<string> $header
     * @param list<list<scalar|null>> $rows
     */
    public static function send(string $filename, array $header, array $rows): never
    {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) . '"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, array_map([self::class, 'cell'], $header), ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($out, array_map([self::class, 'cell'], $row), ',', '"', '');
        }
        fclose($out);
        exit;
    }
}
