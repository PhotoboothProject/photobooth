<?php

/**
 * @var array{collage: array, dev?: array} $config
 */

use Photobooth\Collage;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\CollagePreviewUtility;

function renderCollageOptionsFromConfig(array $collageConfig, int $logLevel = 0): string
{
    $languageService = LanguageService::getInstance();
    $showLabels = $logLevel >= 2;

    $html = '<div id="collageSelector">';
    $html .= '<div class="modal hidden" id="collageSelectorModal" aria-hidden="true" role="dialog" aria-labelledby="collageSelectorTitle">';
    $html .= '<div class="modal-inner">';
    $html .= '<div class="modal-body">';
    $html .= '<h3 id="collageSelectorTitle">' . $languageService->translate('selectCollageLayout') . '</h3>';
    $html .= '<div class="collageSelector__options">';

    $orientation = $collageConfig['orientation'] ?? 'landscape';
    $animate = ($collageConfig['preview_animation'] ?? true) === true;

    $layoutsEnabled = $collageConfig['layouts_enabled'] ?? [];
    $layoutsEnabled = is_array($layoutsEnabled) ? $layoutsEnabled : [];
    $layoutIds = [];

    foreach ($layoutsEnabled as $layoutValue) {
        $layoutId = $layoutValue instanceof \BackedEnum ? (string) $layoutValue->value : (string) $layoutValue;
        $layoutId = trim($layoutId);
        if ($layoutId === '' || in_array($layoutId, $layoutIds, true)) {
            continue;
        }
        $layoutIds[] = $layoutId;
    }

    foreach ($layoutIds as $layoutId) {
        $collageConfig['layout'] = $layoutId;
        $limitData = Collage::calculateLimit($collageConfig);
        $limit = $limitData['limit'];
        $layoutData = CollagePreviewUtility::loadLayoutData($layoutId, $orientation, true);
        $label = $layoutId;
        if (is_array($layoutData) && isset($layoutData['name']) && is_string($layoutData['name']) && $layoutData['name'] !== '') {
            $label = $layoutData['name'];
        }
        $escapedLabel = htmlspecialchars($label, ENT_QUOTES);
        $labelHtml = $showLabels ? sprintf('<div class="collageSelector__label">%s</div>', $escapedLabel) : '';

        $html .= sprintf(
            '<button type="button" class="collageSelector__option cursor-pointer" data-layout="%s" data-limit="%d" aria-label="%s">' .
            '<div class="collageSelector__preview-container">%s</div>' .
            '%s' .
            '</button>',
            htmlspecialchars($layoutId, ENT_QUOTES),
            $limit,
            $escapedLabel,
            CollagePreviewUtility::buildPreviewSvg($layoutId, $layoutData, $orientation, $collageConfig, true, $animate),
            $labelHtml
        );
    }

    $html .= '</div>';
    $html .= '</div>';
    $html .= '<div class="modal-buttonbar">';
    $html .= '<button type="button" class="modal-button" id="collageSelectorClose" data-modal-close>';
    $html .= '<span class="modal-button--icon"><i class="fa fa-times"></i></span>';
    $html .= '<span class="modal-button--label">' . $languageService->translate('close') . '</span>';
    $html .= '</button>';
    $html .= '</div>';
    $html .= '</div>';
    $html .= '</div>';
    $html .= '</div>';

    return $html;
}

echo renderCollageOptionsFromConfig($config['collage'], (int) ($config['dev']['loglevel'] ?? 0));
