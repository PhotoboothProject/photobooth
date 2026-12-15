<?php

/** @var array $config */

require_once __DIR__ . '/../admin/admin_boot.php';

use Photobooth\Environment;
use Photobooth\Service\PrintManagerService;
use Photobooth\Service\RemoteStorageQueueService;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\QrCodeUtility;

header('Content-Type: application/json');

function handleDebugPanel(string $content, array $config): string|false
{
    switch ($content) {
        case 'nav-environmentinfo':
            return getEnvironmentInfo();
        case 'nav-devlog':
            return readFileContents(PathUtility::getAbsolutePath('var/log/main.log'));
        case 'nav-remotebuzzerlog':
            return readFileContents(PathUtility::getAbsolutePath('var/log/remotebuzzer.log'));
        case 'nav-synctodrivelog':
            return readFileContents(PathUtility::getAbsolutePath('var/log/synctodrive.log'));
        case 'nav-remotestoragelog':
            return readFileContents(PathUtility::getAbsolutePath('var/log/remotestorage.log'));
        case 'nav-remotestoragequeue':
            return getRemoteStorageQueueHtml();
        case 'nav-rembglog':
            return readFileContents(PathUtility::getAbsolutePath('var/log/rembg.log'));
        case 'nav-myconfig':
            return json_encode(maskedConfig($config), JSON_PRETTY_PRINT);
        case 'nav-serverprocesses':
            return getServerProcessesHtml();
        case 'nav-bootconfig':
            return readFileContents('/boot/config.txt');
        case 'nav-installlog':
            return readFileContents('/var/log/photobooth_install.log');
        case 'nav-githead':
            return getLatestCommits();
        case 'nav-printdb':
            $result = [];
            $printManager = PrintManagerService::getInstance();
            if (!file_exists($printManager->printDb)) {
                return 'No database found.';
            } elseif (!read_csv($printManager->printDb, $result)) {
                return 'Can\'t read print database.';
            } else {
                $columns = [
                    0 => 'Count',
                    1 => 'Date',
                    2 => 'Time',
                    3 => 'Image',
                    4 => 'Unique name',
                ];
                return generateTableHtml($columns, $result);
            }
            // no break
        default:
            http_response_code(400);
            return json_encode(['error' => 'Unknown debug panel parameter']);
    }
}

/**
 * Running processes as a table: one line per process, the command takes the
 * remaining width and very long command lines (e.g. Chromium) are collapsed.
 */
function getServerProcessesHtml(): string
{
    $columns = ['USER', 'PID', 'PPID', '%CPU', '%MEM', 'STIME', 'TTY', 'TIME', 'COMMAND'];
    // Same columns as `ps -ef` plus CPU/memory usage; user:32 avoids
    // truncated user names, which would break the column split.
    $output = (string) shell_exec('/bin/ps -ww -eo user:32,pid,ppid,pcpu,pmem,stime,tty,time,args');
    $lines = preg_split('/\r?\n/', trim($output)) ?: [];
    array_shift($lines);
    if (empty($lines)) {
        return 'Unable to read the process list.';
    }

    $cell = 'padding: 0.25rem 0.75rem; border-bottom: 1px solid #e5e7eb; vertical-align: top;';
    $fixed = $cell . ' white-space: nowrap;';
    $numeric = [1, 2, 3, 4];

    $html = '<h2 class="center">Processes</h2>' . "\r\n";
    $html .= '<p class="center">processes: ' . count($lines) . '</p>' . "\r\n";
    $html .= '<table style="width: 100%; border-collapse: collapse; word-break: normal; white-space: normal;">';
    $html .= '<thead><tr>';
    foreach ($columns as $index => $column) {
        $html .= '<th style="' . $fixed . ' text-align: ' . (in_array($index, $numeric, true) ? 'right' : 'left') . ';">' . $column . '</th>';
    }
    $html .= '</tr></thead>';
    $html .= '<tbody>';
    foreach ($lines as $line) {
        $fields = preg_split('/\s+/', trim($line), count($columns));
        if ($fields === false || count($fields) < count($columns)) {
            continue;
        }
        $html .= '<tr>';
        foreach (array_slice($fields, 0, count($columns) - 1) as $index => $field) {
            $html .= '<td style="' . $fixed . ' text-align: ' . (in_array($index, $numeric, true) ? 'right' : 'left') . ';">' . htmlspecialchars($field, ENT_QUOTES) . '</td>';
        }
        $html .= '<td style="' . $cell . ' width: 100%; word-break: break-all;">' . formatProcessCommand($fields[count($columns) - 1], (int) $fields[1]) . '</td>';
        $html .= '</tr>';
    }
    $html .= '</tbody>';
    $html .= '</table>' . "\r\n";

    return $html;
}

