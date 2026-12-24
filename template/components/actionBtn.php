<?php

use Photobooth\Service\LanguageService;
use Photobooth\Service\PrintManagerService;
use Photobooth\Utility\ComponentUtility;

$languageService = LanguageService::getInstance();
$printManager = PrintManagerService::getInstance();

$aiEnablePicture = !array_key_exists('enable_picture', $config['ai'] ?? []) || !empty($config['ai']['enable_picture']);
$aiEnableCollage = !empty($config['ai']['enable_collage']);
$aiUiVisible = !empty($config['ai']['enabled']) && ($aiEnablePicture || $aiEnableCollage);
$aiActiveThemes = array_values(array_filter(
    is_array($config['ai']['active_themes'] ?? null) ? $config['ai']['active_themes'] : [],
    static fn (mixed $v): bool => is_string($v) && trim($v) !== ''
));
$aiShowAutoNotice = $aiUiVisible && !empty($config['ai']['auto_apply']) && count($aiActiveThemes) === 1;
echo $aiShowAutoNotice ? '<div class="buttonbar buttonbar--ai-auto">' : '<div class="buttonbar">';
if ($config['button']['force_buzzer']) {
    echo '<div class="buzzer-message">' . $config['button']['buzzer_message'] . '</div>';
} else {
    if ($config['picture']['enabled']) {
        echo ComponentUtility::renderButton('takePhoto', $config['icons']['take_picture'], 'takePic');
    }
    if ($config['custom']['enabled']) {
        echo ComponentUtility::renderButton($config['custom']['btn_text'], $config['icons']['take_custom'], 'takeCustom');
    }
    if ($config['collage']['enabled']) {
        echo ComponentUtility::renderButton('takeCollage', $config['icons']['take_collage'], 'takeCollage');
    }
    if ($config['video']['enabled']) {
        echo ComponentUtility::renderButton('takeVideo', $config['icons']['take_video'], 'takeVideo');
    }
}
if ($config['button']['reload']) {
    echo ComponentUtility::renderButton('reload', $config['icons']['refresh'], 'reload');
}
if ($config['gallery']['enabled']) {
    echo ComponentUtility::renderButton('gallery', $config['icons']['gallery'], 'gallery-button');
}
if ($config['button']['show_cups']) {
    echo ComponentUtility::renderButton('cups', $config['icons']['cups'], 'cups-button');
}
if ($config['button']['show_printUnlock']) {
    echo ComponentUtility::renderButton('reset_lock', $config['icons']['print'], 'print-unlock-button', true, $printManager->isPrintLocked() ? [] : ['class' => 'hidden']);
}
if ($aiShowAutoNotice) {
    $aiAutoNotice = trim((string) ($config['ai']['auto_apply_notice'] ?? ''));
    if ($aiAutoNotice === '') {
        $aiAutoNotice = $languageService->translate('ai:start_auto_apply_notice');
    }
    echo '<div class="buzzer-message ai-auto-notice">' . htmlspecialchars($aiAutoNotice, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</div>';
}
echo '</div>';
