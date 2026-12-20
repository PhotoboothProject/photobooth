<?php

use Photobooth\Ai\AiRuntime;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\ComponentUtility;
use Photobooth\Utility\PathUtility;

$languageService = LanguageService::getInstance();
$standaloneReturnUrl = $standaloneReturnUrl ?? null;
$showGalleryPrintCount = !empty($config['print']['from_gallery']) && (int) ($config['print']['limit'] ?? 0) > 0;
$aiMaxJobs = (int) ($config['ai']['max_jobs_per_event'] ?? 0);
$showGalleryAiCount = !empty($config['ai']['enabled']) && $aiMaxJobs > 0;
$aiEventCount = $showGalleryAiCount ? AiRuntime::usage()['eventCount'] : 0;
$aiLimitReached = $showGalleryAiCount && $aiEventCount >= $aiMaxJobs;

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
            <?php if ($showGalleryPrintCount || $showGalleryAiCount): ?>
                <div class="gallery-counters">
                    <?php if ($showGalleryPrintCount): ?>
                        <span id="gallery-print-count" role="status">
                            <?= htmlspecialchars($languageService->translate('printed')) ?> <span class="gallery-print-count-value">…</span>
                        </span>
                    <?php endif; ?>
                    <?php if ($showGalleryAiCount): ?>
                        <span id="gallery-ai-count" role="status" class="<?= $aiLimitReached ? 'error' : '' ?>">
                            KI: <span class="gallery-ai-count-value"><?= $aiEventCount ?> / <?= $aiMaxJobs ?></span>
                        </span>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <div class="gallery-body">
        <?php include PathUtility::getAbsolutePath('template/components/gallery.images.php'); ?>
    </div>
</div>