function getRemoteStorageQueueHtml(): string
{
    $queue = RemoteStorageQueueService::getInstance();
    $counts = $queue->getCounts();
    $entries = $queue->getEntries();

    $html = '<h2 class="center">Remote storage upload queue</h2>' . "\r\n";
    $countParts = [];
    foreach ($counts as $status => $count) {
        $countParts[] = $status . ': ' . $count;
    }
    $html .= '<p class="center">' . htmlspecialchars(implode(' | ', $countParts), ENT_QUOTES) . '</p>' . "\r\n";

    // The queue is only drained after a capture: after a reboot or a network
    // outage the backlog stays put until the next photo. The debug panel
    // (debugpanel.js) handles this button: it resets failed entries and
    // triggers api/remoteStorageUpload.php.
    $unfinished = (int) ($counts[RemoteStorageQueueService::STATUS_PENDING] ?? 0)
        + (int) ($counts[RemoteStorageQueueService::STATUS_UPLOADING] ?? 0)
        + (int) ($counts[RemoteStorageQueueService::STATUS_FAILED] ?? 0);
    if ($unfinished > 0) {
        $html .= '<div style="text-align: center; margin: 0 0 1rem; white-space: normal; font-family: inherit;">'
            . '<button type="button" data-remote-queue-action="restart" title="Reset failed uploads and process the pending ones now"'
            . ' style="padding: 0.5rem 1.25rem; border-radius: 0.5rem; border: 0; cursor: pointer; font-weight: bold;'
            . ' color: #fff; background-color: var(--brand-1, #1B3FAA);">Restart upload</button>'
            . '<div data-remote-queue-status style="margin-top: 0.5rem;"></div>'
            . '</div>';
    }

    if (empty($entries)) {
        return $html . '<p class="center">Queue is empty. Note: successful uploads are removed from the queue after 24 hours, see the remote storage log for the full history.</p>';
    }

    // newest first: during an event the recent activity is what matters
    uasort($entries, fn ($a, $b) => ($b['enqueuedAt'] ?? 0) <=> ($a['enqueuedAt'] ?? 0));

    $statusColors = [
        RemoteStorageQueueService::STATUS_PENDING => '#6b7280',
        RemoteStorageQueueService::STATUS_UPLOADING => '#b45309',
        RemoteStorageQueueService::STATUS_DONE => '#1a7f37',
        RemoteStorageQueueService::STATUS_FAILED => '#b42318',
    ];

    // The debug panel wraps the content in <pre class="break-all whitespace-pre-wrap">:
    // reset word breaking and white space for the table, otherwise every cell is
    // broken character by character and the long error text takes all the width.
    $cell = 'padding: 0.25rem 0.75rem; border-bottom: 1px solid #e5e7eb; vertical-align: top;';
    $fixed = $cell . ' white-space: nowrap;';
    $html .= '<table style="width: 100%; border-collapse: collapse; word-break: normal; white-space: normal;">';
    $html .= '<thead><tr>';
    foreach (['File' => 'left', 'Status' => 'center', 'Attempts' => 'center', 'Queued at' => 'center', 'Uploaded at' => 'center', 'Error' => 'left'] as $column => $align) {
        $html .= '<th style="' . $fixed . ' text-align: ' . $align . ';">' . $column . '</th>';
    }
    $html .= '</tr></thead>';
    $html .= '<tbody>';
    foreach ($entries as $entry) {
        $status = (string) ($entry['status'] ?? 'unknown');
        $color = $statusColors[$status] ?? '#6b7280';
        $html .= '<tr>';
        $html .= '<td style="' . $fixed . '">' . htmlspecialchars((string) ($entry['file'] ?? ''), ENT_QUOTES) . '</td>';
        $html .= '<td style="' . $fixed . ' text-align: center;"><span style="color:' . $color . '; font-weight: bold;">' . htmlspecialchars($status, ENT_QUOTES) . '</span></td>';
        $html .= '<td style="' . $fixed . ' text-align: center;">' . (int) ($entry['attempts'] ?? 0) . '</td>';
        $html .= '<td style="' . $fixed . ' text-align: center;">' . formatQueueTimestamp($entry['enqueuedAt'] ?? null) . '</td>';
        $html .= '<td style="' . $fixed . ' text-align: center;">' . formatQueueTimestamp($entry['uploadedAt'] ?? null) . '</td>';
        $html .= '<td style="' . $cell . ' width: 100%;">' . formatQueueError((string) ($entry['error'] ?? '')) . '</td>';
        $html .= '</tr>';
    }
    $html .= '</tbody>';
    $html .= '</table>' . "\r\n";

    return $html;
}

