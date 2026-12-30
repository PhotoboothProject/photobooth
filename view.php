<?php

use Photobooth\Enum\FolderEnum;
use Photobooth\Service\ApplicationService;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\PathUtility;

require_once __DIR__ . '/lib/boot.php';

$imageParam = $_GET['image'] ?? '';
$image = basename((string) $imageParam);
$isPreview = $image === '' && (($_GET['preview'] ?? '') === '1');

if ($isPreview) {
    $isVideo = false;
    $hexColorPattern = '/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/';
    $previewPrimary = (string) ($config['colors']['primary'] ?? '#222222');
    if (!preg_match($hexColorPattern, $previewPrimary)) {
        $previewPrimary = '#222222';
    }
    $previewBg = (string) ($config['colors']['primary_light'] ?? '#f4f4f4');
    if (!preg_match($hexColorPattern, $previewBg)) {
        $previewBg = '#f4f4f4';
    }
    $demoSvg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1200 800" width="1200" height="800">'
        . '<defs><linearGradient id="sky" x1="0" y1="0" x2="0" y2="1">'
        . '<stop offset="0%" stop-color="' . $previewBg . '"/>'
        . '<stop offset="100%" stop-color="#ffffff"/>'
        . '</linearGradient></defs>'
        . '<rect width="1200" height="800" fill="url(#sky)"/>'
        . '<circle cx="880" cy="240" r="85" fill="' . $previewPrimary . '" fill-opacity="0.22"/>'
        . '<path d="M0 610 L320 350 L570 540 L820 310 L1200 620 L1200 800 L0 800 Z" fill="' . $previewPrimary . '" fill-opacity="0.25"/>'
        . '<path d="M0 680 L260 470 L520 650 L900 410 L1200 660 L1200 800 L0 800 Z" fill="' . $previewPrimary . '" fill-opacity="0.45"/>'
        . '<rect x="415" y="672" width="370" height="72" rx="36" fill="#1f1f1f" fill-opacity="0.62"/>'
        . '<text x="600" y="722" text-anchor="middle" font-family="sans-serif" font-size="40" font-weight="600" fill="#ffffff">Demo Preview</text>'
        . '</svg>';
    $imageUrl = 'data:image/svg+xml;charset=UTF-8,' . rawurlencode($demoSvg);
} else {
    if ($image === '') {
        http_response_code(400);
        echo 'No image specified.';
        exit();
    }

    $imagePath = FolderEnum::IMAGES->absolute() . DIRECTORY_SEPARATOR . $image;
    if (!is_file($imagePath)) {
        http_response_code(404);
        echo 'Image not found.';
        exit();
    }

    $extension = strtolower(pathinfo($imagePath, PATHINFO_EXTENSION));
    $isVideo = in_array($extension, ['mp4', 'mov', 'webm'], true);
    $mime = match ($extension) {
        'png' => 'image/png',
        'gif' => 'image/gif',
        default => 'image/jpeg',
    };
    $imageUrl = PathUtility::getPublicPath('api/download.php?image=' . rawurlencode($image) . '&inline=1');
    $downloadUrl = PathUtility::getPublicPath('api/download.php?image=' . rawurlencode($image));
}
$languageService = LanguageService::getInstance();
$appTitle = ApplicationService::getInstance()->getTitle();
$startScreenTitle = trim((string) ($config['start_screen']['title'] ?? ''));
$startScreenSubtitle = trim((string) ($config['start_screen']['subtitle'] ?? ''));
$viewerFallbackLines = array_values(array_filter(
    [$startScreenTitle, $startScreenSubtitle],
    static fn (string $line): bool => $line !== ''
));
if ($viewerFallbackLines === []) {
    $viewerFallbackLines = [$appTitle];
}
$pageTitle = $appTitle . ' - ' . $languageService->translate('viewer_photo_title');
$downloadLabel = $languageService->translate('download');
$eventTitleLines = $config['event']['enabled']
    ? array_values(array_filter([
        $config['event']['textLeft'] ?? '',
        $config['event']['textRight'] ?? '',
    ], static fn ($line) => $line !== ''))
    : $viewerFallbackLines;

if ($eventTitleLines === []) {
    $eventTitleLines = $viewerFallbackLines;
}

