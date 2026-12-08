<?php
declare(strict_types=1);

/** Check that every page template has its own Help text and both layouts render it. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\View;

$root = HPOS_ROOT . '/app/Views';
$help = require HPOS_ROOT . '/app/page_help.php';
$views = [];
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    $name = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
    if ($file->getExtension() === 'php' && !str_starts_with($name, 'layouts/')) {
        $views[] = substr($name, 0, -4);
    }
}

$missing = array_diff($views, array_keys(array_filter($help, static fn (string $text): bool => trim($text) !== '')));
$unused = array_diff(array_keys($help), $views);
if ($missing || $unused) {
    foreach ($missing as $name) {
        fwrite(STDERR, "Missing Help text for $name\n");
    }
    foreach ($unused as $name) {
        fwrite(STDERR, "Unused Help text for $name\n");
    }
    exit(1);
}

foreach (['app', 'bare'] as $layout) {
    ob_start();
    View::render('errors/generic', ['title' => 'Test page'], $layout);
    $html = (string) ob_get_clean();
    if (substr_count($html, '<summary class="btn">Help</summary>') !== 1
        || !str_contains($html, e($help['errors/generic']))) {
        fwrite(STDERR, "Help failed to render in the $layout layout\n");
        exit(1);
    }
}

printf("%d pages and both layouts passed, 0 failed\n", count($views));
