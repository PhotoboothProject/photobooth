<?php

require_once 'lib/boot.php';

use Photobooth\Service\ApplicationService;
use Photobooth\Service\AssetService;
use Photobooth\Service\ProcessService;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\ThemeUtility;

$assetService = AssetService::getInstance();
$noCacheFlag = !empty($_GET['refresh']);

if (!isset($_SESSION['asset_extra_version'])) {
    $_SESSION['asset_extra_version'] = '';
}

if ($noCacheFlag) {
    $_SESSION['asset_extra_version'] = (string) time();
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}

$assetService->setExtraVersion($_SESSION['asset_extra_version'] ?: null);

if (!$config['ui']['skip_welcome']) {
    if (!is_file(PathUtility::getAbsolutePath('welcome/.skip_welcome'))) {
        header('location: ' . PathUtility::getPublicPath('welcome'));
        exit();
    }
}

if ($config['chromaCapture']['enabled']) {
    header('location: ' . PathUtility::getPublicPath('chroma'));
    exit();
}

// Login / Authentication check
if (
    !$config['login']['enabled'] ||
    in_array($_SERVER['REMOTE_ADDR'] ?? '', $config['protect']['ip_whitelist'] ?? [], true) ||
    (!$config['protect']['localhost_index'] && (isset($_SERVER['SERVER_ADDR']) && $_SERVER['REMOTE_ADDR'] === $_SERVER['SERVER_ADDR'])) ||
    ((isset($_SESSION['auth']) && $_SESSION['auth'] === true) || !$config['protect']['index'])
) {
    $pageTitle = ApplicationService::getInstance()->getTitle();
    $photoswipe = true;
    $randomImage = false;
    $remoteBuzzer = true;
} else {
    header('location: ' . $config['protect']['index_redirect']);
    exit();
}

$useGalleryStatusBar = true;
include PathUtility::getAbsolutePath('template/components/main.head.php');
?>

<body id="<?= ThemeUtility::getEventId($config) ?>" class="gallery-mode--overlay ">
<?php include PathUtility::getAbsolutePath('template/components/video.background.php'); ?>
<?php include PathUtility::getAbsolutePath('template/components/preview.php'); ?>

<?php if ($config['video']['enabled'] && $config['video']['animation']): ?>
    <div id="videoAnimation">
        <ul class="left">
            <?php for ($i = 1; $i <= 50; $i++) {
                print '<li class="reel-item"></li>';
            } ?>
        </ul>
        <ul class="right">
            <?php for ($i = 1; $i <= 50; $i++) {
                print '<li class="reel-item"></li>';
            } ?>
        </ul>
    </div>
<?php endif; ?>
<?php
$privateStageStart = PathUtility::getAbsolutePath('private/components/stage.start.php');
$stageStart = PathUtility::getAbsolutePath('template/components/stage.start.php');

include file_exists($privateStageStart) ? $privateStageStart : $stageStart;
if (!$config['ui']['selfie_mode']) {
    include PathUtility::getAbsolutePath('template/components/stage.loader.php');
    include PathUtility::getAbsolutePath('template/components/stage.results.php');
}

if ($config['gallery']['enabled']) {
    include PathUtility::getAbsolutePath('template/components/gallery.php');
}

if ($config['filters']['enabled'] && !$config['ui']['selfie_mode']) {
    include PathUtility::getAbsolutePath('template/components/filter.php');
}

if (
    !empty($config['ai']['enabled'])
    && !$config['ui']['selfie_mode']
    && ((!array_key_exists('enable_picture', $config['ai']) || !empty($config['ai']['enable_picture'])) || !empty($config['ai']['enable_collage']))
) {
    $aiEsc = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $aiLang = \Photobooth\Service\LanguageService::getInstance();
    echo '<div id="aiThemeModal" class="modal ai-theme-modal is-hidden rotarygroup" data-ai-theme-picker role="dialog" aria-modal="true" aria-labelledby="aiThemeModalTitle">';
    echo '<div class="modal-inner ai-theme-modal__inner">';
    echo '<div class="modal-body ai-theme-modal__body">';
    echo '<h3 id="aiThemeModalTitle">' . $aiEsc($aiLang->translate('ai:open_picker')) . '</h3>';
    echo '<div class="ai-theme-grid" data-ai-sidenav-list></div>';
    echo '<p class="ai-theme-notice">' . $aiEsc($aiLang->translate('ai:privacy_notice')) . '</p>';
    echo '</div>';
    echo '<div class="modal-buttonbar">';
    echo '<button type="button" class="modal-button rotaryfocus" data-ai-nav-close>';
    echo '<span class="modal-button--icon"><i class="' . $aiEsc($config['icons']['close']) . '"></i></span>';
    echo '<span class="modal-button--label">' . $aiEsc($aiLang->translate('close')) . '</span>';
    echo '</button>';
    echo '</div>';
    echo '</div>';
    echo '</div>';
}

include PathUtility::getAbsolutePath('template/components/main.footer.php');

if ($config['ui']['selfie_mode']) {
    echo '<script src="' . $assetService->getUrl('resources/js/selfie.js') . '"></script>';
}
?>

<script src="<?=$assetService->getUrl('resources/js/preview.js')?>"></script>
<script src="<?=$assetService->getUrl('resources/js/virtualKeyboard.js')?>"></script>
    <script src="<?=$assetService->getUrl('resources/js/screensaver.js')?>"></script>
    <script src="<?=$assetService->getUrl('resources/js/core.js')?>"></script>
<?php if (!empty($config['ai']['enabled'])): ?>
    <script src="<?=$assetService->getUrl('resources/js/ai-themes.js')?>"></script>
<?php endif; ?>

<?php include PathUtility::getAbsolutePath('template/components/start.adminshortcut.php'); ?>
<?php ProcessService::getInstance()->boot(); ?>

<?php if ($noCacheFlag): ?>
<script>
    (function () {
        try {
            const url = new URL(window.location.href);
            url.searchParams.delete('refresh');
            window.history.replaceState(null, '', url.toString());
        } catch (e) {
            // ignore
        }
    })();
</script>
<?php endif; ?>
</body>
</html>
