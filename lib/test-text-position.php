<?php

use Photobooth\Collage;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\PathUtility;

const TEST_TEXT_NUMBER_LIMITS = [
    'locationx' => [-65535, 65535],
    'locationy' => [-65535, 65535],
    'font_size' => [1, 4096],
    'linespace' => [0, 65535],
    'rotation' => [-359, 359],
];

const TEST_PICTURE_FRAME_SIDES = ['left', 'right', 'top', 'bottom'];
const TEST_PICTURE_FRAME_MAX = 40;

function encodeTestPreviewImage(GdImage $image, ?int $jpegQuality = null): string
{
    ob_start();
    try {
        $encoded = $jpegQuality === null ? imagepng($image) : imagejpeg($image, null, $jpegQuality);
        $bytes = ob_get_contents();
        if (!$encoded || $bytes === false || $bytes === '') {
            throw new RuntimeException('Failed to encode test preview image.');
        }
        $format = $jpegQuality === null ? 'png' : 'jpeg';
        return 'data:image/' . $format . ';base64,' . base64_encode($bytes);
    } finally {
        ob_end_clean();
    }
}

function readTestConfigurationRevision(): string
{
    return is_string($_POST['configuration_revision'] ?? null) ? $_POST['configuration_revision'] : '';
}

function readTestTextSettings(string $target): ?array
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        return null;
    }

    checkCsrfOrFail(['csrf' => is_string($_POST['csrf'] ?? null) ? $_POST['csrf'] : '']);
    $action = $_POST['position_action'] ?? null;
    if ($action === 'save' && !ConfigurationService::getInstance()->isCurrentRevision(readTestConfigurationRevision())) {
        http_response_code(409);
        throw new RuntimeException(LanguageService::getInstance()->translate('configurationChangedReload'));
    }
    if (($_POST['target'] ?? null) !== $target || !in_array($action, ['preview', 'save'], true)) {
        http_response_code(400);
        throw new RuntimeException(LanguageService::getInstance()->translate('testTextPositionInvalid'));
    }

    $text = [];
    foreach (TEST_TEXT_NUMBER_LIMITS as $key => [$min, $max]) {
        $value = filter_var($_POST[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        if ($value === false) {
            http_response_code(400);
            throw new RuntimeException(LanguageService::getInstance()->translate('testTextPositionInvalid'));
        }
        $text[$key] = $value;
    }
    foreach (['line1', 'line2', 'line3'] as $key) {
        $line = $_POST[$key] ?? null;
        if (!is_string($line) || !mb_check_encoding($line, 'UTF-8') || mb_strlen($line, 'UTF-8') > 500
            || strpbrk($line, "\r\n\0") !== false
        ) {
            http_response_code(400);
            throw new RuntimeException(LanguageService::getInstance()->translate('testTextInvalid'));
        }
        $text[$key] = $line;
    }

    return $text;
}

function readTestPictureFrameSettings(array $picture): array
{
    $input = $_POST['picture'] ?? null;
    if ($input === null) {
        return [];
    }
    $frame = [];
    if (!is_array($input)) {
        http_response_code(400);
        throw new RuntimeException(LanguageService::getInstance()->translate('testPictureFrameInvalid'));
    }
    if (array_key_exists('extend_by_frame', $input)) {
        if (!in_array($input['extend_by_frame'], ['true', 'false'], true)) {
            http_response_code(400);
            throw new RuntimeException(LanguageService::getInstance()->translate('testPictureFrameInvalid'));
        }
        $frame['extend_by_frame'] = $input['extend_by_frame'] === 'true';
    }
    foreach (TEST_PICTURE_FRAME_SIDES as $side) {
        $key = 'frame_' . $side . '_percentage';
        $max = max(TEST_PICTURE_FRAME_MAX, $picture[$key]);
        $value = filter_var($input[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => $max]]);
        if ($value === false) {
            http_response_code(400);
            throw new RuntimeException(LanguageService::getInstance()->translate('testPictureFrameInvalid'));
        }
        $frame[$key] = $value;
    }

    if ($frame['frame_left_percentage'] + $frame['frame_right_percentage'] >= 100
        || $frame['frame_top_percentage'] + $frame['frame_bottom_percentage'] >= 100
    ) {
        http_response_code(400);
        throw new RuntimeException(LanguageService::getInstance()->translate('testPictureFrameInvalid'));
    }
    return $frame;
}

function saveTestTextSettings(array $text, string $page, ?string $layoutKey = null, array $frame = []): bool
{
    $configurationService = ConfigurationService::getInstance();
    $config = $configurationService->getProcessedConfiguration();
    if ($layoutKey === null) {
        $config['textonpicture'] = array_replace($config['textonpicture'], $text);
        $config['picture'] = array_replace($config['picture'], $frame);
    } else {
        if (Collage::getTextPositionKey($config['collage']['layout'], $config['collage']['orientation']) !== $layoutKey) {
            throw new RuntimeException(LanguageService::getInstance()->translate('testTextPositionInvalid'));
        }
        $config['textoncollage']['layout_text_positions'][$layoutKey] = $text;
    }

    if (!$configurationService->update($config, readTestConfigurationRevision())) {
        http_response_code(409);
        return false;
    }

    $_SESSION['testTextPositionSaved'] = $page;
    header('Location: ' . PathUtility::getPublicPath('test/' . $page . '.php'), true, 303);
    return true;
}

function readTestTextCenter(): string
{
    $center = $_POST['center_text'] ?? '';
    return ($_POST['position_action'] ?? '') === 'preview' && in_array($center, ['x', 'y', 'xy', 'top', 'bottom'], true) ? $center : '';
}
