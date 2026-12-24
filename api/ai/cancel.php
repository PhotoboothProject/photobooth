<?php

declare(strict_types=1);

require_once __DIR__ . '/common.inc.php';

use Photobooth\Ai\AiQueueService;
use Photobooth\Ai\AiRuntime;

$input = aiReadPost();

$state = AiRuntime::service([], false)->cancel(aiOwner(), (string) ($input['jobId'] ?? ''));
if ($state === null) {
    aiRespond(404, ['ok' => false, 'errorCode' => 'JOB_NOT_FOUND']);
}

aiRespond(200, ['ok' => true, 'job' => AiQueueService::publicState($state)]);
