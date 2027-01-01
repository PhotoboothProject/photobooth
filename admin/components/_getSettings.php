<?php

use Photobooth\Service\LanguageService;
use Photobooth\Utility\AdminInput;
use Photobooth\Utility\AdminPanelViewHelper;

$languageService = LanguageService::getInstance();
$customFields = AdminPanelViewHelper::normalizeCustomFields($config['adminpanel']['custom_fields'] ?? []);
$customFieldsLookup = array_fill_keys($customFields, true);
$customViewAddLabel = $languageService->translate('adminpanel_custom_view_add');
$customViewRemoveLabel = $languageService->translate('adminpanel_custom_view_remove');
$experimentalEnabled = !empty($config['adminpanel']['experimental_settings']);

foreach ($configsetup as $section => $fields) {

    // hidden
    $hiddenSection = 'visible';
    $sectionIsHidden = isElementHidden('setting_section', $fields, (string) $section) == 'hidden';
    if ($sectionIsHidden) {
        $hiddenSection = 'hidden';
    }
    $sectionId = 'id="' . htmlspecialchars((string) $section, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
    $sectionExperimental = (($fields['view'] ?? '') === 'experimental' && !$experimentalEnabled) ? '1' : '0';

    // section container
    echo '<div class="adminSection mb-8 ' . $hiddenSection . '" ' . $sectionId . ' data-section="' . htmlspecialchars((string) $section, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" data-default-hidden="' . ($sectionIsHidden ? '1' : '0') . '" data-experimental-hidden="' . $sectionExperimental . '">';

    // headline
    echo '<h1 class="text-brand-1 text-xl font-bold pt-4 px-4 lg:pt-8 lg:px-8 mb-4">' . $languageService->translate($section) . '</h1>';

    // grid
    echo '<div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4 lg:gap-8 px-4 lg:px-8">';

    $col = 0;
    foreach ($fields as $key => $setting) {
        if (in_array($key, ['platform', 'view'])) {
            continue;
        }

        $sectionView = (string) ($fields['view'] ?? '');
        $settingId = AdminPanelViewHelper::getSettingId((string) $section, (string) $key, $setting);
        $isHidden = isElementHidden('setting_element', $setting, (string) $section, (string) $key, $sectionView) == 'hidden';
        $hidden = $isHidden ? 'hidden' : '';
        $isExperimentalHidden = ($sectionExperimental === '1' || (($setting['view'] ?? '') === 'experimental' && !$experimentalEnabled)) ? '1' : '0';
        $canToggleCustom = ($setting['type'] ?? '') !== 'hidden' && $settingId !== AdminPanelViewHelper::ADMINPANEL_VIEW_ID;
        $isCustomSelected = isset($customFieldsLookup[$settingId]);

        $i18ntag = $section . ':' . $key;
        echo '<!-- ' . strtoupper($setting['type']) . ' ' . strtoupper($setting['name']) . ' -->';
        $span = $setting['type'] === 'textarea' ? ' col-span-full' : '';
        $toggleCardClass = $canToggleCustom ? ' adminSettingCard--hasCustomToggle' : '';
        echo '<div class="adminSettingCard relative flex flex-col min-w-0 rounded-xl p-3 shadow-xl bg-white ' . $hidden . $span . $toggleCardClass . '" id="' . $i18ntag . '" data-setting-id="' . htmlspecialchars($settingId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" data-setting-type="' . htmlspecialchars((string) ($setting['type'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" data-default-hidden="' . ($isHidden ? '1' : '0') . '" data-experimental-hidden="' . $isExperimentalHidden . '">';

        if ($canToggleCustom) {
            $settingLabel = $languageService->translate($i18ntag);
            $ariaLabel = str_replace('%s', $settingLabel, $isCustomSelected ? $customViewRemoveLabel : $customViewAddLabel);
            echo '<button type="button" class="adminCustomFieldToggle' . ($isCustomSelected ? ' isSelected' : '') . '" data-custom-field-toggle="' . htmlspecialchars($settingId, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" data-setting-label="' . htmlspecialchars($settingLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" aria-pressed="' . ($isCustomSelected ? 'true' : 'false') . '" aria-label="' . htmlspecialchars($ariaLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" title="' . htmlspecialchars($ariaLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"><i class="' . ($isCustomSelected ? 'fa-solid fa-star' : 'fa-regular fa-star') . '" aria-hidden="true"></i></button>';
        }

        $isThemeField = ($setting['data-theme-field'] ?? '') === 'true' || ($setting['data-theme-field'] ?? false) === true;
        AdminInput::setThemeFieldFlag($isThemeField);

        // Populate setting elements by type

        switch ($setting['type']) {
            case 'icon':
                echo AdminInput::renderIcon($setting, $i18ntag);
                break;
            case 'lucide-icon':
                echo AdminInput::renderLucideIcon($setting, $i18ntag);
                break;
            case 'input':
            case 'number':
            case 'password':
                echo AdminInput::renderInput($setting, $i18ntag);
                break;
            case 'textarea':
                echo AdminInput::renderTextarea($setting, $i18ntag);
                break;
            case 'range':
                echo AdminInput::renderRange($setting, $i18ntag);
                break;
            case 'color':
                echo AdminInput::renderColor($setting, $i18ntag);
                break;
            case 'hidden':
                echo AdminInput::renderHidden($setting);
                break;
            case 'checkbox':
                echo AdminInput::renderCheckbox($setting, $i18ntag);
                break;
            case 'toggle-button-group':
                echo AdminInput::renderToggleButtonGroup($setting, $i18ntag);
                break;
            case 'toggle-button-group-modal':
                echo AdminInput::renderToggleButtonGroupModal($setting, $i18ntag);
                break;
            case 'multi-select':
            case 'select':
                echo AdminInput::renderSelect($setting, $i18ntag);
                break;
            case 'button':
                echo AdminInput::renderButton($setting, $i18ntag, $key, $config);
                break;
            case 'image':
                echo AdminInput::renderImageSelect($setting, $i18ntag);
                break;
            case 'font':
                echo AdminInput::renderFontSelect($setting, $i18ntag);
                break;
            case 'video':
                echo AdminInput::renderVideoSelect($setting, $i18ntag);
                break;
            case 'list':
                echo AdminInput::renderList($setting, $i18ntag);
                break;
            case 'theme':
                echo AdminInput::renderTheme($setting, 'theme_title');
                break;
        }

        echo '</div>';
    }
    echo '</div>';
    echo '</div>';
}
