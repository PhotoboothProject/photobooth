<?php

/** @var array $config */

require_once __DIR__ . '/../admin/admin_boot.php';

use Photobooth\Environment;
use Photobooth\Service\LanguageService;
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
            return getRemoteStorageQueueHtml($config['ftp']['enabled']);
        case 'nav-rembglog':
            return readFileContents(PathUtility::getAbsolutePath('var/log/rembg.log'));
        case 'nav-myconfig':
            return json_encode(maskedConfig($config), JSON_PRETTY_PRINT);
        case 'nav-serverprocesses':
            return getServerProcessesHtml();
        case 'nav-cupslog':
            if (!Environment::isLinux()) {
                http_response_code(400);
                return json_encode(['error' => 'CUPS status is only available on Linux']);
            }
            if (!function_exists('exec')) {
                http_response_code(400);
                return json_encode(['error' => 'CUPS status requires PHP exec() to be enabled']);
            }
            return getCupsStatusHtml();
        case 'nav-bootconfig':
            $bootConfig = file_exists('/boot/firmware/config.txt') ? '/boot/firmware/config.txt' : '/boot/config.txt';
            return readFileContents($bootConfig);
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
    if (PHP_OS_FAMILY !== 'Linux' || !function_exists('shell_exec')) {
        return 'Unable to read the process list.';
    }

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

