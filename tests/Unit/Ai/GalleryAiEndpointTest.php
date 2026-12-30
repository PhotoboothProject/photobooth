<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Ai;

use PHPUnit\Framework\TestCase;
use Photobooth\Service\ConfigurationService;
use Photobooth\Utility\PathUtility;

final class GalleryAiEndpointTest extends TestCase
{
    private string $root;
    private string $routerPath;
    private string $baseUrl;
    /** @var resource|null */
    private $server = null;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/pb_gallery_ai_ep_' . bin2hex(random_bytes(5));
        foreach (['config', 'data/tmp', 'resources/lang'] as $dir) {
            mkdir($this->root . '/' . $dir, 0o775, true);
        }
        copy(dirname(__DIR__, 3) . '/package.json', $this->root . '/package.json');
        copy(dirname(__DIR__, 3) . '/resources/lang/en.json', $this->root . '/resources/lang/en.json');

        $this->writeConfig(true, true);
        file_put_contents($this->root . '/data/tmp/20261225_001100.jpg', 'original');

        $repoRoot = dirname(__DIR__, 3);
        $this->routerPath = $this->root . '/router.php';
        $router = sprintf(
            <<<'PHP'
                <?php
                declare(strict_types=1);
                $repoRoot = %s;
                $testRoot = %s;
                require_once $repoRoot . '/vendor/autoload.php';
                \Photobooth\Utility\PathUtility::$rootPathCache = rtrim($testRoot, '/\\') . DIRECTORY_SEPARATOR;
                $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
                if ($path !== '/api/galleryAi.php') {
                    http_response_code(404);
                    echo 'Not found';
                    exit;
                }
                $target = $repoRoot . $path;
                chdir(dirname($target));
                require $target;
                PHP,
            var_export($repoRoot, true),
            var_export($this->root, true),
        );
        file_put_contents($this->routerPath, $router);

        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket === false) {
            self::markTestSkipped('Could not bind local port: ' . $errstr);
        }
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($address, (int) strrpos($address, ':') + 1);
        $this->baseUrl = 'http://127.0.0.1:' . $port;

        $cmd = [PHP_BINARY, '-S', '127.0.0.1:' . $port, $this->routerPath];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'],
            2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'],
        ];
        $proc = proc_open($cmd, $descriptors, $pipes, $repoRoot, null, ['bypass_shell' => true]);
        if (!is_resource($proc)) {
            self::fail('Could not start PHP built-in server.');
        }
        fclose($pipes[0]);
        $this->server = $proc;

        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $res = $this->httpRequest('GET', '/api/galleryAi.php');
            if ($res['status'] !== 0) {
                return;
            }
            usleep(50_000);
        }
        self::fail('PHP built-in server did not become ready.');
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
        if (!is_dir($this->root)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($this->root);
    }

    public function testMethodNotAllowed(): void
    {
        $res = $this->httpRequest('POST', '/api/galleryAi.php?file=20261225_001100.jpg');
        self::assertSame(405, $res['status'], $res['raw']);
        self::assertSame(['ok' => false, 'errorCode' => 'METHOD_NOT_ALLOWED'], $res['json']);
    }

    public function testDisabledReturnsDisabledPayload(): void
    {
        $this->writeConfig(true, false);
        $res = $this->httpRequest('GET', '/api/galleryAi.php?file=20261225_001100.jpg');
        self::assertSame(200, $res['status'], $res['raw']);
        self::assertSame([
            'ok' => true,
            'enabled' => false,
            'available' => false,
            'originalFile' => null,
            'sourceStyle' => 'photo',
        ], $res['json']);

        $this->writeConfig(false, true);
        $resAiOff = $this->httpRequest('GET', '/api/galleryAi.php?file=20261225_001100.jpg');
        self::assertSame(200, $resAiOff['status'], $resAiOff['raw']);
        self::assertFalse($resAiOff['json']['enabled']);
        self::assertFalse($resAiOff['json']['available']);
    }

    public function testMissingAndEmptyFileReturn400(): void
    {
        $missing = $this->httpRequest('GET', '/api/galleryAi.php');
        self::assertSame(400, $missing['status'], $missing['raw']);
        self::assertSame(['ok' => false, 'errorCode' => 'INVALID_FILE'], $missing['json']);

        $empty = $this->httpRequest('GET', '/api/galleryAi.php?file=%20%20');
        self::assertSame(400, $empty['status'], $empty['raw']);
        self::assertSame(['ok' => false, 'errorCode' => 'INVALID_FILE'], $empty['json']);
    }

    public function testValidAndMissingOriginalResolution(): void
    {
        $direct = $this->httpRequest('GET', '/api/galleryAi.php?file=20261225_001100.jpg');
        self::assertSame(200, $direct['status'], $direct['raw']);
        self::assertSame([
            'ok' => true,
            'enabled' => true,
            'available' => true,
            'originalFile' => '20261225_001100.jpg',
            'sourceStyle' => 'photo',
        ], $direct['json']);

        $aiDerived = $this->httpRequest('GET', '/api/galleryAi.php?file=20261225_001100_ai_western.jpg');
        self::assertSame(200, $aiDerived['status'], $aiDerived['raw']);
        self::assertSame([
            'ok' => true,
            'enabled' => true,
            'available' => true,
            'originalFile' => '20261225_001100.jpg',
            'sourceStyle' => 'photo',
        ], $aiDerived['json']);

        $missingOrig = $this->httpRequest('GET', '/api/galleryAi.php?file=nonexistent.jpg');
        self::assertSame(200, $missingOrig['status'], $missingOrig['raw']);
        self::assertSame([
            'ok' => true,
            'enabled' => true,
            'available' => false,
            'originalFile' => null,
            'sourceStyle' => 'photo',
        ], $missingOrig['json']);
    }

    private function writeConfig(bool $aiEnabled, bool $galleryButton): void
    {
        $oldRoot = PathUtility::$rootPathCache;
        $oldConfig = $GLOBALS[ConfigurationService::class] ?? null;
        PathUtility::$rootPathCache = $this->root . DIRECTORY_SEPARATOR;
        unset($GLOBALS[ConfigurationService::class]);
        try {
            $configService = new ConfigurationService();
            $cfg = $configService->getProcessedConfiguration();
            $cfg['login']['enabled'] = false;
            $cfg['protect']['index'] = false;
            $cfg['ai']['enabled'] = $aiEnabled;
            $cfg['ai']['gallery_button'] = $galleryButton;
            $configService->update($cfg, $configService->getConfigurationRevision());
        } finally {
            PathUtility::$rootPathCache = $oldRoot;
            if ($oldConfig === null) {
                unset($GLOBALS[ConfigurationService::class]);
            } else {
                $GLOBALS[ConfigurationService::class] = $oldConfig;
            }
        }
    }

    /**
     * @return array{status: int, json: array<string, mixed>, raw: string}
     */
    private function httpRequest(string $method, string $path): array
    {
        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => "Connection: close\r\n",
                'ignore_errors' => true,
                'timeout' => 5,
            ],
        ]);
        $raw = @file_get_contents($this->baseUrl . $path, false, $context);
        $responseHeaders = http_get_last_response_headers() ?? [];
        $status = 0;
        foreach ($responseHeaders as $line) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $line, $m) === 1) {
                $status = (int) $m[1];
            }
        }
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return [
            'status' => $status,
            'json' => is_array($decoded) ? $decoded : [],
            'raw' => is_string($raw) ? $raw : '',
        ];
    }
}
