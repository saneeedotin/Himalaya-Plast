<?php
declare(strict_types=1);

namespace App\Core;

final class PoReader
{
    public static function compare(array $po, array $quote, array $lines): array
    {
        $warnings = [];
        if ($quote['gstin'] && !in_array($quote['gstin'], $po['gstins'] ?? [], true)) {
            $warnings[] = 'The quoted customer GSTIN was not found. Check the buyer on the original.';
        }
        if (!empty($po['delivery']) && $po['delivery'] !== $quote['delivery_date']) {
            $warnings[] = 'The PO shows delivery on ' . $po['delivery'] . '. Review the quoted date.';
        }
        // Compare every line, including repeated codes. Keep missing codes and rates unmatched.
        $keys = static function (array $rows): array {
            $keys = array_map(static fn($l) => [$l['code'] ?? '', trim_zeros($l['qty'] ?? ''), trim_zeros($l['rate'] ?? '')], $rows);
            sort($keys);
            return $keys;
        };
        if ($keys($lines) !== $keys($po['lines'] ?? [])) {
            $warnings[] = 'Could not match every product code, quantity and rate. Check the quoted lines against the original before approval.';
        }
        return $warnings;
    }

    public static function upload(array $file, bool $collection = false): array
    {
        $path = $file['tmp_name'] ?? '';
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK ||
            !is_uploaded_file($path) || filesize($path) > 2097152) {
            throw new AppError('Choose a PDF, JPEG, PNG or WebP file up to 2 MiB.');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (!in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true)
            || ($mime !== 'application/pdf' && !@getimagesize($path))) {
            throw new AppError('Unsupported document. Use a PDF, JPEG, PNG or WebP file.');
        }

        if ($mime !== 'application/pdf') {
            [$width, $height] = getimagesize($path);
            if ($width * $height > 24000000) {
                throw new AppError('Choose an image up to 24 megapixels.');
            }
        }
        $result = self::read($path, $mime, $collection);
        if (!empty($result['wrong_type'])) {
            throw new AppError('This looks like a tax invoice. Upload the customer purchase order here.');
        }
        return [mb_substr(basename($file['name']), 0, 200), $mime, file_get_contents($path),
            json_encode($result, JSON_THROW_ON_ERROR)];
    }

    private static function read(string $path, string $mime, bool $collection): array
    {
        $fallback = ['warnings'=>['Automatic reading unavailable. Open the original and enter the verified details manually.']];
        if (!function_exists('proc_open')) {
            return $fallback;
        }
        $python = Config::get('po_python', PHP_OS_FAMILY === 'Windows' ? 'python.exe' : 'python3');
        // Keep request headers, database credentials and other app secrets out of the reader.
        $env = ['PYTHONDONTWRITEBYTECODE'=>'1', 'PYTHONUTF8'=>'1'];
        foreach (['PATH','SystemRoot','WINDIR','HOME','USERPROFILE','APPDATA','LOCALAPPDATA',
                  'TEMP','TMP','TMPDIR','LANG','LC_ALL','TESSDATA_PREFIX'] as $key) {
            $value = getenv($key, true);
            if ($value !== false) {
                $env[$key] = $value;
            }
        }
        if ($lib = Config::get('po_python_path')) {
            $env['PYTHONPATH'] = $lib;
        }
        $out = tmpfile();
        if (!$out) {
            return $fallback;
        }
        // No shell, user-supplied filename or customer data on the command line.
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = @proc_open([$python, HPOS_ROOT . '/tools/read_po.py', $path, $mime, $collection ? 'collection' : 'po'],
            [0=>['file',$null,'r'], 1=>$out, 2=>['file',$null,'a']], $pipes, HPOS_ROOT, $env);
        if (!is_resource($process)) {
            return $fallback;
        }
        $deadline = microtime(true) + 22;
        while (proc_get_status($process)['running']) {
            if (microtime(true) >= $deadline) {
                proc_terminate($process);
                proc_close($process);
                return $fallback;
            }
            usleep(50000);
        }
        proc_close($process);
        rewind($out);
        $result = json_decode(stream_get_contents($out, 1000000), true);
        return is_array($result) ? $result : $fallback;
    }
}
