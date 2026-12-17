<?php

use Photobooth\Utility\AdminInput;
use Photobooth\Utility\PathUtility;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\LanguageService;

$languageService = LanguageService::getInstance();
?>
<form class="w-full h-full flex flex-col" autocomplete="off"
      data-loading="<?=htmlspecialchars($languageService->translate('configuration_loading'))?>"
      data-saving="<?=htmlspecialchars($languageService->translate('saving'))?>"
      data-save-error="<?=htmlspecialchars($languageService->translate('saveerror'))?>">
    <input type="hidden" name="configuration_revision" value="<?=htmlspecialchars(ConfigurationService::getInstance()->getConfigurationRevision())?>">
    <input type="hidden" name="theme_caption_settings" value="">
    <div class="adminContent w-full flex flex-1 flex-col py-5 overflow-x-hidden overflow-y-auto">
        <?php include PathUtility::getAbsolutePath('admin/components/_getSettings.php'); ?>
    </div>

    <div class="pt-5 pb-5 mx-4 lg:mx-8 flex flex-wrap items-center justify-end gap-3">
        <button type="button" id="discard-admin-btn" class="<?=ADMIN_SECONDARY_BUTTON_CLASSES?>">
            <?=htmlspecialchars($languageService->translate('configuration_discard_changes'))?>
        </button>
        <div class="w-44">
            <?php echo AdminInput::renderCta('save', 'save-admin-btn'); ?>
        </div>
    </div>
</form>