function formatProcessCommand(string $command, int $pid): string
{
    $maxLength = 160;
    $escapedCommand = htmlspecialchars($command);
    if (strlen($command) <= $maxLength) {
        return $escapedCommand;
    }

    $preview = htmlspecialchars(mb_strcut($command, 0, $maxLength, 'UTF-8'));
    return '<details data-process-id="' . $pid . '"><summary style="cursor: pointer;">' . $preview . '...</summary>'
        . '<div style="margin-top: 0.25rem; font-size: 0.85em; color: #6b7280;">' . $escapedCommand . '</div>'
        . '</details>';
}

/**
 * Show the root cause of an upload error on one line and keep the full
 * message (which repeats the remote path and the whole exception chain)
 * in a collapsible block, so it does not take over the queue table.
 */
function formatQueueError(string $error): string
{
    $error = trim($error);
    if ($error === '') {
        return '';
    }

    // Exception chains are joined with " <- ": the last part is the root cause,
    // and its text after the last ": " is usually the short reason.
    $parts = explode(' <- ', $error);
    $cause = trim((string) end($parts));
    $position = strrpos($cause, ': ');
    if ($position !== false && strlen($cause) - $position > 12) {
        $cause = substr($cause, $position + 2);
    }
    if (strlen($cause) > 90) {
        $cause = substr($cause, 0, 87) . '...';
    }

    if ($cause === $error) {
        return htmlspecialchars($error, ENT_QUOTES);
    }

    return '<details><summary style="cursor: pointer;">' . htmlspecialchars($cause, ENT_QUOTES) . '</summary>'
        . '<div style="margin-top: 0.25rem; font-size: 0.85em; word-break: break-all; color: #6b7280;">' . htmlspecialchars($error, ENT_QUOTES) . '</div>'
        . '</details>';
}

function formatQueueTimestamp(mixed $timestamp): string
{
    if (!is_numeric($timestamp) || (int) $timestamp <= 0) {
        return '-';
    }

    return date('Y-m-d H:i:s', (int) $timestamp);
}

