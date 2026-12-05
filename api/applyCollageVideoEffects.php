<?php

/** @var array $config */

require_once '../lib/boot.php';

use Photobooth\Image;
use Photobooth\Collage;
use Photobooth\Enum\FolderEnum;
use Photobooth\Service\JsonDatabaseManagerService;
use Photobooth\Service\RcloneService;
use Photobooth\Service\LoggerService;
use Photobooth\Utility\ImageUtility;
use Photobooth\Utility\PathUtility;
use Symfony\Component\Filesystem\Filesystem;

header('Content-Type: application/json');

// checkCsrfOrFail($_POST);

$logger = LoggerService::getInstance()->getLogger('main');
$logger->debug(basename($_SERVER['PHP_SELF']));

$jsonDatabase = JsonDatabaseManagerService::getInstance();
$rclone = RcloneService::getInstance();

$processor = null;

try {
    if (empty($_POST['file'])) {
        throw new \Exception('No file provided');
    }

    $vars['fileName'] = basename((string)$_POST['file']);
    if ($vars['fileName'] === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $vars['fileName'])) {
        throw new \Exception('Invalid file name provided');
    }

    if (!isset($_POST['style']) || !in_array($_POST['style'], ['collage', 'custom'])) {
        throw new \Exception('Invalid or missing style parameter');
    }

    if (isset($_POST['collageLayout'])) {
        $config['collage']['layout'] = $_POST['collageLayout'];
    }

    $limitData = Collage::calculateLimit($config['collage'], $logger);

    $config['collage']['limit'] = $limitData['limit'];
    $config['collage']['placeholder'] = $limitData['placeholderEnabled'];

    $vars['style'] = $_POST['style'];

} catch (\Exception $e) {
    // Handle the exception
    $logger->error($e->getMessage(), $_POST);
    echo json_encode(['error' => $e->getMessage()]);
    die();
}

$vars['isCollage'] = $_POST['style'] === 'collage';

$vars['srcVideos'] = [];
$vars['srcVideos'][] = $vars['fileName'];


try {
    $vars['tmpFile'] = FolderEnum::TEMP->absolute() . DIRECTORY_SEPARATOR . $vars['fileName'];
    $vars['collageImgFile'] = FolderEnum::IMAGES->absolute() . DIRECTORY_SEPARATOR . $vars['fileName'];
    $config['collage']['cntdwn_time'] = $_POST['cntdwn_time'];
    $baseName = strtolower(pathinfo($vars['fileName'], PATHINFO_FILENAME));

    $vars['collageSrcVideoPaths'] = Collage::getCollageVideoFiles($config['collage'], $vars['tmpFile']);
    $vars['resultFileName'] = $baseName . ".mp4";
    $vars['resultFile'] = FolderEnum::VIDEOS->absolute() . DIRECTORY_SEPARATOR . $vars['resultFileName'];
    [$cmd, $tmpFiles] = Collage::createCollageVideo($config, $vars['collageSrcVideoPaths'], $vars['resultFile'], $vars['collageImgFile']);
    if (is_null($cmd)) {
        throw new \Exception('Error creating collage video.');
    }

    try {
        $cmd .= ' 2>&1'; //Redirect stderr to stdout, otherwise error messages get lost.

        exec($cmd, $output, $returnValue);

        if ($returnValue) {
            $errorData = [
                'error' => 'createCollageVideo returned with an error code',
                'cmd' => $cmd,
                'returnValue' => $returnValue,
                'output' => $output,
            ];
            $logger->error('createCollageVideo returned with an error code', $errorData);
        }


        // Store image and videp on remote drive and store url in database
        if ($config['rclone']['enabled']) {
            $requests = [
                $vars['collageImgFile'],
                $vars['resultFile']
            ];
            $url = 'http://' . $_SERVER['SERVER_NAME'] . '/api/rcloneUpload.php';
            // Initialize multi handle
            $mh = curl_multi_init();

            $logger->debug('curl multi init');
            // Array to store cURL handles
            $handles = [];

            // Create cURL handles for each request
            foreach ($requests as $file) {
                $ch = curl_init();
                curl_setopt($ch, CURLOPT_URL, $url);
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query(array('file' => $file, 'csrf' => $_SESSION['csrf'])));
                curl_multi_add_handle($mh, $ch);
                $handles[] = $ch;
                $logger->debug($file . ' to ' . $url);
            }

            // Execute the multi handle
            $running = null;
            do {
                curl_multi_exec($mh, $running);
            } while ($running > 0);

            // Get and display responses
            foreach ($handles as $ch) {
                $response = curl_multi_getcontent($ch);
                $logger->debug($response);
            }

            // Remove handles and close multi handle
            foreach ($handles as $ch) {
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
            }
            curl_multi_close($mh);
        }

    } catch (\Exception $e) {
        $logger->error($e->getMessage());
    }
    finally {
        $filesystem = (new Filesystem());
        foreach ($tmpFiles as $tmpFile) {
            $filesystem->remove($tmpFile);
        }
    }
} catch (\Exception $e) {
    // Handle the exception
    $logger->error($e->getMessage());
    echo json_encode(['error' => $e->getMessage()]);
    die();
}

$data = [
    'file' => $vars['resultFileName'],
    'images' => $vars['srcVideos'],
];
$logger->debug('Video collage effects applied', $data);
echo json_encode($data);
exit();
