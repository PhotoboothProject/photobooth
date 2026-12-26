<?php

use Photobooth\Service\LanguageService;

const ADMIN_BUTTON_CLASSES = 'h-12 rounded-full bg-brand-1 text-white flex items-center justify-center border-2 border-solid border-brand-1 hover:bg-white hover:text-brand-1 transition font-bold cursor-pointer';
const ADMIN_SECONDARY_BUTTON_CLASSES = 'h-12 px-4 rounded-full border-2 border-brand-1 text-brand-1 flex items-center justify-center font-bold hover:bg-brand-1 hover:text-white transition cursor-pointer';

function getMenuBtn($target, $label, $icon = '', $newTab = false)
{
    $languageService = LanguageService::getInstance();

    $btnClass = ADMIN_BUTTON_CLASSES . ' w-full relative ml-auto px-4';
    $iconElement = empty($icon) ? '' : '<i class="mr-3 ' . $icon . '"></i>';

    if ($target == 'shutdown-btn' || $target == 'reboot-btn' || $target == 'cups-reset-btn') {
        $iconClass = match ($target) {
            'reboot-btn' => 'fa fa-rotate-right',
            'cups-reset-btn' => 'fa fa-print',
            default => 'fa fa-power-off',
        };
        $iconElement = '<i class="mr-3 ' . $iconClass . '"></i>';
        return '
            <div class="' . $btnClass . '" id="' . $target . '">
                ' . $iconElement . '
                ' . $languageService->translate($label) . '
            </div>
        ';
    }
    return '
        <a href="' . $target . '" class="' . $btnClass . '" target="' . ($newTab ? '_blank' : '_self') . '">
            ' . $iconElement . '
            ' . $languageService->translate($label) . '
        </a>
    ';
}
