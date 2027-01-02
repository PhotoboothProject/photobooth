<?php

use Photobooth\Utility\AdminInput;
use Photobooth\Utility\AdminPanelViewHelper;
use Photobooth\Utility\PathUtility;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\LanguageService;

$languageService = LanguageService::getInstance();
$customFields = AdminPanelViewHelper::normalizeCustomFields($config['adminpanel']['custom_fields'] ?? []);
$isCustomView = ($config['adminpanel']['view'] ?? 'basic') === 'custom';
$customViewHasFilter = $isCustomView && $customFields !== [];
$customViewAddLabel = $languageService->translate('adminpanel_custom_view_add');
$customViewRemoveLabel = $languageService->translate('adminpanel_custom_view_remove');
$customViewShowAllLabel = $languageService->translate('adminpanel_custom_view_show_all');
$customViewShowSelectedLabel = $languageService->translate('adminpanel_custom_view_show_selected');
$customViewCountLabel = $languageService->translate('adminpanel_custom_view_count');
$customViewCountEmptyLabel = $languageService->translate('adminpanel_custom_view_count_empty');
?>
<form class="w-full h-full flex flex-col" autocomplete="off"
      data-loading="<?=htmlspecialchars($languageService->translate('configuration_loading'))?>"
      data-saving="<?=htmlspecialchars($languageService->translate('saving'))?>"
      data-save-error="<?=htmlspecialchars($languageService->translate('saveerror'))?>"
      data-custom-view-add="<?=htmlspecialchars($customViewAddLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')?>"
      data-custom-view-remove="<?=htmlspecialchars($customViewRemoveLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')?>"
      data-custom-view-show-all="<?=htmlspecialchars($customViewShowAllLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')?>"
      data-custom-view-show-selected="<?=htmlspecialchars($customViewShowSelectedLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')?>"
      data-custom-view-count="<?=htmlspecialchars($customViewCountLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')?>"
      data-custom-view-count-empty="<?=htmlspecialchars($customViewCountEmptyLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')?>">
    <input type="hidden" name="configuration_revision" value="<?=htmlspecialchars(ConfigurationService::getInstance()->getConfigurationRevision())?>">
    <input type="hidden" name="theme_caption_settings" value="">
    <div id="admin-custom-fields-inputs" class="hidden" aria-hidden="true">
        <input type="hidden" id="admin-custom-fields-present" name="adminpanel[custom_fields_present]" value="1">
        <?php foreach ($customFields as $customFieldId): ?>
            <input type="hidden" name="adminpanel[custom_fields][]" value="<?=htmlspecialchars($customFieldId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')?>">
        <?php endforeach; ?>
    </div>
    <div class="adminContent w-full flex flex-1 flex-col py-5 overflow-x-hidden overflow-y-auto">
        <?php include PathUtility::getAbsolutePath('admin/components/_getSettings.php'); ?>
    </div>

    <div class="pt-5 pb-5 mx-4 lg:mx-8 flex flex-wrap items-center justify-end gap-3">
        <div id="custom-view-toolbar" class="flex flex-wrap items-center gap-3 mr-auto<?=($isCustomView || $customFields !== []) ? '' : ' hidden'?>">
            <span id="custom-view-count" class="text-sm text-gray-700" role="status" aria-live="polite">
                <?=htmlspecialchars(
                    $customFields === []
                        ? $customViewCountEmptyLabel
                        : str_replace('%d', (string) count($customFields), $customViewCountLabel),
                    ENT_QUOTES | ENT_SUBSTITUTE,
                    'UTF-8'
                )?>
            </span>
            <button type="button" id="custom-view-toggle-btn" class="<?=ADMIN_SECONDARY_BUTTON_CLASSES?><?=$customViewHasFilter ? '' : ' hidden'?>" aria-pressed="false">
                <?=htmlspecialchars($customViewShowAllLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')?>
            </button>
        </div>
        <button type="button" id="discard-admin-btn" class="<?=ADMIN_SECONDARY_BUTTON_CLASSES?>">
            <?=htmlspecialchars($languageService->translate('configuration_discard_changes'))?>
        </button>
        <div class="w-44">
            <?php echo AdminInput::renderCta('save', 'save-admin-btn'); ?>
        </div>
    </div>
</form>
