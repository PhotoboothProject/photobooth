<?php

use Photobooth\Service\LanguageService;

const ADMIN_BUTTON_CLASSES = 'min-h-12 py-2 rounded-full bg-brand-1 text-white flex items-center justify-center border-2 border-solid border-brand-1 hover:bg-white hover:text-brand-1 transition font-bold cursor-pointer';
const ADMIN_SECONDARY_BUTTON_CLASSES = 'min-h-12 py-2 px-4 rounded-full border-2 border-solid border-brand-1 text-brand-1 flex items-center justify-center font-bold hover:bg-brand-1 hover:text-white transition cursor-pointer';
const ADMIN_DANGER_BUTTON_CLASSES = 'min-h-12 py-2 px-4 rounded-full border-2 border-solid border-red-600 text-red-600 flex items-center justify-center font-bold hover:bg-red-600 hover:text-white transition cursor-pointer';

function getMenuBtn(string $target, string $label, string $icon = '', bool $newTab = false, string $variant = 'primary'): string
{
    $languageService = LanguageService::getInstance();

    $baseClass = match ($variant) {
        'secondary' => ADMIN_SECONDARY_BUTTON_CLASSES,
        'danger' => ADMIN_DANGER_BUTTON_CLASSES,
        default => ADMIN_BUTTON_CLASSES,
    };
    $isActionBtn = in_array($target, ['shutdown-btn', 'reboot-btn', 'cups-reset-btn', 'menu-unlock-print-btn', 'menu-reset-ai-btn', 'menu-ftp-upload-btn'], true);
    $alignClass = ($isActionBtn || !empty($icon)) ? ' !justify-start text-left' : ' text-center';
    $btnClass = $baseClass . ' w-full relative px-4 leading-tight' . $alignClass;
    $labelHtml = '<span class="min-w-0">' . $languageService->translate($label) . '</span>';

    if ($isActionBtn) {
        $iconClass = match ($target) {
            'reboot-btn' => 'fa fa-rotate-right',
            'cups-reset-btn' => 'fa fa-print',
            'menu-unlock-print-btn' => 'fa fa-unlock',
            'menu-reset-ai-btn' => 'fa fa-wand-magic-sparkles',
            'menu-ftp-upload-btn' => 'fa fa-upload',
            default => 'fa fa-power-off',
        };
        $iconElement = '<i class="w-5 shrink-0 text-center mr-3 ' . $iconClass . '"></i>';
        return '
            <button type="button" class="' . $btnClass . '" id="' . $target . '">
                ' . $iconElement . '
                ' . $labelHtml . '
            </button>
        ';
    }
    $iconElement = empty($icon) ? '' : \Photobooth\Utility\EventSymbolUtility::renderHtml($icon, 'w-5 shrink-0 text-center mr-3');
    return '
        <a href="' . $target . '" class="' . $btnClass . '" target="' . ($newTab ? '_blank' : '_self') . '">
            ' . $iconElement . '
            ' . $labelHtml . '
        </a>
    ';
}
