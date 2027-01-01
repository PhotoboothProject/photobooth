<?php

declare(strict_types=1);

/**
 * CLI wrapper invoked by the SumUp payment scripts after a verified payment.
 * Delegates printing to api/print.php using a per-process random CSRF token.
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

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$token = bin2hex(random_bytes(16));
$_SESSION['csrf'] = $token;
$_GET['filename'] = $filename;
$_GET['copies'] = $copies;
$_GET['csrf'] = $token;

require __DIR__ . '/print.php';
