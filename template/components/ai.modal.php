<?php

declare(strict_types=1);

use Photobooth\Service\LanguageService;
use Photobooth\Utility\PathUtility;

$aiEsc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$aiLang = LanguageService::getInstance();

$aiModalAttrs = [
    'id' => 'aiThemeModal',
    'class' => 'modal ai-theme-modal is-hidden rotarygroup',
    'role' => 'dialog',
    'aria-modal' => 'true',
    'aria-labelledby' => 'aiThemeModalTitle',
    'data-previews-url' => PathUtility::getPublicPath('private/ai/previews'),
    'data-timeout-seconds' => (string) max(1, (int) ($config['ai']['timeout_seconds'] ?? 40)),
    'data-label-loading' => $aiLang->translate('ai:status_loading'),
    'data-label-queued' => $aiLang->translate('ai:status_queued'),
    'data-label-running' => $aiLang->translate('ai:status_running'),
    'data-label-fallback' => $aiLang->translate('ai:status_fallback'),
    'data-label-canceled' => $aiLang->translate('ai:status_canceled'),
    'data-label-error' => $aiLang->translate('ai:status_error'),
    'data-label-limit' => $aiLang->translate('ai:status_limit_reached'),
    'data-label-timeout' => $aiLang->translate('ai:status_timeout'),
    'data-label-empty' => $aiLang->translate('ai:themes_empty'),
    'data-label-original' => $aiLang->translate('ai:keep_original'),
    'data-label-cancel' => $aiLang->translate('cancel'),
];

$aiModalAttrString = '';
foreach ($aiModalAttrs as $key => $value) {
    $aiModalAttrString .= ' ' . $key . '="' . $aiEsc($value) . '"';
}

echo '<div' . $aiModalAttrString . ' data-ai-theme-picker>';
echo '<div class="modal-inner ai-theme-modal__inner">';
echo '<div class="modal-body ai-theme-modal__body">';
echo '<h3 id="aiThemeModalTitle">' . $aiEsc($aiLang->translate('ai:modal_title')) . '</h3>';
echo '<div class="ai-theme-grid" data-ai-sidenav-list></div>';
echo '<p class="ai-theme-notice">' . $aiEsc($aiLang->translate('ai:privacy_notice')) . '</p>';
echo '</div>';
echo '<div class="modal-buttonbar">';
echo '<button type="button" class="modal-button rotaryfocus" data-ai-nav-close>';
echo '<span class="modal-button--icon">' . \Photobooth\Utility\EventSymbolUtility::renderHtml((string) ($config['icons']['close'] ?? 'fa fa-times')) . '</span>';
echo '<span class="modal-button--label">' . $aiEsc($aiLang->translate('close')) . '</span>';
echo '</button>';
echo '</div>';
echo '</div>';
echo '</div>';
