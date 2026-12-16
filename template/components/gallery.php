<?php

use Photobooth\Service\LanguageService;
use Photobooth\Utility\ComponentUtility;
use Photobooth\Utility\PathUtility;

$languageService = LanguageService::getInstance();
$standaloneReturnUrl = $standaloneReturnUrl ?? null;

?>
<div id="gallery" class="gallery rotarygroup">
    <div class="gallery-header">
        <div class="gallery-title"><h1><?= $languageService->translate('gallery') ?></h1></div>
        <div class="gallery-actions">
            <?php if ($standaloneReturnUrl !== null): ?>
                <?= ComponentUtility::renderButtonLink('back', 'fa fa-chevron-left', $standaloneReturnUrl) ?>
            <?php else: ?>
                <?= ComponentUtility::renderButton('close', $config['icons']['close'], 'gallery__close') ?>
                <?= ComponentUtility::renderButton('reload', $config['icons']['refresh'], 'gallery__refresh', true, ['class' => 'hidden']) ?>
            <?php endif; ?>
            <?php if ($config['print']['from_gallery'] && $config['print']['limit'] > 0): ?>
                <span id="gallery-print-count" role="status">
                    <?= htmlspecialchars($languageService->translate('printed')) ?> <span class="gallery-print-count-value">…</span>
                </span>
            <?php endif; ?>
        </div>
    </div>
    <div class="gallery-body">
        <?php include PathUtility::getAbsolutePath('template/components/gallery.images.php'); ?>
    </div>
</div>
