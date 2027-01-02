<?php

declare(strict_types=1);

/**
 * CLI wrapper invoked by the SumUp payment scripts after a verified payment.
 * Delegates printing to api/print.php using the booted CLI session CSRF token.
 */
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "ERROR: CLI only.\n");
    exit(1);
}

$filename = (string)($argv[1] ?? '');
if ($filename === '' || $filename !== basename($filename) || str_contains($filename, '..') || preg_match('/^[A-Za-z0-9._-]+$/', $filename) !== 1) {
    fwrite(STDERR, "ERROR: Invalid filename.\n");
    exit(1);
}

$copies = max(1, min(100, (int)($argv[2] ?? 1)));

chdir(__DIR__);
require_once dirname(__DIR__) . '/lib/boot.php';

$_GET['filename'] = $filename;
$_GET['copies'] = $copies;
$_GET['csrf'] = (string)($_SESSION['csrf'] ?? '');

require __DIR__ . '/print.php';
