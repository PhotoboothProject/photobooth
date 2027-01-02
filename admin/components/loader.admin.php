<?php

use Photobooth\Service\LanguageService;

$loadingConfig = $showConfigLoader ?? false;
?>
<div class="pageLoader w-full h-full fixed top-0 left-0 z-50 hidden place-items-center [&.isActive]:grid [&[data-loading-config]]:grid"<?= $loadingConfig ? ' data-loading-config' : '' ?>>
    <div class="w-full h-full left-0 top-0 z-10 absolute bg-black/60"></div>
    <div class="min-w-[115px] px-4 py-6 rounded-md bg-white shadow-md flex flex-col items-center justify-center relative z-20 text-center">
        <?= getLoader('sm') ?>
        <span data-loader-label class="text-xs text-brand-1 mt-4 font-bold" role="status"><?= htmlspecialchars(LanguageService::getInstance()->translate($loadingConfig ? 'configuration_loading' : 'loading')) ?></span>
    </div>
</div>
