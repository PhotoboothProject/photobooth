<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once __DIR__ . '/../vendor/autoload.php';

use Photobooth\Ai\AiJobStore;
use Photobooth\Ai\AiRuntime;
use Photobooth\Service\ConfigurationService;

$arg = (string) ($argv[1] ?? '');
if ($arg === '--auto-theme') {
    $res = AiRuntime::autoThemeService()->regenerate(ConfigurationService::getInstance()->getConfiguration());
    exit(!empty($res['ok']) ? 0 : 2);
}

if (!AiJobStore::isValidId($arg)) {
    fwrite(STDERR, "Invalid job id\n");
    exit(1);
}

$state = AiRuntime::service([], false)->process($arg);
exit($state !== null && in_array($state['status'] ?? '', ['completed', 'fallback'], true) ? 0 : 2);

