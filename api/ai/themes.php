<?php

declare(strict_types=1);

require_once __DIR__ . '/common.inc.php';

use Photobooth\Ai\AiRuntime;

aiRequireEnabled();

/** @var array<string, mixed> $config */
$activeFilter = is_array($config['ai']['active_themes'] ?? null)
    ? array_values(array_filter(array_map('strval', $config['ai']['active_themes']), static fn (string $v): bool => $v !== ''))
    : [];

$themes = [];
foreach (AiRuntime::themeManager()->loadThemes(true) as $theme) {
    $id = (string) ($theme['id'] ?? '');
    if ($activeFilter !== [] && !in_array($id, $activeFilter, true)) {
        continue;
    }
    $themes[] = [
        'id' => $id,
        'name' => (string) ($theme['name'] ?? ''),
        'previewImage' => (string) ($theme['previewImage'] ?? ''),
    ];
}

$usage = AiRuntime::usage();
$maxJobs = (int) ($config['ai']['max_jobs_per_event'] ?? 0);

aiRespond(200, [
    'ok' => true,
    'themes' => $themes,
    'usage' => [
        'eventCount' => $usage['eventCount'],
        'maxJobsPerEvent' => $maxJobs,
        'limitReached' => $maxJobs > 0 && $usage['eventCount'] !== null && $usage['eventCount'] >= $maxJobs,
    ],
]);
