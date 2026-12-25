<?php

declare(strict_types=1);

require_once __DIR__ . '/common.inc.php';

use Photobooth\Ai\AiRuntime;
use Photobooth\Ai\ThemeSorter;

aiRequireEnabled();

/** @var array<string, mixed> $config */
$activeFilter = ThemeSorter::normalizeActiveThemeIds(is_array($config['ai']['active_themes'] ?? null) ? $config['ai']['active_themes'] : []);
$sortMode = ThemeSorter::normalizeMode((string) ($config['ai']['sort_mode'] ?? ThemeSorter::MODE_MANUAL));

$filteredThemes = [];
foreach (AiRuntime::themeManager()->loadThemes(true) as $theme) {
    $id = (string) ($theme['id'] ?? '');
    if ($activeFilter !== [] && !in_array($id, $activeFilter, true)) {
        continue;
    }
    $filteredThemes[] = $theme;
}

$sortedThemes = ThemeSorter::sort($filteredThemes, $sortMode, AiRuntime::themeUsage(), $activeFilter);
$themes = array_map(static fn (array $theme): array => [
    'id' => (string) ($theme['id'] ?? ''),
    'name' => (string) ($theme['name'] ?? ''),
    'previewImage' => (string) ($theme['previewImage'] ?? ''),
], $sortedThemes);

$usage = AiRuntime::usage();
$maxJobs = (int) ($config['ai']['max_jobs_per_event'] ?? 0);

aiRespond(200, [
    'ok' => true,
    'sortMode' => $sortMode,
    'themes' => $themes,
    'usage' => [
        'eventCount' => $usage['eventCount'],
        'maxJobsPerEvent' => $maxJobs,
        'limitReached' => $maxJobs > 0 && $usage['eventCount'] !== null && $usage['eventCount'] >= $maxJobs,
    ],
]);
