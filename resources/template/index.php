<?php

if (file_exists('config.inc.php')) {
    $templateConfig = require 'config.inc.php';
}

if (!isset($templateConfig)) {
    die('config.inc.php missing');
}

$images = [
    'images' => glob($templateConfig['paths']['images'] . '/*.{jpg,JPG}', GLOB_BRACE) ?: [],
    'thumbs' => glob($templateConfig['paths']['thumbs'] . '/*.{jpg,JPG}', GLOB_BRACE) ?: [],
];

asort($images['images']);
asort($images['thumbs']);

$firstImage = $images['images'][0] ?? null;
$totalImages = count($images['images']);

$requestHost = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] != 'off' ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'];
$requestUrl = $requestHost . $_SERVER['REQUEST_URI'];
$requestPath = explode('?', $_SERVER['REQUEST_URI'], 2)[0];
if (str_ends_with($requestPath, '.php')) {
    $requestPath = substr($requestPath, 0, strrpos($requestPath, '/') + 1);
}
$urlPrefix = $requestHost . rtrim($requestPath, '/') . '/';
$mediaPath = static fn (string $file): string => implode('/', array_map('rawurlencode', explode('/', str_replace('\\', '/', $file))));

$ogImage = $urlPrefix . $mediaPath($firstImage ?? '');

// Deep link to a single photo (?photo=<filename>): the gallery opens with
// that photo already shown in the lightbox (download, share, back to gallery).
$requestedPhoto = isset($_GET['photo']) && is_string($_GET['photo']) ? basename($_GET['photo']) : null;
$requestedKey = null;
if ($requestedPhoto !== null) {
    foreach ($images['images'] as $key => $file) {
        if (basename($file) === $requestedPhoto) {
            $requestedKey = $key;
            $ogImage = $urlPrefix . $mediaPath($file);
            break;
        }
    }
}

if ($requestedPhoto !== null && $requestedKey === null) {
    // The QR code may have been scanned before the upload finished.
    header('Cache-Control: no-store');
} else {
    header('Cache-Control: max-age=' . $templateConfig['meta']['max-age']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    zipFilesAndDownload($images['images'], $templateConfig);
    exit;
}

function zipFilesAndDownload($files, $templateConfig)
{
    // create new zip opbject
    $zip = new ZipArchive();

    // create a temp file & open it
    $tmp_file = tempnam('.', 'zipped');
    $zip->open($tmp_file, ZipArchive::CREATE);

    // loop through each file
    foreach ($files as $file) {
        if (str_contains($file, 'tmb_')) {
            continue;
        }

        // download file
        $download_file = file_get_contents($file);
        //add it to the zip
        $zip->addFromString(basename($file), $download_file);
    }
    // close zip
    $zip->close();

    // send the file to the browser as a download
    header('Content-disposition: attachment; filename="' . $templateConfig['files']['download_prefix'] . '.zip"');
    header('Content-type: application/zip');
    header('Content-length: ' . filesize($tmp_file));
    header('Pragma: no-cache');
    header('Expires: 0');
    readfile($tmp_file);
    ignore_user_abort(true);
    unlink($tmp_file);
}

$styles = '';
$styles .= '<style>' . PHP_EOL;
$styles .= ':root {' . PHP_EOL;
foreach ($templateConfig['theme'] as $key => $value) {
    $value = trim($value);
    $styles .= '  ' . $key . ': ' . $value . ';' . PHP_EOL;
}
$styles .= '}' . PHP_EOL;
$styles .= '</style>' . PHP_EOL;

?>
<!DOCTYPE html>
<html lang="<?= $templateConfig['meta']['lang'] ?>">
<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />

    <!--  Essential META Tags -->
    <meta property="og:title" content="<?= $templateConfig['meta']['title'] ?>">
    <meta property="og:type" content="article" />
    <meta property="og:image" content="<?= htmlspecialchars($ogImage) ?>">
    <meta property="og:url" content="<?= htmlspecialchars($requestUrl) ?>">
    <meta name="twitter:card" content="summary_large_image">

    <!--  Non-Essential, But Recommended -->
    <meta property="og:site_name" content="<?= $templateConfig['meta']['sitename'] ?>">
    <meta name="twitter:image" content="<?= htmlspecialchars($ogImage) ?>">
    <title><?= $templateConfig['meta']['title'] ?></title>

    <?= $styles ?>
    <style>
        *, ::after, ::before {
            box-sizing: border-box;
        }

        html,
        body {
            margin: 0;
        }

        html {
            font-size: 18px;
            line-height: 1.4;
        }

        body {
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", "Noto Sans", "Liberation Sans", Arial, sans-serif, "Apple Color Emoji", "Segoe UI Emoji", "Segoe UI Symbol", "Noto Color Emoji";
            font-weight: 600;
            background-image: linear-gradient(135deg, var(--primary-color) 30%, var(--secondary-color));
            color: var(--primary-color);
            min-height: 100dvh;
        }

        a {
            color: inherit;
            text-decoration: none;
        }

        .front-cover {
            background-image: linear-gradient(rgba(0,0,0,.5), rgba(0,0,0,.85)), url('<?= $mediaPath($firstImage ?? '') ?>');
            background-position: center;
            background-repeat: no-repeat;
            background-size: cover;
            max-height: 30vh;
            height: 100vw;
            text-align: center;
            box-shadow: inset 0 -5px 20px 0 #000000;
            display: flex;
            align-content: center;
            justify-content: center;
            align-items: center;
            font-size: clamp(1rem, 8vw, 4rem);
            line-height: 1em;
            font-weight: 600;
            text-wrap: balance;
            color: #fff;
        }

        .container {
            display: flex;
            align-content: center;
            justify-content: center;
            margin: clamp(2rem, 4vw, 4rem) auto;
            padding: 0 2rem;
            max-width: 1000px;
        }

        .gallery-list {
            display: grid;
            gap: 1rem;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            width: 100%;
        }

        .gallery-list-item {
            display: block;
            overflow: hidden;
            text-decoration: none;
            border-radius: .25rem;
            box-shadow: 0 10px 30px 5px rgba(0, 0, 0, 0.2);
        }

        .gallery-list-item figure {
            display: flex;
            justify-content: space-between;
            flex-direction: column;
            height: 100%;
            margin: 0;
        }

        .gallery-list-item img {
            border: none;
            max-width: 100%;
            height: auto;
            display: block;
        }

        .big-button {
            padding: clamp(8px, 2vw, 16px) clamp(24px, 5vw, 40px);
            border-radius: clamp(40px, 5vw, 80px);
            border-color: transparent;
            color: var(--button-font-color);
            background: var(--primary-color);
            font-size: clamp(16px, 4vw, 32px);
            box-shadow: 0 0 10px 5px rgba(0, 0, 0, 0.35);
            cursor: pointer;
            transition: 0.5s ease-in;
        }

        .big-button:hover {
            background: color-mix(in srgb, var(--primary-color), var(--button-font-color) 20%);
            transition: 0.5s ease-out;
        }

        .lightbox {
            display: none;
            position: fixed;
            background-color: rgba(33, 33, 33, 0.90);
            top: 0;
            right: 0;
            bottom: 0;
            left: 0;
            z-index: 999;
        }

        .lightbox:target {
            display: block;
        }

        .lightbox-content {
            width: 100%;
            height: 100%;
            position: absolute;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%);
            background-color: transparent;
        }

        .lightbox-content > img {
            width: 100%;
            height: 100%;
            object-fit: contain;
        }

        .lightbox div:not(:last-of-type) {
            margin-bottom: 15px;
        }

        .lightbox-action-bar-outer {
            position: absolute;
            width: 100%;
            min-height: 10vh;
            background-color: rgba(33, 33, 33, 0.90);
            display: flex;
            justify-content: center;
            align-items: center;
        }

        .lightbox-action-bar {
            color: white;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: center;
            gap: 0.5rem 1rem;
            padding: 0.5rem;
        }

        .lightbox-action-bar > a {
            text-decoration: underline;
        }
    </style>
