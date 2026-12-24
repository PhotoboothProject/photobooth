<?php

declare(strict_types=1);

require_once __DIR__ . '/common.inc.php';

use Photobooth\Ai\AiQueueService;
use Photobooth\Ai\AiRuntime;

$input = aiReadPost();

$themeId = (string) ($input['themeId'] ?? '');
$sourceFile = (string) ($input['sourceFile'] ?? '');
if ($themeId === '' || $sourceFile === '') {
    aiRespond(400, ['ok' => false, 'errorCode' => 'MISSING_PARAMS']);
}

$sourceStyle = (string) ($input['sourceStyle'] ?? 'photo');
if (!in_array($sourceStyle, ['photo', 'collage'], true)) {
    aiRespond(400, ['ok' => false, 'errorCode' => 'INVALID_STYLE']);
}
$enablePicture = !array_key_exists('enable_picture', $config['ai'] ?? []) || !empty($config['ai']['enable_picture']);
$enableCollage = !empty($config['ai']['enable_collage']);
if ($sourceStyle === 'collage' ? !$enableCollage : !$enablePicture) {
    aiRespond(403, ['ok' => false, 'errorCode' => 'STYLE_DISABLED']);
}

$collageLayout = $sourceStyle === 'collage' ? ($input['collageLayout'] ?? null) : null;
if ($collageLayout !== null) {
    $collage = $config['collage'];
    $allowedLayouts = !empty($collage['allow_selection']) ? $collage['layouts_enabled'] : [];
    $allowedLayouts[] = $collage['layout'];
    if (!is_string($collageLayout) || !in_array($collageLayout, $allowedLayouts, true)) {
        aiRespond(422, ['ok' => false, 'errorCode' => 'INVALID_LAYOUT']);
    }
}

/** @var array<string, mixed> $config */
$activeFilter = is_array($config['ai']['active_themes'] ?? null)
    ? array_values(array_filter(array_map('strval', $config['ai']['active_themes']), static fn (string $v): bool => $v !== ''))
    : [];
if ($activeFilter !== [] && !in_array($themeId, $activeFilter, true)) {
    aiRespond(404, ['ok' => false, 'errorCode' => 'THEME_NOT_FOUND']);
}

$state = AiRuntime::service(aiSettings())->enqueue(
    aiOwner(),
    $themeId,
    $sourceFile,
    (string) ($input['clientRequestId'] ?? ''),
    !empty($config['ai']['apply_frame_to_result']),
    $sourceStyle,
    $collageLayout,
);

$failed = ($state['status'] ?? '') === 'failed';
aiRespond($failed ? 422 : 200, ['ok' => !$failed, 'job' => AiQueueService::publicState($state) + ['errorCode' => $state['errorCode'] ?? null]]);
