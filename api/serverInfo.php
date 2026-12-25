<?php

/** @var array $config */

require_once __DIR__ . '/../admin/admin_boot.php';

use Photobooth\Service\PrintManagerService;
use Photobooth\Utility\Environment;
use Photobooth\Utility\PathUtility;

header('Content-Type: application/json');

function handleDebugPanel(string $content, array $config): string|false
{
    switch ($content) {
        case 'nav-devlog':
            return readFileContents(PathUtility::getAbsolutePath('var/log/main.log'));
        case 'nav-remotebuzzerlog':
            return readFileContents(PathUtility::getAbsolutePath('var/log/remotebuzzer.log'));
        case 'nav-synctodrivelog':
            return readFileContents(PathUtility::getAbsolutePath('var/log/synctodrive.log'));
        case 'nav-remotestoragelog':
            return readFileContents(PathUtility::getAbsolutePath('var/log/remotestorage.log'));
        case 'nav-rembglog':
            return readFileContents(PathUtility::getAbsolutePath('var/log/rembg.log'));
        case 'nav-myconfig':
            return json_encode(maskedConfig($config), JSON_PRETTY_PRINT);
        case 'nav-serverprocesses':
            return getServerProcessesHtml();
        case 'nav-cupslog':
            if (!Environment::isLinux() || !function_exists('shell_exec')) {
                http_response_code(400);
                return json_encode(['error' => 'CUPS status is only available on Linux']);
            }
            return getCupsStatusHtml();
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

function tailFileLines(string $filePath, int $maxLines = 50, int $maxBytes = 65536): string
{
    $handle = @fopen($filePath, 'rb');
    if ($handle === false) {
        return '';
    }
    try {
        fseek($handle, 0, SEEK_END);
        $size = ftell($handle);
        if ($size === false || $size <= 0) {
            return '';
        }
        $offset = max(0, $size - $maxBytes);
        fseek($handle, $offset, SEEK_SET);
        $data = fread($handle, $size - $offset);
        if ($data === false || $data === '') {
            return '';
        }
        $lines = preg_split('/\r?\n/', rtrim($data, "\r\n")) ?: [];
        if ($offset > 0 && count($lines) > 1) {
            array_shift($lines);
        }
        return implode("\n", array_slice($lines, -$maxLines));
    } finally {
        fclose($handle);
    }
}

function getCupsStatusHtml(): string
{
    $output = [];
    $code = 0;
    if (function_exists('exec')) {
        exec('LC_ALL=C /usr/bin/lpstat -p -d 2>&1', $output, $code);
    }
    $rawStatus = implode("\n", $output);
    $disabled = [];
    if ($code === 0) {
        foreach ($output as $line) {
            if (preg_match('/^printer\s+([A-Za-z0-9_][A-Za-z0-9_.-]*)\s+disabled\b/', $line, $m)) {
                $disabled[] = $m[1];
            }
        }
    }

    $html = '<h2 class="center">CUPS</h2>' . "\r\n";
    if (!empty($disabled)) {
        $html .= '<div class="cups-actions" style="margin: 0.5rem 0;">';
        foreach ($disabled as $printer) {
            $safe = htmlspecialchars($printer, ENT_QUOTES);
            $html .= '<button type="button" class="cups-enable-btn" data-printer="' . $safe . '" style="margin-right: 0.5rem; padding: 0.35rem 0.75rem; background: #2563eb; color: #fff; border-radius: 0.375rem; cursor: pointer;">Reset / Enable ' . $safe . '</button>';
        }
        $html .= '</div>' . "\r\n";
    }
    $html .= '<div class="cups-feedback" style="color: #dc2626; margin: 0.25rem 0;"></div>' . "\r\n";
    $html .= '<h3>Status (lpstat -p -d)</h3>' . "\r\n";
    $html .= htmlspecialchars($rawStatus !== '' ? $rawStatus : 'No output from lpstat.', ENT_QUOTES) . "\r\n\r\n";

    $logFile = '/var/log/cups/error_log';
    $html .= '<h3>Error Log (' . htmlspecialchars($logFile, ENT_QUOTES) . ')</h3>' . "\r\n";
    if (!file_exists($logFile)) {
        $html .= 'Log file does not exist.';
    } elseif (!is_readable($logFile)) {
        $html .= 'Not readable by web server user (add www-data to group adm).';
    } else {
        $tail = tailFileLines($logFile, 50, 65536);
        $html .= htmlspecialchars($tail !== '' ? $tail : 'Log is empty.', ENT_QUOTES);
    }

    return $html;
}

function enableCupsPrinter(string $printer): string|false
{
    if (!Environment::isLinux() || !function_exists('exec')) {
        http_response_code(400);
        return json_encode(['error' => 'CUPS control is only available on Linux']);
    }

    if (!preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]*$/', $printer)) {
        http_response_code(400);
        return json_encode(['error' => 'Invalid printer name']);
    }

    $output = [];
    $listCode = 0;
    exec('LC_ALL=C /usr/bin/lpstat -p 2>/dev/null', $output, $listCode);
    $allowed = [];
    if ($listCode === 0) {
        foreach ($output as $line) {
            if (preg_match('/^printer\s+([A-Za-z0-9_][A-Za-z0-9_.-]*)\b/', $line, $m)) {
                $allowed[] = $m[1];
            }
        }
    }
    if (!in_array($printer, $allowed, true)) {
        http_response_code(400);
        return json_encode(['error' => 'Unknown printer']);
    }

    $arg = escapeshellarg($printer);
    $directOut = [];
    $code = 0;
    exec('/usr/sbin/cupsenable -- ' . $arg . ' 2>&1', $directOut, $code);
    $sudoOut = [];
    if ($code !== 0) {
        exec('sudo -n /usr/sbin/cupsenable -- ' . $arg . ' 2>&1', $sudoOut, $code);
    }

    $html = getCupsStatusHtml();
    if ($code !== 0) {
        $errors = array_filter([
            implode("\n", $directOut),
            implode("\n", $sudoOut),
        ]);
        $msg = htmlspecialchars(!empty($errors) ? implode(' | ', $errors) : 'cupsenable failed', ENT_QUOTES);
        $html = '<div class="cups-feedback" style="color: #dc2626; margin-bottom: 0.5rem;">Failed: ' . $msg . '</div>' . $html;
    }

    return $html;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'cupsenable') {
    checkCsrfOrFail($_POST);
    echo enableCupsPrinter((string) ($_POST['printer'] ?? ''));
} elseif (!empty($_GET['content'])) {
    echo handleDebugPanel($_GET['content'], $config);
}
