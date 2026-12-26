<?php

require_once '../lib/boot.php';

use Photobooth\Service\ApplicationService;
use Photobooth\Service\AssetService;
use Photobooth\Service\ProcessService;
use Photobooth\Utility\LoginMenuUtility;
use Photobooth\Utility\PathUtility;

$assetService = AssetService::getInstance();
$pageTitle = 'Gallery - ' . ApplicationService::getInstance()->getTitle();
$photoswipe = true;
$randomImage = false;
$remoteBuzzer = true;
$standaloneReturnUrl = LoginMenuUtility::isMenuSessionActive($_SESSION) ? PathUtility::getPublicPath('login') : null;

include PathUtility::getAbsolutePath('template/components/main.head.php');
?>
<body>
    <?php include PathUtility::getAbsolutePath('template/components/gallery.php'); ?>

    <script>
        onStandaloneGalleryView = true;
        standaloneReturnUrl = <?= json_encode($standaloneReturnUrl) ?>;
    </script>

<?php
$aiGalleryModalEnabled = !empty($config['gallery']['enabled']) && !empty($config['ai']['enabled']) && !empty($config['ai']['gallery_button']);
if ($aiGalleryModalEnabled) {
    include PathUtility::getAbsolutePath('template/components/ai.modal.php');
}
?>

    <?php include PathUtility::getAbsolutePath('template/components/main.footer.php'); ?>

    <script src="<?=$assetService->getUrl('resources/js/preview.js')?>"></script>
    <script src="<?=$assetService->getUrl('resources/js/virtualKeyboard.js')?>"></script>
    <script src="<?=$assetService->getUrl('resources/js/screensaver.js')?>"></script>
    <script src="<?=$assetService->getUrl('resources/js/core.js')?>"></script>
    <script src="<?=$assetService->getUrl('resources/js/gallery.js')?>"></script>
<?php if ($aiGalleryModalEnabled): ?>
    <script src="<?=$assetService->getUrl('resources/js/ai-themes.js')?>"></script>
<?php endif; ?>
    <?php if ($config['gallery']['db_check_enabled']): ?>
    <script src="<?=$assetService->getUrl('resources/js/gallery-updatecheck.js')?>"></script>
    <?php endif; ?>

    <?php ProcessService::getInstance()->boot(); ?>
</body>
</html>
