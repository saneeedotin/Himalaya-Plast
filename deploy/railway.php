<?php
declare(strict_types=1);

foreach (['HPOS_DB_HOST', 'HPOS_DB_PASS', 'HPOS_PUSH_PEM', 'HPOS_PUSH_PUBLIC'] as $name) {
    if (!getenv($name)) {
        throw new RuntimeException("Missing service variable $name");
    }
}
return [
    'db' => [
        'host' => getenv('HPOS_DB_HOST'), 'name' => getenv('HPOS_DB_NAME') ?: 'hpos', 'user' => 'hpos_app',
        'pass' => getenv('HPOS_DB_PASS'), 'timezone' => '+05:30',
    ],
    'push' => [
        'public' => getenv('HPOS_PUSH_PUBLIC'),
        'private_pem' => base64_decode(getenv('HPOS_PUSH_PEM'), true),
        'subject' => 'https://hpos.up.railway.app',
    ],
    'po_python' => '/opt/reader/bin/python',
    'debug' => false,
    'setup_enabled' => false,
];