// Public event hosts may expose this viewer and api/download.php, but still 404
// the usual Photobooth assets under /resources, /node_modules, /private and
// api/settings.php. Keep this page self-contained unless those asset paths are
// available again. As a consequence, shared JS/CSS, Font Awesome icons and the
// actual configured custom font files are not used here.
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars($config['ui']['language'] ?? 'en') ?>">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="<?= htmlspecialchars($config['colors']['status_bar'] ?? '#000000') ?>">
    <title><?= htmlspecialchars(html_entity_decode((string) $pageTitle, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></title>
    <link rel="icon" href='data:image/svg+xml,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" rx="16" fill="%23<?= ltrim(htmlspecialchars($config['colors']['primary'] ?? '222222'), '#') ?>"/><circle cx="32" cy="32" r="14" fill="white"/><circle cx="32" cy="32" r="6" fill="%23<?= ltrim(htmlspecialchars($config['colors']['secondary'] ?? '555555'), '#') ?>"/></svg>'>
    <style>
        :root {
            --viewer-bg: <?= htmlspecialchars($config['colors']['primary_light'] ?? '#f4f4f4') ?>;
            --viewer-surface: #ffffff;
            --viewer-primary: <?= htmlspecialchars($config['colors']['primary'] ?? '#222222') ?>;
            --viewer-secondary: #6f675f;
            --viewer-font: #1f1f1f;
            --viewer-border: color-mix(in srgb, var(--viewer-primary), white 82%);
            --viewer-button: <?= htmlspecialchars($config['colors']['primary'] ?? '#222222') ?>;
            --viewer-button-text: #ffffff;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            min-height: 100vh;
            font-family: Inter, "Avenir Next", "Segoe UI", sans-serif;
            color: var(--viewer-font);
            background: var(--viewer-bg);
            display: grid;
            place-items: center;
            padding: 16px;
        }

        .viewer {
            width: min(920px, 100%);
            background: transparent;
        }

        .viewer__inner {
            background: var(--viewer-surface);
            border-radius: 20px;
            padding: 20px;
            display: flex;
            flex-direction: column;
            gap: 18px;
            border: 1px solid var(--viewer-border);
            box-shadow: 0 18px 40px color-mix(in srgb, var(--viewer-primary), transparent 88%);
        }

        .viewer__title {
            text-align: center;
            display: flex;
            flex-direction: column;
            gap: 4px;
            color: var(--viewer-primary);
            font-family: "Baskerville", "Times New Roman", "Georgia", serif;
            font-style: italic;
            font-weight: 600;
            font-size: clamp(28px, 4.8vw, 40px);
            line-height: 1.05;
            letter-spacing: 0;
        }

        .viewer__accent {
            height: 4px;
            border-radius: 999px;
            background: linear-gradient(90deg, var(--viewer-primary), color-mix(in srgb, var(--viewer-primary), white 28%));
        }

        .viewer__media {
            min-height: min(40vh, 320px);
            max-height: 70vh;
            border-radius: 16px;
            overflow: hidden;
            background: color-mix(in srgb, var(--viewer-bg), white 45%);
            border: 1px solid var(--viewer-border);
            display: grid;
            place-items: center;
            padding: 12px;
        }

        .viewer__media img,
        .viewer__media video {
            display: block;
            max-width: 100%;
            max-height: min(60vh, 720px);
            width: auto;
            height: auto;
            object-fit: contain;
            border-radius: 10px;
        }

        .viewer__actions {
            display: flex;
            justify-content: center;
        }

        .viewer__download {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 52px;
            padding: 0 22px;
            border: 0;
            border-radius: 999px;
            font: inherit;
            text-decoration: none;
            font-weight: 700;
            color: var(--viewer-button-text);
            background: var(--viewer-button);
            box-shadow: 0 10px 24px color-mix(in srgb, var(--viewer-primary), transparent 82%);
        }

        .viewer__download:disabled {
            opacity: 0.55;
            cursor: not-allowed;
            box-shadow: none;
        }

        @media (max-width: 540px) {
            .viewer__inner {
                padding: 14px;
            }

            .viewer__media img,
            .viewer__media video {
                max-height: 52vh;
            }
        }
    </style>
</head>
<body>
    <main class="viewer">
        <div class="viewer__inner">
            <header class="viewer__title">
                <?php foreach ($eventTitleLines as $line): ?>
                    <span><?= htmlspecialchars(html_entity_decode((string) $line, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
                <?php endforeach; ?>
            </header>
            <div class="viewer__accent"></div>

            <div class="viewer__media" aria-label="Captured media preview">
                <?php if ($isVideo): ?>
                    <video src="<?= htmlspecialchars($imageUrl) ?>" controls playsinline controlsList="nodownload">
                        <?= htmlspecialchars($languageService->translate('viewer_video_fallback')) ?>
                    </video>
                <?php else: ?>
                    <img id="viewer-image" src="<?= htmlspecialchars($imageUrl) ?>" alt="<?= $isPreview ? 'Demo preview' : 'Captured photo' ?>">
                <?php endif; ?>
            </div>

            <div class="viewer__actions">
                <?php if ($isPreview): ?>
                    <button type="button" class="viewer__download" disabled>
                        <?= htmlspecialchars($downloadLabel) ?>
                    </button>
                <?php else: ?>
                    <a class="viewer__download" href="<?= htmlspecialchars($downloadUrl) ?>" download="download">
                        <?= htmlspecialchars($downloadLabel) ?>
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </main>
</body>
</html>