function getEnvironmentInfo(): string
{
    // rendered via innerHTML in the debug panel; SSIDs and interface
    // descriptions are externally controlled strings, so every dynamic
    // string is escaped individually (the output contains QR <img> tags)
    $lines = [];
    $lines[] = 'Operating system: ' . Environment::getOperatingSystem();
    $lines[] = 'PHP version:      ' . PHP_VERSION;
    $lines[] = 'Base URL:         ' . PathUtility::getBaseUrl();
    $lines[] = 'Primary IP:       ' . (Environment::getIp() ?: 'unknown');
    $lines[] = '';
    $lines[] = 'Network interfaces (addresses to reach this machine, e.g. via SSH/VNC):';
    $lines[] = '';
    $html = htmlspecialchars(implode("\r\n", $lines), ENT_QUOTES) . "\r\n";

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $port = (string) ($_SERVER['SERVER_PORT'] ?? '');
    $portSuffix = '';
    if ($port !== '' && !($scheme === 'http' && $port === '80') && !($scheme === 'https' && $port === '443')) {
        $portSuffix = ':' . $port;
    }
    $basePath = PathUtility::getBaseUrl();

    $interfaces = Environment::getNetworkInterfaces();
    if (empty($interfaces)) {
        $html .= 'No network interface information available.' . "\r\n";
    }
    foreach ($interfaces as $name => $interface) {
        $block = [];
        $block[] = '################################';
        $title = 'Interface: ' . $name . ' (' . ($interface['up'] ? 'up' : 'down') . ')';
        if ($interface['description'] !== null && $interface['description'] !== $name) {
            $title .= ' - ' . $interface['description'];
        }
        $block[] = $title;
        if ($interface['ssid'] !== null) {
            $block[] = 'Wi-Fi network (SSID): ' . $interface['ssid'];
        }
        $html .= htmlspecialchars(implode("\r\n", $block), ENT_QUOTES) . "\r\n";

        foreach ($interface['addresses'] as $address) {
            $line = str_pad($address['family'] . ':', 6) . '  ' . $address['address'];
            if ($address['network'] !== null) {
                $line .= '   (network: ' . $address['network'] . ')';
            }
            $html .= htmlspecialchars($line, ENT_QUOTES) . "\r\n";

            // one QR code per IPv4 address: scan it from a device on the
            // same network to open the photobooth from there
            if ($address['family'] === 'IPv4') {
                $url = $scheme . '://' . $address['address'] . $portSuffix . $basePath;
                $html .= htmlspecialchars('Open from this network: ' . $url, ENT_QUOTES) . "\r\n";
                try {
                    $qr = QrCodeUtility::create($url, '', 200, 10);
                    $html .= '<img src="data:' . htmlspecialchars($qr->getMimeType(), ENT_QUOTES) . ';base64,' . base64_encode($qr->getString()) . '" width="140" height="140" alt="' . htmlspecialchars($url, ENT_QUOTES) . '" style="margin: 4px 0 8px;" />' . "\r\n";
                } catch (\Throwable $e) {
                    $html .= htmlspecialchars('QR code generation failed: ' . $e->getMessage(), ENT_QUOTES) . "\r\n";
                }
            }
        }
        $html .= '----------------' . "\r\n";
    }

    return $html;
}

function getLatestCommits(): string|false
{
    try {
        $getHead = shell_exec('git rev-parse --is-inside-work-tree 2>/dev/null && git log --format="%h %s" -n 20 || false');
        $headFilePath = __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'HEAD';
        if (is_file($headFilePath)) {
            $result = 'Latest commits:' . "\r\n";
            $result .= file_get_contents($headFilePath);
        } elseif ($getHead) {
            $result = 'Latest commits:' . "\r\n";
            $result .= $getHead;
        } else {
            http_response_code(404);
            return json_encode(['error' => 'Can not get latest commits']);
        }
        return $result;
    } catch (\Exception $e) {
        http_response_code(500);
        return json_encode(['error' => $e->getMessage()]);
    }
}

function readFileContents(string $file): string|false
{
    global $config;
    try {
        if ($config['dev']['loglevel'] < 1) {
            throw new \Exception('INFO: Loglevel is ' . $config['dev']['loglevel'] . '. Please set Loglevel > 1 to see logs.');
        }

        if (!file_exists($file)) {
            throw new \Exception('INFO: File (' . $file . ') does not exist');
        }

        if (!is_file($file)) {
            throw new \Exception('INFO: Path (' . $file . ') is not a file');
        }

        return file_get_contents($file);
    } catch (\Exception $e) {
        return $e->getMessage();
    }
}

function read_csv(string $path_to_csv_file, array &$result): bool
{
    $handle = fopen($path_to_csv_file, 'r');

    if (!$handle) {
        return false;
    }

    // Same separator, enclosure and escape as PrintManagerService::addToPrintDb()
    // (fputcsv). PHP 8.4 deprecates omitting $escape, which printed a
    // "Deprecated" notice for every row when the dev log level is enabled.
    while (false !== ($data = fgetcsv($handle, null, ',', '"', '\\'))) {
        $result[] = $data;
    }
    fclose($handle);

    if (count($result) === 0) {
        $result[] = ['No data found in the file'];
        return false;
    }

    return true;
}

