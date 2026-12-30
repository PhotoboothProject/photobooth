<?php

use Photobooth\Ai\AiRuntime;
use Photobooth\Environment;
use Photobooth\Service\LanguageService;
use Photobooth\Service\PrintManagerService;
use Photobooth\Utility\LoginMenuUtility;
use Photobooth\Utility\PathUtility;

$languageService = LanguageService::getInstance();
$menuSessionActive = LoginMenuUtility::isMenuSessionActive($_SESSION);

?>

<div class="w-full max-w-xl rounded-lg py-8 bg-white flex flex-col shadow-xl relative">

    <div class="px-4">
        <h1 class="text-2xl font-bold text-center mb-6 border-solid border-b border-gray-200 pb-4 text-brand-1">
<?php
echo (isset($_SESSION['auth']) && $_SESSION['auth'] === true) ? 'Admin - ' : '';
echo $languageService->translate('menu');
?>
        </h1>
    </div>

    <?php if (!$config['protect']['index'] || (!$config['protect']['localhost_index'] && (isset($_SERVER['SERVER_ADDR']) && $_SERVER['REMOTE_ADDR'] === $_SERVER['SERVER_ADDR'])) || !$config['login']['enabled'] || (isset($_SESSION['auth']) && $_SESSION['auth'] === true)): ?>
        <div class="w-12 h-12 bg-white absolute right-4 top-4 rounded-b-l-lg shadow-xls flex items-center justify-center text-brand-1 cursor-pointer">
            <a href="<?=PathUtility::getPublicPath('')?>" >
                <?=\Photobooth\Utility\EventSymbolUtility::renderHtml($config['icons']['close'], '!text-2xl')?>
            </a>
        </div>
    <?php endif; ?>

    <div class="flex flex-col gap-4 px-6">
<?php
$canAdmin = !$config['protect']['admin'] || (!$config['protect']['localhost_admin'] && (isset($_SERVER['SERVER_ADDR']) && $_SERVER['REMOTE_ADDR'] === $_SERVER['SERVER_ADDR'])) || !$config['login']['enabled'] || (isset($_SESSION['auth']) && $_SESSION['auth'] === true);
$canManual = !$config['protect']['manual'] || (!$config['protect']['localhost_manual'] && (isset($_SERVER['SERVER_ADDR']) && $_SERVER['REMOTE_ADDR'] === $_SERVER['SERVER_ADDR'])) || !$config['login']['enabled'] || (isset($_SESSION['auth']) && $_SESSION['auth'] === true);
$gridClass = 'grid grid-cols-1 md:grid-cols-2 gap-3';

if ($canAdmin) {
    echo '<div class="' . $gridClass . '">';
    echo getMenuBtn(PathUtility::getPublicPath('admin'), 'admin_panel', $config['icons']['admin']);
    echo getMenuBtn(PathUtility::getPublicPath('test'), 'testMenu', 'fa fa-flask');
    echo '</div>';
}

echo '<div class="' . $gridClass . ($canAdmin ? ' border-t border-solid border-gray-200 pt-4' : '') . '">';
echo getMenuBtn(PathUtility::getPublicPath('gallery'), 'gallery', $config['icons']['gallery']);
echo getMenuBtn(PathUtility::getPublicPath('slideshow'), 'slideshow', $config['icons']['slideshow']);
if (LoginMenuUtility::shouldShowChromaMenuEntry($config, $_SESSION, $_SERVER)) {
    echo getMenuBtn(PathUtility::getPublicPath('chroma'), 'chromaCapture', $config['icons']['chromaCapture']);
}
echo '</div>';

if ($canManual) {
    echo '<div class="' . $gridClass . ' border-t border-solid border-gray-200 pt-4">';
    echo getMenuBtn(PathUtility::getPublicPath('faq'), 'show_faq', $config['icons']['faq'], false, 'secondary');
    echo getMenuBtn(PathUtility::getPublicPath('manual'), 'show_manual', $config['icons']['manual'], false, 'secondary');
    echo getMenuBtn('https://t.me/PhotoboothGroup', 'telegram', $config['icons']['telegram'], false, 'secondary');
    echo '</div>';
}

if ($menuSessionActive) {
    echo '<div class="' . $gridClass . ' border-t border-solid border-gray-200 pt-4">';
    if (($config['print']['limit'] ?? 0) > 0 && PrintManagerService::getInstance()->isPrintLocked()) {
        echo getMenuBtn('menu-unlock-print-btn', 'menu_unlock_print', '', false, 'secondary');
    }
    $maxAiJobs = (int) ($config['ai']['max_jobs_per_event'] ?? 0);
    if (!empty($config['ai']['enabled']) && $maxAiJobs > 0) {
        $aiUsage = AiRuntime::usage();
        if ($aiUsage['eventCount'] !== null && $aiUsage['eventCount'] >= $maxAiJobs) {
            echo getMenuBtn('menu-reset-ai-btn', 'menu_reset_ai', '', false, 'secondary');
        }
    }
    if (Environment::isLinux() && function_exists('exec')) {
        echo getMenuBtn('cups-reset-btn', 'cups_reset_button', '', false, 'secondary');
    }
    if ($canAdmin && (!$config['login']['enabled'] || (isset($_SESSION['auth']) && $_SESSION['auth'] === true)) && !empty($config['ftp']['enabled'])) {
        echo getMenuBtn('menu-ftp-upload-btn', 'menu_ftp_upload', 'fa fa-upload', false, 'secondary');
    }
    echo getMenuBtn('reboot-btn', 'reboot_button', '', false, 'secondary');
    echo getMenuBtn('shutdown-btn', 'shutdown_button', '', false, 'danger');
    echo '</div>';
    echo '<div class="' . $gridClass . ' border-t border-solid border-gray-200 pt-4">';
    if ($canAdmin) {
        echo getMenuBtn(PathUtility::getPublicPath('admin/debug'), 'debugpanel', 'fa fa-bug', false, 'secondary');
    }
    echo '<div class="md:col-start-2">';
    echo getMenuBtn(PathUtility::getPublicPath('login/logout.php'), 'logout', $config['icons']['logout'], false, 'primary');
    echo '</div>';
    echo '</div>';
}
?>
    </div>
</div>
