<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../vendor/autoload.php';

use Photobooth\Ai\AiJobStore;
use Photobooth\Ai\AiRuntime;

$jobId = (string) ($argv[1] ?? '');
if (!AiJobStore::isValidId($jobId)) {
    fwrite(STDERR, "Invalid job id\n");
    exit(1);
}

$state = AiRuntime::service([], false)->process($jobId);
exit($state !== null && in_array($state['status'] ?? '', ['completed', 'fallback'], true) ? 0 : 2);