function processItem(string $key, mixed $content): array
{
    $output = [];

    $output[] = "Subconfig: $key";

    if (isset($content)) {
        if (is_array($content)) {
            $contentString = implode(', ', array_map(function ($item) {
                return is_object($item) ? json_encode($item) : $item;
            }, $content));
            $output[] = "Value:     $contentString";
        } elseif (is_bool($content)) {
            $contentString = $content ? 'true' : 'false';
            $output[] = "Value:     $contentString";
        } else {
            $output[] = 'Value:     ' . json_encode($content);
        }
    } else {
        $output[] = 'Value:     Not defined';
    }

    $output[] = '----------------';

    return $output;
}

function showConfig(array $config): array
{
    $output = [];

    foreach ($config as $name => $items) {
        $output[] = '################################';
        $output[] = "Config: $name";
        $output[] = '----------------';

        if (is_array($items)) {
            foreach ($items as $key => $content) {
                $itemOutput = processItem($key, $content);
                $output = array_merge($output, $itemOutput);
            }
        } else {
            $output[] = 'Invalid value for items';
        }
    }

    return $output;
}

function generateTableHtml(array $columns, array $result): string
{
    $html = '<h2 class="center">Print database</h2>' . "\r\n";
    $html .= '<p class="center">prints: ' . count($result) . '</p>' . "\r\n";

    // The debug panel wraps the content in <pre class="break-all whitespace-pre-wrap">:
    // reset word breaking and white space for the table, otherwise every cell is
    // broken character by character. Only the long unique name may wrap.
    $cell = 'padding: 0.25rem 0.75rem; border-bottom: 1px solid #e5e7eb; vertical-align: top;';
    $fixed = $cell . ' white-space: nowrap;';
    $align = [0 => 'right', 1 => 'center', 2 => 'center', 3 => 'left', 4 => 'left'];
    $html .= '<table style="width: 100%; border-collapse: collapse; word-break: normal; white-space: normal;">';
    $html .= '<thead><tr>';
    foreach ($columns as $index => $column) {
        $html .= '<th style="' . $fixed . ' text-align: ' . ($align[$index] ?? 'left') . ';">' . htmlspecialchars($column, ENT_QUOTES) . '</th>';
    }
    $html .= '</tr></thead>';
    $html .= '<tbody>';
    $count = 0;
    foreach ($result as $data) {
        $count++;
        $value = fn (int $index): string => htmlspecialchars((string) ($data[$index] ?? ''), ENT_QUOTES);
        $html .= '<tr>';
        $html .= '<td style="' . $fixed . ' text-align: right;">' . $count . '</td>';
        $html .= '<td style="' . $fixed . ' text-align: center;">' . $value(0) . '</td>';
        $html .= '<td style="' . $fixed . ' text-align: center;">' . $value(1) . '</td>';
        $html .= '<td style="' . $fixed . '">' . $value(2) . '</td>';
        $html .= '<td style="' . $cell . ' width: 100%; word-break: break-all; color: #6b7280;">' . $value(3) . '</td>';
        $html .= '</tr>';
    }
    $html .= '</tbody>';
    $html .= '</table>' . "\r\n";

    return $html;
}

function maskedConfig(array $config): array
{
    $sensitiveKeys = ['password', 'pin', 'username', 'api_key', 'secret'];

    $maskRecursive = function ($value) use (&$maskRecursive, $sensitiveKeys) {
        if (is_array($value)) {
            $result = [];
            foreach ($value as $k => $v) {
                if (is_string($k) && in_array(strtolower($k), $sensitiveKeys, true)) {
                    $result[$k] = '***';
                } else {
                    $result[$k] = $maskRecursive($v);
                }
            }

            return $result;
        }

        return $value;
    };

    return $maskRecursive($config);
}

if (!empty($_GET['content'])) {
    echo handleDebugPanel($_GET['content'], $config);
}
