<?php

use Photobooth\Utility\AdminPanelViewHelper;

function isElementHidden($element_class, $setting, ?string $section = null, ?string $key = null, string $sectionView = '')
{
    global $config;
    $adminPanelConfig = is_array($config['adminpanel'] ?? null) ? $config['adminpanel'] : [];
    $elementClass = trim((string) $element_class);

    if (!is_array($setting)) {
        return $elementClass;
    }

    if ($section !== null && ($elementClass === 'setting_section' || $elementClass === 'adminnavlistelement')) {
        return AdminPanelViewHelper::isSectionVisible($section, $setting, $adminPanelConfig) ? $elementClass : 'hidden';
    }

    return AdminPanelViewHelper::isSettingVisible(
        $section ?? '',
        $key ?? '',
        $setting,
        $adminPanelConfig,
        'expert',
        $sectionView
    ) ? $elementClass : 'hidden';
}