</head>
<body>
    <header class="front-cover">
        <div class="container">
            <?= $templateConfig['meta']['title'] ?>
        </div>
    </header>
    <div class="container">
        <div class="gallery-list">
            <?php foreach ($images['images'] as $key => $filename) { ?>
                <?php
                    $filename = basename($filename);
                $image = $urlPrefix . $mediaPath($templateConfig['paths']['images'] . '/' . $filename);
                $thumbnail = $image;
                $possibleThumbnail = $templateConfig['paths']['thumbs'] . '/' . $filename;
                if (file_exists($possibleThumbnail)) {
                    $thumbnail = $urlPrefix . $mediaPath($possibleThumbnail);
                }
                ?>
                <a class="gallery-list-item" id="gallery-list-item-<?= $key ?>" href="#lightbox-uid-<?= $key ?>">
                    <figure>
                        <img src="<?= htmlspecialchars($thumbnail) ?>" alt="<?= htmlspecialchars(basename($filename)) ?>" loading="lazy" />
                    </figure>
                </a>
                <div class="lightbox" id="lightbox-uid-<?= $key ?>">
                    <div class="lightbox-content">
                        <div class="lightbox-action-bar-outer">
                            <div class="lightbox-action-bar">
                                <a href="<?= htmlspecialchars($image) ?>" download="<?= htmlspecialchars($templateConfig['files']['download_prefix'] . '_' . $filename) ?>">
                                    <?= htmlspecialchars($templateConfig['labels']['download']) ?>
                                </a>
                                <a href="whatsapp://send?text=<?= urlencode(sprintf($templateConfig['labels']['share'], $image))?>">
                                    WhatsApp
                                </a>
                                <a href="#gallery-list-item-<?= $key ?>">
                                    <?= htmlspecialchars($templateConfig['labels']['close']) ?>
                                </a>
                            </div>
                        </div>
                        <img src="<?= htmlspecialchars($image) ?>" alt="<?= htmlspecialchars($filename) ?>" loading="lazy" />
                    </div>
                </div>
            <?php } ?>
        </div>
    </div>
    <div class="container">
        <form target="_blank" action="" method="post" onsubmit="return confirm(<?= htmlspecialchars(json_encode(sprintf($templateConfig['labels']['download_confirmation_images'], $totalImages), JSON_THROW_ON_ERROR)) ?>)">
            <button type="submit" class="big-button"><?= htmlspecialchars($templateConfig['labels']['download']) ?></button>
        </form>
    </div>
    <?php if ($requestedKey !== null) { ?>
        <script>
            if (!location.hash) {
                location.replace('#lightbox-uid-<?= (int) $requestedKey ?>');
            }
        </script>
    <?php } ?>
</body>
</html>