function getRemoteStorageQueueHtml(bool $enabled): string
{
    $queue = RemoteStorageQueueService::getInstance();
    $entries = $queue->getEntries();
    $counts = $queue->getCounts($entries);

    $language = LanguageService::getInstance();
    $html = '<h2 class="center">' . htmlspecialchars($language->translate('remotestoragequeue')) . '</h2>' . "\r\n";
    $countParts = [];
    foreach ($counts as $status => $count) {
        $countParts[] = $status . ': ' . $count;
    }
    $html .= '<p class="center">' . htmlspecialchars(implode(' | ', $countParts), ENT_QUOTES) . '</p>' . "\r\n";

    $active = $counts[RemoteStorageQueueService::STATUS_PENDING] + $counts[RemoteStorageQueueService::STATUS_UPLOADING];
    $connectionRetry = $enabled && $active > 0 ? $queue->getConnectionRetry() : null;
    if ($connectionRetry !== null) {
        $retryAt = $connectionRetry['retryAt'];
        $message = match (true) {
            $retryAt === null => $language->translate('remotestoragequeue:retry_manual_wait'),
            $retryAt <= time() => $language->translate('remotestoragequeue:retry_ready'),
            default => str_replace('%time%', formatQueueTimestamp($retryAt), $language->translate('remotestoragequeue:retry_scheduled')),
        };
        $html .= '<p class="center">' . htmlspecialchars($message) . '</p>' . "\r\n";
    }

    $canRetryAll = $enabled && ($counts[RemoteStorageQueueService::STATUS_PENDING] + $counts[RemoteStorageQueueService::STATUS_FAILED]) > 0;
    $html .= '<div style="text-align: center; white-space: normal; font-family: inherit;">';
    $html .= '<button type="button" data-remote-queue-action="restart"'
        . ($canRetryAll ? '' : ' disabled data-remote-queue-disabled')
        . ' style="padding: 0.5rem 1.25rem; border-radius: 0.5rem; border: 0; font-weight: bold;'
        . ' color: #fff; background-color: var(--brand-1, #1B3FAA);">'
        . htmlspecialchars($language->translate('remotestoragequeue:retry')) . '</button>';
    $html .= ' <button type="button" data-remote-queue-action="sync-missing"'
        . ($enabled ? '' : ' disabled data-remote-queue-disabled')
        . ' style="padding: 0.5rem 1.25rem; border-radius: 0.5rem; border: 0; font-weight: bold;'
        . ' color: #fff; background-color: var(--brand-1, #1B3FAA);">'
        . htmlspecialchars($language->translate('remotestoragequeue:sync_missing')) . '</button>';
    $html .= '<div data-remote-queue-status role="status" style="margin: 0.5rem 0;"';
    foreach (['disabled', 'finished', 'paused', 'restart_failed', 'retrying', 'running', 'scanning', 'sync_failed', 'sync_none'] as $message) {
        $html .= ' data-' . str_replace('_', '-', $message) . '="'
            . htmlspecialchars($language->translate('remotestoragequeue:' . $message)) . '"';
    }
    $html .= '></div></div>';

    if (empty($entries)) {
        return $html . '<p class="center">' . htmlspecialchars($language->translate('remotestoragequeue:empty')) . '</p>';
    }

    // newest first: during an event the recent activity is what matters
    uasort($entries, fn ($a, $b) => ($b['enqueuedAt'] ?? 0) <=> ($a['enqueuedAt'] ?? 0));

    $statusColors = [
        RemoteStorageQueueService::STATUS_PENDING => '#6b7280',
        RemoteStorageQueueService::STATUS_UPLOADING => '#b45309',
        RemoteStorageQueueService::STATUS_DONE => '#1a7f37',
        RemoteStorageQueueService::STATUS_FAILED => '#b42318',
        'blocked' => '#b42318',
    ];

    // The debug panel wraps the content in <pre class="break-all whitespace-pre-wrap">:
    // reset word breaking and white space for the table, otherwise every cell is
    // broken character by character and the long error text takes all the width.
    $cell = 'padding: 0.25rem 0.75rem; border-bottom: 1px solid #e5e7eb; vertical-align: top;';
    $fixed = $cell . ' white-space: nowrap;';
    $html .= '<table style="width: 100%; border-collapse: collapse; word-break: normal; white-space: normal;">';
    $html .= '<thead><tr>';
    foreach (['File' => 'left', 'Operation' => 'left', 'Status' => 'center', 'Attempts' => 'center', 'Queued at' => 'center', 'Finished at' => 'center', 'Error' => 'left', $language->translate('remotestoragequeue:actions') => 'center'] as $column => $align) {
        $html .= '<th style="' . $fixed . ' text-align: ' . $align . ';">' . htmlspecialchars($column) . '</th>';
    }
    $html .= '</tr></thead>';
    $html .= '<tbody>';
    $retryLabel = htmlspecialchars($language->translate('remotestoragequeue:retry_entry'));
    foreach ($entries as $entry) {
        $file = (string) ($entry['file'] ?? '');
        $operation = (string) ($entry['operation'] ?? 'upload');
        $status = !empty($entry['blocked']) ? 'blocked' : (string) ($entry['status'] ?? 'unknown');
        $color = $statusColors[$status] ?? '#6b7280';
        $statusLabel = $status;
        if ($status === 'blocked') {
            $statusKey = $entry['destinationUnknown'] ? 'unknown_destination' : 'blocked';
            if ($entry['galleryDisabled']) {
                $statusKey = 'gallery_disabled';
            }
            $statusLabel = $language->translate('remotestoragequeue:' . $statusKey);
        }
        $detailsId = $operation . ':' . $file . ':' . ($entry['enqueuedAt'] ?? '');
        $html .= '<tr data-remote-queue-entry="' . htmlspecialchars($entry['id']) . '">';
        $html .= '<td style="' . $fixed . '">' . htmlspecialchars($file) . '</td>';
        $html .= '<td style="' . $fixed . '">' . htmlspecialchars($operation) . '</td>';
        $html .= '<td style="' . $cell . ' text-align: center;">'
            . '<span data-remote-queue-entry-status="' . htmlspecialchars($status) . '" style="color:' . $color . '; font-weight: bold;">'
            . htmlspecialchars($statusLabel) . '</span><span data-remote-queue-entry-message role="status"></span></td>';
        $html .= '<td style="' . $fixed . ' text-align: center;">' . (int) ($entry['attempts'] ?? 0) . '</td>';
        $html .= '<td style="' . $fixed . ' text-align: center;">' . formatQueueTimestamp($entry['enqueuedAt'] ?? null) . '</td>';
        $html .= '<td style="' . $fixed . ' text-align: center;">' . formatQueueTimestamp($entry['uploadedAt'] ?? null) . '</td>';
        $html .= '<td style="' . $cell . ' width: 100%;">' . formatQueueError((string) ($entry['error'] ?? ''), $detailsId) . '</td>';
        $html .= '<td style="' . $fixed . ' text-align: center;"><button type="button" data-remote-queue-action="restart"'
            . ($enabled && $entry['retryable'] ? '' : ' disabled data-remote-queue-disabled')
            . ' title="' . $retryLabel . '" aria-label="' . $retryLabel . '" style="min-width: 2rem; min-height: 2rem;">'
            . '<span class="fa fa-rotate-right" aria-hidden="true"></span></button></td>';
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
function formatQueueError(string $error, string $detailsId): string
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
        $cause = mb_strcut($cause, 0, 87, 'UTF-8') . '...';
    }

    if ($cause === $error) {
        return htmlspecialchars($error);
    }

    return '<details data-queue-entry="' . htmlspecialchars($detailsId) . '"><summary style="cursor: pointer;">' . htmlspecialchars($cause) . '</summary>'
        . '<div style="margin-top: 0.25rem; font-size: 0.85em; word-break: break-all; color: #6b7280;">' . htmlspecialchars($error) . '</div>'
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
    $lines[] = 'Operating system: ' . (PHP_OS_FAMILY === 'Darwin' ? 'macOS' : PHP_OS_FAMILY);
    $lines[] = 'PHP version:      ' . PHP_VERSION;
    $lines[] = 'Request URL:      ' . PathUtility::getPublicPath('', true);
    $lines[] = '';
    $lines[] = 'Network interfaces (addresses to reach this machine, e.g. via SSH/VNC):';
    $lines[] = '';
    $html = htmlspecialchars(implode("\r\n", $lines)) . "\r\n";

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
        $html .= htmlspecialchars(implode("\r\n", $block)) . "\r\n";

        foreach ($interface['addresses'] as $address) {
            $line = str_pad($address['family'] . ':', 6) . '  ' . $address['address'];
            if ($address['network'] !== null) {
                $line .= '   (network: ' . $address['network'] . ')';
            }
            $html .= htmlspecialchars($line, ENT_QUOTES) . "\r\n";

            if ($interface['up']) {
                $host = $address['family'] === 'IPv6' ? '[' . $address['address'] . ']' : $address['address'];
                $url = $scheme . '://' . $host . $portSuffix . $basePath;
                $html .= htmlspecialchars('Direct URL (requires network access to this interface): ' . $url) . "\r\n";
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
    $sensitiveKeys = ['password', 'passphrase', 'private_key', 'pin', 'username', 'api_key', 'secret'];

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

function getCupsStatusHtml(): string
{
    $output = [];
    $code = 0;
    if (function_exists('exec')) {
        exec('LC_ALL=C /usr/bin/lpstat -p -d 2>&1', $output, $code);
    }
    $rawStatus = implode("\n", $output);
    $disabled = $code === 0 ? PrintManagerService::parseCupsPrinters($output)['disabled'] : [];

    $html = '<h2 class="center">CUPS</h2>' . "\r\n";
    if (!empty($disabled)) {
        $html .= '<div class="cups-actions" style="margin: 0.5rem 0;">';
        foreach ($disabled as $printer) {
            $safe = htmlspecialchars($printer, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $html .= '<button type="button" class="cups-enable-btn" data-printer="' . $safe . '" style="margin-right: 0.5rem; padding: 0.35rem 0.75rem; background: #2563eb; color: #fff; border-radius: 0.375rem; cursor: pointer;">Reset / Enable ' . $safe . '</button>';
        }
        $html .= '</div>' . "\r\n";
    }
    $html .= '<div class="cups-feedback" style="color: #dc2626; margin: 0.25rem 0;"></div>' . "\r\n";
    $html .= '<h3>Status (lpstat -p -d)</h3>' . "\r\n";
    $html .= htmlspecialchars($rawStatus !== '' ? $rawStatus : 'No output from lpstat.', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . "\r\n\r\n";

    $logFile = '/var/log/cups/error_log';
    $html .= '<h3>Error Log (' . htmlspecialchars($logFile, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ')</h3>' . "\r\n";
    if (!file_exists($logFile)) {
        $html .= 'Log file does not exist.';
    } else {
        $logResult = PrintManagerService::readCupsErrorLog($logFile, 50, 65536);
        if (!$logResult['readable']) {
            $html .= 'Not readable by web server user (install /usr/local/sbin/photobooth-cups-log via install-photobooth.sh).';
        } else {
            $tail = $logResult['content'];
            $html .= htmlspecialchars($tail !== '' ? $tail : 'Log is empty.', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
    }

    return $html;
}

function enableCupsPrinter(string $printer): string|false
{
    $result = PrintManagerService::enableCupsPrinter($printer);
    if (!$result['success']) {
        http_response_code($result['status']);
        return json_encode(['error' => $result['error']]);
    }

    return getCupsStatusHtml();
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'cupsenable') {
    checkCsrfOrFail($_POST);
    echo enableCupsPrinter((string) ($_POST['printer'] ?? ''));
} elseif (!empty($_GET['content'])) {
    echo handleDebugPanel($_GET['content'], $config);
}
