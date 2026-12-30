<?php

declare(strict_types=1);

use Photobooth\Service\LanguageService;
use Photobooth\Utility\ComponentUtility;
use Photobooth\Utility\PathUtility;

echo '<div class="stage stage--result rotarygroup" data-stage="result">';
echo '<div class="stage-inner">';

$aiEnablePicture = !array_key_exists('enable_picture', $config['ai'] ?? []) || !empty($config['ai']['enable_picture']);
$aiEnableCollage = !empty($config['ai']['enable_collage']);
$aiUiVisible = !empty($config['ai']['enabled']) && ($aiEnablePicture || $aiEnableCollage);
$languageService = LanguageService::getInstance();
$esc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

if ($aiUiVisible) {
    $aiActiveThemes = array_values(array_filter(
        is_array($config['ai']['active_themes'] ?? null) ? $config['ai']['active_themes'] : [],
        static fn (mixed $v): bool => is_string($v) && trim($v) !== ''
    ));
    $aiAutoApply = !empty($config['ai']['auto_apply']) && count($aiActiveThemes) === 1;
    $dataAttrs = [
        'data-enable-picture' => $aiEnablePicture ? '1' : '0',
        'data-enable-collage' => $aiEnableCollage ? '1' : '0',
        'data-auto-apply' => $aiAutoApply ? '1' : '0',
        'data-auto-theme-id' => $aiAutoApply ? trim($aiActiveThemes[0]) : '',
        'data-previews-url' => PathUtility::getPublicPath('private/ai/previews'),
        'data-label-loading' => $languageService->translate('ai:status_loading'),
        'data-label-queued' => $languageService->translate('ai:status_queued'),
        'data-label-running' => $languageService->translate('ai:status_running'),
        'data-label-fallback' => $languageService->translate('ai:status_fallback'),
        'data-label-canceled' => $languageService->translate('ai:status_canceled'),
        'data-label-error' => $languageService->translate('ai:status_error'),
        'data-label-limit' => $languageService->translate('ai:status_limit_reached'),
        'data-label-timeout' => $languageService->translate('ai:status_timeout'),
        'data-label-empty' => $languageService->translate('ai:themes_empty'),
        'data-label-original' => $languageService->translate('ai:keep_original'),
        'data-label-cancel' => $languageService->translate('cancel'),
        'data-timeout-seconds' => (string) max(1, (int) ($config['ai']['timeout_seconds'] ?? 40)),
    ];

    $attrString = '';
    foreach ($dataAttrs as $key => $value) {
        $attrString .= ' ' . $key . '="' . $esc($value) . '"';
    }

    echo '<div class="ai-theme-bar" data-ai-theme-bar' . $attrString . '>';
    echo '<div class="ai-theme-status is-hidden" data-ai-status aria-live="polite"></div>';
    echo '</div>';
}

echo '<div class="buttonbar buttonbar--bottom">';

if ($config['button']['homescreen']) {
    echo ComponentUtility::renderButton('home', $config['icons']['home'], 'homebtn');
}

if ($config['ui']['result_buttons']) {
    if (!$config['button']['force_buzzer']) {
        if ($config['picture']['enabled']) {
            echo ComponentUtility::renderButton('newPhoto', $config['icons']['take_picture'], 'newpic');
        }
        if ($config['custom']['enabled']) {
            echo ComponentUtility::renderButton('newCustom', $config['icons']['take_custom'], 'newcustom');
        }
        if ($config['collage']['enabled']) {
            echo ComponentUtility::renderButton('newCollage', $config['icons']['take_collage'], 'newcollage');
        }
        if ($config['video']['enabled']) {
            echo ComponentUtility::renderButton('newVideo', $config['icons']['take_video'], 'newvideo');
        }
    }

    if ($config['qr']['enabled']) {
        echo ComponentUtility::renderButton('qr', $config['icons']['qr'], 'qrbtn');
    }
    if (
        ($config['wireless_share']['enabled'] ?? false)
        && ($config['wireless_share']['from_result'] ?? true)
        && (($config['wireless_share']['quickshare_enabled'] ?? true) || ($config['wireless_share']['airdrop_enabled'] ?? true))
    ) {
        $wsBtnLabel = trim((string) ($config['wireless_share']['button_label'] ?? ''));
        if ($wsBtnLabel !== '') {
            echo '
                <button class="button wirelesssharebtn rotaryfocus" type="button" data-command="wirelesssharebtn">
                    <span class="button--icon">
                        ' . \Photobooth\Utility\EventSymbolUtility::renderHtml($config['icons']['wireless_share']) . '
                    </span>
                    <span class="button--label">
                        ' . htmlspecialchars($wsBtnLabel) . '
                    </span>
                </button>
            ';
        } else {
            echo ComponentUtility::renderButton('wireless_share_btn', $config['icons']['wireless_share'], 'wirelesssharebtn');
        }
    }
    if ($config['gallery']['enabled']) {
        echo ComponentUtility::renderButton('gallery', $config['icons']['gallery'], 'gallerybtn');
    }
    if ($config['mail']['enabled']) {
        echo ComponentUtility::renderButton('mail', $config['icons']['mail'], 'mailbtn');
    }
}

if ($config['print']['from_result']) {
    echo ComponentUtility::renderButton('print', $config['icons']['print'], 'printbtn');
}
if ($config['filters']['enabled']) {
    echo ComponentUtility::renderButton('selectFilter', $config['icons']['filter'], 'imageFilter');
}
if ($aiUiVisible) {
    echo ComponentUtility::renderButton('ai:open_picker', $config['icons']['ai'], 'ai-theme-open-btn', true, [
        'class' => 'is-hidden',
        'data-ai-open-picker' => 'true',
        'aria-controls' => 'aiThemeModal',
        'aria-expanded' => 'false',
    ]);
    echo ComponentUtility::renderButton('ai:keep_original', $config['icons']['close'], 'ai-theme-keep-btn', true, [
        'class' => 'is-hidden',
        'data-ai-keep-original' => 'true',
    ]);
}
if ($config['picture']['allow_delete']) {
    echo ComponentUtility::renderButton('delete', $config['icons']['delete'], 'deletebtn');
}

echo '</div>';
echo '</div>';
echo '</div>';
