<?php

use Photobooth\Service\AssetService;

$assetService = AssetService::getInstance();

echo '<script src="' . $assetService->getUrl('api/settings.php') . '"></script>';
echo '<script src="' . $assetService->getUrl('node_modules/lucide/dist/umd/lucide.min.js') . '"></script>';
echo '<script src="' . $assetService->getUrl('node_modules/iconify-icon/dist/iconify-icon.min.js') . '"></script>';
echo '<script src="' . $assetService->getUrl('resources/js/tools.js') . '"></script>';

if ($remoteBuzzer) {
    echo '<script src="' . $assetService->getUrl('node_modules/socket.io-client/dist/socket.io.min.js') . '"></script>';
    echo '<script src="' . $assetService->getUrl('resources/js/remotebuzzer-client.js') . '"></script>';
}

if ($photoswipe) {
    echo '<script src="' . $assetService->getUrl('node_modules/photoswipe/dist/umd/photoswipe.umd.min.js') . '"></script>';
    echo '<script src="' . $assetService->getUrl('node_modules/photoswipe/dist/umd/photoswipe-lightbox.umd.min.js') . '"></script>';
    echo '<script src="' . $assetService->getUrl('resources/js/photoswipe.js') . '"></script>';
}

if (!empty($config['wireless_share']['enabled']) && (!empty($config['wireless_share']['quickshare_enabled']) || !empty($config['wireless_share']['airdrop_enabled']))) {
    echo '<script src="' . $assetService->getUrl('resources/js/wireless-share.js') . '"></script>';
}
