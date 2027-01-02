<?php

declare(strict_types=1);

use Photobooth\Enum\FolderEnum;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\LoggerService;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\QrCodeUtility;

require_once dirname(__DIR__) . '/lib/boot.php';

header('Content-Type: application/json');

function respondJson(int $statusCode, array $payload): never
{
    http_response_code($statusCode);
    echo json_encode($payload);
    exit;
}

function hasControlChars(string $value): bool
{
    return preg_match('/[\r\n\0]/', $value) === 1;
}

function resolvePythonBinary(): ?string
{
    foreach (['/usr/bin/python3', '/usr/local/bin/python3'] as $candidate) {
        if (is_file($candidate) && is_executable($candidate)) {
            return $candidate;
        }
    }

    $lookup = PHP_OS_FAMILY === 'Windows' ? 'where python 2>NUL' : 'command -v python3 2>/dev/null';
    $output = [];
    $code = 1;
    exec($lookup, $output, $code);
    if ($code === 0 && !empty($output)) {
        $found = trim((string)$output[0]);
        if ($found !== '' && !hasControlChars($found)) {
            return $found;
        }
    }

    return null;
}

function hasPosixBinary(string $binary): bool
{
    if (PHP_OS_FAMILY === 'Windows') {
        return false;
    }
    $output = [];
    $code = 1;
    exec('command -v ' . escapeshellarg($binary) . ' 2>/dev/null', $output, $code);
    return $code === 0 && !empty($output);
}

/**
 * @return array{exit_code:int,stdout:string,stderr:string}
 */
function runPythonWithJsonStdin(string $python, string $script, array $payload): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $pipes = [];
    $process = proc_open([$python, $script], $descriptors, $pipes, dirname($script));
    if (!is_resource($process)) {
        return ['exit_code' => -1, 'stdout' => '', 'stderr' => 'Failed to start process'];
    }

    $jsonPayload = json_encode($payload, JSON_UNESCAPED_SLASHES);
    if (is_string($jsonPayload)) {
        fwrite($pipes[0], $jsonPayload);
    }
    fclose($pipes[0]);

    $stdout = (string)stream_get_contents($pipes[1]);
    $stderr = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    $exitCode = proc_close($process);

    return [
        'exit_code' => $exitCode,
        'stdout' => $stdout,
        'stderr' => $stderr,
    ];
}

function ensurePrivateRunDir(string $runDir): bool
{
    if (!is_dir($runDir) && !@mkdir($runDir, 0700, true) && !is_dir($runDir)) {
        return false;
    }
    @chmod($runDir, 0700);
    $htaccessFile = dirname($runDir, 2) . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($htaccessFile)) {
        @file_put_contents($htaccessFile, "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n");
    }
    return is_writable($runDir);
}

function writeJobAtomically(string $runDir, string $jobFile, string $lockFile, array $job): bool
{
    $lockHandle = @fopen($lockFile, 'c+');
    if ($lockHandle === false) {
        return false;
    }

    try {
        if (!flock($lockHandle, LOCK_EX)) {
            return false;
        }
        $tmpFile = $runDir . DIRECTORY_SEPARATOR . '.job_' . bin2hex(random_bytes(8)) . '.tmp';
        $encoded = json_encode($job, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (!is_string($encoded) || file_put_contents($tmpFile, $encoded, LOCK_EX) === false) {
            @unlink($tmpFile);
            return false;
        }
        @chmod($tmpFile, 0600);
        if (!@rename($tmpFile, $jobFile)) {
            @unlink($tmpFile);
            return false;
        }
        return true;
    } finally {
        flock($lockHandle, LOCK_UN);
        fclose($lockHandle);
    }
}

$logger = LoggerService::getInstance()->getLogger('main');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    respondJson(405, ['status' => 'error', 'error' => 'Method not allowed']);
}

if (empty($_SESSION['csrf'])) {
    respondJson(403, ['status' => 'error', 'error' => 'Invalid CSRF token']);
}
checkCsrfOrFail($_POST);
session_write_close();

try {
    $config = ConfigurationService::getInstance()->getConfiguration();

    if (empty($config['payments']['enabled'])) {
        respondJson(200, [
            'status' => 'disabled',
            'error' => 'Payment system disabled',
        ]);
    }

    $provider = trim((string)($config['payments']['provider'] ?? 'none'));
    if ($provider !== 'sumup') {
        respondJson(500, ['status' => 'error', 'error' => 'Payment provider is not SumUp']);
    }

    $displayMode = trim((string)($config['payments']['display_mode'] ?? 'solo'));
    if (!in_array($displayMode, ['solo', 'qr', 'both'], true)) {
        respondJson(500, ['status' => 'error', 'error' => 'Invalid payment display mode']);
    }

    $rawFilename = trim((string)($_POST['filename'] ?? ''));
    $filename = basename($rawFilename);
    if ($filename === '' || $filename !== $rawFilename || str_contains($filename, '..') || preg_match('/^[A-Za-z0-9._-]+$/', $filename) !== 1) {
        respondJson(400, ['status' => 'error', 'error' => 'Invalid filename']);
    }

    $sourceFile = FolderEnum::IMAGES->absolute() . DIRECTORY_SEPARATOR . $filename;
    if (!is_file($sourceFile)) {
        respondJson(404, ['status' => 'error', 'error' => 'Image file not found']);
    }

    $maxCopies = max(1, min(100, (int)($config['print']['max_multi'] ?? 1)));
    $copies = max(1, min($maxCopies, (int)($_POST['copies'] ?? 1)));

    $amountCents = (int)($config['payments']['price_cents'] ?? 0);
    if ($amountCents < 1 || $amountCents > 100000) {
        respondJson(500, ['status' => 'error', 'error' => 'Configured price is invalid']);
    }

    $timeoutSeconds = max(10, min(300, (int)($config['payments']['timeout'] ?? 60)));
    $webhookUrl = rtrim(trim((string)($config['payments']['webhook_url'] ?? '')), '/');
    $merchantCode = trim((string)($config['payments']['sumup']['merchant_code'] ?? ''));
    $readerId = trim((string)($config['payments']['sumup']['reader_id'] ?? ''));
    $affiliateKey = trim((string)($config['payments']['sumup']['affiliate_key'] ?? ''));
    $tokenFile = trim((string)($config['payments']['sumup']['token_file'] ?? 'config/sumup_token.txt'));

    if ($merchantCode === '' || hasControlChars($merchantCode)) {
        respondJson(500, ['status' => 'error', 'error' => 'SumUp Merchant Code missing or invalid']);
    }
    if (hasControlChars($tokenFile)) {
        respondJson(500, ['status' => 'error', 'error' => 'SumUp token file path is invalid']);
    }

    $python = resolvePythonBinary();
    if ($python === null) {
        respondJson(500, ['status' => 'error', 'error' => 'Python 3 executable not found']);
    }

    $soloScript = PathUtility::getAbsolutePath('api/sumup_solo.py');
    $checkoutScript = PathUtility::getAbsolutePath('api/create_checkout.py');
    $printScript = PathUtility::getAbsolutePath('api/sumup_print_wrapper.php');
    $runDir = PathUtility::getAbsolutePath('var/run/payments');
    $jobFile = $runDir . DIRECTORY_SEPARATOR . 'current_print.json';
    $lockFile = $runDir . DIRECTORY_SEPARATOR . 'current_print.lock';
    $soloLogFile = $runDir . DIRECTORY_SEPARATOR . 'solo.log';

    $logger->info('startPaymentPrint requested', [
        'filename' => $filename,
        'copies' => $copies,
        'provider' => $provider,
        'display_mode' => $displayMode,
        'amount_cents' => $amountCents,
        'affiliate_key_present' => $affiliateKey !== '',
    ]);

    if ($displayMode === 'solo') {
        if ($readerId === '' || hasControlChars($readerId) || $affiliateKey === '' || hasControlChars($affiliateKey)) {
            respondJson(500, ['status' => 'error', 'error' => 'SumUp terminal credentials missing']);
        }
        if (!is_file($soloScript)) {
            respondJson(500, ['status' => 'error', 'error' => 'sumup_solo.py not found']);
        }

        if (!ensurePrivateRunDir($runDir)) {
            respondJson(500, ['status' => 'error', 'error' => 'Payment runtime directory is not writable']);
        }

        $jobId = bin2hex(random_bytes(16));
        $now = time();
        $job = [
            'job_id' => $jobId,
            'checkout_id' => '',
            'mode' => 'solo',
            'filename' => $filename,
            'copies' => $copies,
            'amount_cents' => $amountCents,
            'currency' => 'EUR',
            'paid' => false,
            'printed' => false,
            'payment_status' => 'pending',
            'qr_status' => 'unused',
            'solo_status' => 'pending',
            'created_at' => date('c', $now),
            'expires_at' => $now + $timeoutSeconds + 15,
        ];
        if (!writeJobAtomically($runDir, $jobFile, $lockFile, $job)) {
            respondJson(500, ['status' => 'error', 'error' => 'Failed to persist payment job']);
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit($timeoutSeconds + 30);
        }

        $result = runPythonWithJsonStdin($python, $soloScript, [
            'merchant_code' => $merchantCode,
            'reader_id' => $readerId,
            'affiliate_key' => $affiliateKey,
            'amount_cents' => $amountCents,
            'currency' => 'EUR',
            'timeout_seconds' => $timeoutSeconds,
            'token_file' => $tokenFile,
            'job_id' => $jobId,
            'job_file' => $jobFile,
            'lock_file' => $lockFile,
            'print_script' => $printScript,
        ]);

        if ($result['exit_code'] === 0) {
            respondJson(200, ['status' => 'success']);
        }

        $logger->warning('SumUp solo payment did not succeed', ['exit_code' => $result['exit_code']]);
        if ($result['exit_code'] === 2) {
            respondJson(200, ['status' => 'expired', 'error' => 'Payment timed out']);
        }
        respondJson(200, ['status' => 'error', 'error' => 'Payment failed or was cancelled']);
    }

    if ($webhookUrl === '' || hasControlChars($webhookUrl) || filter_var($webhookUrl, FILTER_VALIDATE_URL) === false || parse_url($webhookUrl, PHP_URL_SCHEME) !== 'https') {
        respondJson(500, ['status' => 'error', 'error' => 'Valid HTTPS webhook URL required']);
    }
    if (!is_file($checkoutScript)) {
        respondJson(500, ['status' => 'error', 'error' => 'create_checkout.py not found']);
    }
    if (!ensurePrivateRunDir($runDir)) {
        respondJson(500, ['status' => 'error', 'error' => 'Payment runtime directory is not writable']);
    }

    $returnUrl = $webhookUrl . '/sumup/webhook';
    $checkoutResult = runPythonWithJsonStdin($python, $checkoutScript, [
        'merchant_code' => $merchantCode,
        'amount_cents' => $amountCents,
        'currency' => 'EUR',
        'return_url' => $returnUrl,
        'token_file' => $tokenFile,
    ]);

    $checkoutData = json_decode(trim($checkoutResult['stdout']), true);
    $checkoutId = is_array($checkoutData) ? trim((string)($checkoutData['id'] ?? '')) : '';
    $paymentUrl = is_array($checkoutData) ? trim((string)($checkoutData['hosted_checkout_url'] ?? '')) : '';

    if (
        $checkoutResult['exit_code'] !== 0
        || $checkoutId === ''
        || $paymentUrl === ''
        || parse_url($paymentUrl, PHP_URL_SCHEME) !== 'https'
    ) {
        $logger->error('SumUp QR checkout creation failed', ['exit_code' => $checkoutResult['exit_code']]);
        respondJson(500, ['status' => 'error', 'error' => 'Could not create QR payment link']);
    }

    $qrDataUri = QrCodeUtility::create($paymentUrl)->getDataUri();
    $jobId = bin2hex(random_bytes(16));
    $now = time();
    $job = [
        'job_id' => $jobId,
        'checkout_id' => $checkoutId,
        'mode' => $displayMode,
        'filename' => $filename,
        'copies' => $copies,
        'amount_cents' => $amountCents,
        'currency' => 'EUR',
        'paid' => false,
        'printed' => false,
        'payment_status' => 'pending',
        'qr_status' => 'pending',
        'solo_status' => $displayMode === 'both' ? 'pending' : 'unused',
        'created_at' => date('c', $now),
        'expires_at' => $now + $timeoutSeconds + 15,
    ];

    if (!writeJobAtomically($runDir, $jobFile, $lockFile, $job)) {
        respondJson(500, ['status' => 'error', 'error' => 'Failed to persist payment job']);
    }

    if ($displayMode === 'qr') {
        respondJson(200, [
            'status' => 'qr',
            'job_id' => $jobId,
            'qr_data_uri' => $qrDataUri,
        ]);
    }

    if ($readerId === '' || hasControlChars($readerId) || $affiliateKey === '' || hasControlChars($affiliateKey)) {
        respondJson(500, ['status' => 'error', 'error' => 'SumUp terminal credentials missing']);
    }
    if (!is_file($soloScript)) {
        respondJson(500, ['status' => 'error', 'error' => 'sumup_solo.py not found']);
    }
    if (!hasPosixBinary('nohup')) {
        respondJson(500, ['status' => 'error', 'error' => 'nohup binary not available for background terminal mode']);
    }

    $tmpConfig = $runDir . DIRECTORY_SEPARATOR . 'solo_' . $jobId . '.json';
    $tmpConfigStaging = $runDir . DIRECTORY_SEPARATOR . '.solo_' . bin2hex(random_bytes(8)) . '.tmp';
    $tmpPayload = json_encode([
        'merchant_code' => $merchantCode,
        'reader_id' => $readerId,
        'affiliate_key' => $affiliateKey,
        'amount_cents' => $amountCents,
        'currency' => 'EUR',
        'timeout_seconds' => $timeoutSeconds,
        'token_file' => $tokenFile,
        'job_id' => $jobId,
        'job_file' => $jobFile,
        'lock_file' => $lockFile,
        'print_script' => $printScript,
    ], JSON_UNESCAPED_SLASHES);

    $oldUmask = umask(0077);
    $wroteStaging = is_string($tmpPayload) && file_put_contents($tmpConfigStaging, $tmpPayload, LOCK_EX) !== false;
    umask($oldUmask);
    if (!$wroteStaging) {
        @unlink($tmpConfigStaging);
        respondJson(500, ['status' => 'error', 'error' => 'Failed to prepare terminal job']);
    }
    @chmod($tmpConfigStaging, 0600);
    if (!@rename($tmpConfigStaging, $tmpConfig)) {
        @unlink($tmpConfigStaging);
        respondJson(500, ['status' => 'error', 'error' => 'Failed to prepare terminal job']);
    }
    if (!is_file($soloLogFile)) {
        @touch($soloLogFile);
    }
    @chmod($soloLogFile, 0600);

    $launchCmd = 'nohup ' .
        escapeshellarg($python) . ' ' .
        escapeshellarg($soloScript) . ' --job-config ' .
        escapeshellarg($tmpConfig) .
        ' >> ' . escapeshellarg($soloLogFile) . ' 2>&1 </dev/null &';

    $launchOut = [];
    $launchCode = 1;
    exec('sh -c ' . escapeshellarg($launchCmd), $launchOut, $launchCode);
    if ($launchCode !== 0) {
        @unlink($tmpConfig);
        $logger->error('Failed to start background SumUp Solo worker', ['exit_code' => $launchCode]);
        respondJson(500, ['status' => 'error', 'error' => 'Failed to start terminal payment worker']);
    }

    respondJson(200, [
        'status' => 'both',
        'job_id' => $jobId,
        'qr_data_uri' => $qrDataUri,
    ]);
} catch (\Throwable $e) {
    $logger->error('startPaymentPrint exception', ['message' => $e->getMessage()]);
    respondJson(500, ['status' => 'error', 'error' => 'Internal payment error']);
}
