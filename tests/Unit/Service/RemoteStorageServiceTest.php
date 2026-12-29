<?php

namespace Photobooth\Tests\Unit\Service;

use League\Flysystem\FilesystemAdapter;
use League\Flysystem\Ftp\UnableToConnectToFtpHost;
use League\Flysystem\PhpseclibV3\UnableToAuthenticate;
use League\Flysystem\PhpseclibV3\UnableToConnectToSftpHost;
use League\Flysystem\PhpseclibV3\UnableToLoadPrivateKey;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToWriteFile;
use phpseclib3\Exception\ConnectionClosedException;
use phpseclib3\Exception\TimeoutException;
use Photobooth\Configuration\Section\FtpConfiguration;
use Photobooth\Enum\RemoteStorageTypeEnum;
use Photobooth\Logger\NamedLogger;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\LanguageService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\RemoteStorageService;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;

final class RemoteStorageServiceTest extends TestCase
{
    private string $baseDir;
    private string $root;
    private string $siblingDir;
    private ?string $originalRoot;
    private array $services = [];

    protected function setUp(): void
    {
        $this->originalRoot = PathUtility::$rootPathCache;
        $this->baseDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'photobooth-remote-service-' . bin2hex(random_bytes(6));
        $this->root = $this->baseDir . DIRECTORY_SEPARATOR . 'app';
        $this->siblingDir = $this->baseDir . DIRECTORY_SEPARATOR . 'app-evil';
        mkdir($this->root, 0700, true);
        mkdir($this->siblingDir, 0700, true);
        PathUtility::$rootPathCache = $this->root . DIRECTORY_SEPARATOR;

        foreach ([ConfigurationService::class, LanguageService::class, LoggerService::class, RemoteStorageService::class] as $class) {
            $this->services[$class] = $GLOBALS[$class] ?? null;
            unset($GLOBALS[$class]);
        }

        $logger = $this->createMock(NamedLogger::class);
        $loggerService = $this->createMock(LoggerService::class);
        $loggerService->method('getLogger')->willReturn($logger);
        $GLOBALS[LoggerService::class] = $loggerService;

        $languageService = $this->createMock(LanguageService::class);
        $languageService->method('translate')->willReturnArgument(0);
        $GLOBALS[LanguageService::class] = $languageService;
    }

    protected function tearDown(): void
    {
        foreach ($this->services as $class => $service) {
            if ($service === null) {
                unset($GLOBALS[$class]);
            } else {
                $GLOBALS[$class] = $service;
            }
        }
        PathUtility::$rootPathCache = $this->originalRoot;
        (new Filesystem())->remove($this->baseDir);
    }

    #[DataProvider('traversalOverrideProvider')]
    public function testCreateWebpageRejectsOverrideOutsideRoot(string $relativeTarget, string $filePathKey): void
    {
        $templatePath = $this->root . DIRECTORY_SEPARATOR . 'template.php';
        file_put_contents($templatePath, '<?php echo "ok";');

        $outsideOverride = $filePathKey === 'sibling'
            ? $this->siblingDir . DIRECTORY_SEPARATOR . 'override.php'
            : $this->baseDir . DIRECTORY_SEPARATOR . 'override.php';
        file_put_contents($outsideOverride, '<?php return ["meta" => ["sitename" => "Pwned"]];');

        $written = [];
        $adapter = $this->createMock(FilesystemAdapter::class);
        $adapter->method('fileExists')->willReturn(false);
        $adapter->method('write')->willReturnCallback(static function (string $path, string $contents) use (&$written): void {
            $written[$path] = $contents;
        });

        $ftpConfig = $this->ftpConfig([
            'template_location' => 'template.php',
            'template_config_location' => $relativeTarget,
        ]);
        $this->setConfiguration($ftpConfig);

        $service = $this->makeService($ftpConfig, $adapter);
        $service->createWebpage();

        self::assertArrayHasKey('gallery/config.inc.php', $written);
        self::assertStringContainsString("'sitename' => 'Photobooth'", $written['gallery/config.inc.php']);
        self::assertStringContainsString("'--button-font-color' => '#222222'", $written['gallery/config.inc.php']);
        self::assertStringNotContainsString('Pwned', $written['gallery/config.inc.php']);
    }

    public static function traversalOverrideProvider(): iterable
    {
        yield 'parent directory traversal' => ['../override.php', 'parent'];
        yield 'sibling directory prefix collision' => ['../app-evil/override.php', 'sibling'];
    }

    public function testCreateWebpageAllowsOverrideInsideRoot(): void
    {
        file_put_contents($this->root . DIRECTORY_SEPARATOR . 'template.php', '<?php echo "ok";');
        file_put_contents($this->root . DIRECTORY_SEPARATOR . 'override.php', '<?php return ["meta" => ["sitename" => "Custom"]];');

        $written = [];
        $adapter = $this->createMock(FilesystemAdapter::class);
        $adapter->method('fileExists')->willReturn(false);
        $adapter->method('write')->willReturnCallback(static function (string $path, string $contents) use (&$written): void {
            $written[$path] = $contents;
        });

        $ftpConfig = $this->ftpConfig([
            'template_location' => 'template.php',
            'template_config_location' => 'override.php',
        ]);
        $this->setConfiguration($ftpConfig);

        $service = $this->makeService($ftpConfig, $adapter);
        $service->createWebpage();

        self::assertArrayHasKey('gallery/config.inc.php', $written);
        self::assertStringContainsString("'sitename' => 'Custom'", $written['gallery/config.inc.php']);
    }

    #[DataProvider('connectionFailureProvider')]
    public function testIsConnectionFailureDetectsConnectionExceptions(Throwable $error, bool $expected): void
    {
        $adapter = $this->createMock(FilesystemAdapter::class);
        $adapter->method('directoryExists')->willReturn(true);

        $service = $this->makeService($this->ftpConfig(), $adapter);
        self::assertSame($expected, $service->isConnectionFailure($error));
    }

    public static function connectionFailureProvider(): iterable
    {
        yield 'direct ftp connection error' => [new UnableToConnectToFtpHost('lost'), true];
        yield 'wrapped sftp connection error' => [
            UnableToWriteFile::atLocation('a.jpg', 'fail', new UnableToConnectToSftpHost('down')),
            true,
        ];
        yield 'wrapped sftp auth error' => [new RuntimeException('auth', 0, new UnableToAuthenticate('bad')), true];
        yield 'connection closed exception' => [new ConnectionClosedException('closed'), true];
        yield 'timeout exception' => [new TimeoutException('timeout'), true];
        yield 'generic runtime exception' => [new RuntimeException('boom'), false];
        yield 'filesystem error with healthy control connection' => [
            UnableToWriteFile::atLocation('a.jpg', 'permission denied'),
            false,
        ];
    }

    public function testIsConnectionFailureProbesControlConnectionOnFilesystemError(): void
    {
        $adapter = $this->createMock(FilesystemAdapter::class);
        $adapter->expects(self::once())
            ->method('directoryExists')
            ->with('')
            ->willThrowException(new UnableToConnectToFtpHost('server closed'));

        $service = $this->makeService($this->ftpConfig(), $adapter);
        self::assertTrue($service->isConnectionFailure(UnableToWriteFile::atLocation('a.jpg', 'transfer failed')));
    }

    public function testDeleteThrowsOnConnectionFailureWithoutFileExistsPreCheck(): void
    {
        $connectionError = new UnableToConnectToFtpHost('connection lost');
        $adapter = $this->createMock(FilesystemAdapter::class);
        $adapter->expects(self::never())->method('fileExists');
        $adapter->expects(self::once())
            ->method('delete')
            ->with('gallery/images/photo.jpg')
            ->willThrowException(UnableToDeleteFile::atLocation('gallery/images/photo.jpg', 'lost', $connectionError));

        $service = $this->makeService($this->ftpConfig(), $adapter);

        $this->expectException(UnableToDeleteFile::class);
        $service->delete('gallery/images/photo.jpg');
    }

    public function testListFileNamesReturnsBasenameMapAndEmptyForMissingDir(): void
    {
        $adapter = $this->createMock(FilesystemAdapter::class);
        $adapter->method('directoryExists')->willReturnCallback(static fn (string $dir): bool => $dir === 'gallery/images');
        $adapter->method('listContents')->with('gallery/images', false)->willReturn([
            new \League\Flysystem\FileAttributes('gallery/images/a.jpg'),
            new \League\Flysystem\DirectoryAttributes('gallery/images/sub'),
            new \League\Flysystem\FileAttributes('gallery/images/b_ai_theme.jpg'),
        ]);

        $service = $this->makeService($this->ftpConfig(), $adapter);
        self::assertSame(['a.jpg' => true, 'b_ai_theme.jpg' => true], $service->listFileNames('gallery/images'));
        self::assertSame([], $service->listFileNames('gallery/missing'));
    }

    public function testListSftpFileNamesHandlesEntriesMissingDirAndPermissionError(): void
    {
        $sftp = $this->createMock(\phpseclib3\Net\SFTP::class);
        $sftp->method('rawlist')->willReturnMap([
            ['/gallery/images', false, [
                '.' => ['type' => 2],
                '..' => ['type' => 2],
                'sub' => ['type' => 2],
                'photo.jpg' => ['type' => 1],
                'photo_ai_disco.jpg' => ['type' => 1],
            ]],
            ['/gallery/missing', false, false],
            ['/gallery/denied', false, false],
        ]);
        $sftp->method('stat')->willReturnMap([
            ['/gallery/missing', false],
            ['/gallery/denied', false],
        ]);
        $sftp->method('getLastSFTPError')->willReturnOnConsecutiveCalls(
            'SSH_FX_NO_SUCH_FILE: No such file',
            'SSH_FX_PERMISSION_DENIED: Permission denied'
        );

        $provider = $this->createMock(\League\Flysystem\PhpseclibV3\ConnectionProvider::class);
        $provider->method('provideConnection')->willReturn($sftp);
        $adapter = new \League\Flysystem\PhpseclibV3\SftpAdapter($provider, '/');

        $service = $this->makeService($this->ftpConfig([
            'type' => RemoteStorageTypeEnum::SFTP,
            'port' => 22,
        ]), $adapter);

        self::assertSame(['photo.jpg' => true, 'photo_ai_disco.jpg' => true], $service->listFileNames('gallery/images'));
        self::assertSame([], $service->listFileNames('gallery/missing'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SSH_FX_PERMISSION_DENIED');
        $service->listFileNames('gallery/denied');
    }

    public function testFtpConfigurationDefaultsIncludeTimeoutAndAcceptValidRange(): void
    {
        $processor = new Processor();
        $node = FtpConfiguration::getNode()->getNode(true);
        $defaults = $processor->process($node, []);
        self::assertSame(30, $defaults['timeout']);

        $custom = $processor->process($node, [['timeout' => '45']]);
        self::assertSame(45, $custom['timeout']);
    }

    public function testSftpAdapterUsesConfiguredQueueTimeout(): void
    {
        $service = new RemoteStorageService($this->ftpConfig([
            'type' => RemoteStorageTypeEnum::SFTP,
            'port' => 22,
            'timeout' => 45,
        ]), queueWorker: true);
        $filesystem = (new ReflectionProperty(RemoteStorageService::class, 'filesystem'))->getValue($service);
        $adapter = (new ReflectionProperty($filesystem, 'adapter'))->getValue($filesystem);
        $provider = (new ReflectionProperty($adapter, 'connectionProvider'))->getValue($adapter);
        $timeout = (new ReflectionProperty($provider, 'timeout'))->getValue($provider);

        self::assertSame(45, $timeout);
    }

    public function testFtpConfigurationDefaultsIncludeEmptySshKeySettings(): void
    {
        $config = (new Processor())->process(FtpConfiguration::getNode()->getNode(true), []);

        self::assertSame('', $config['private_key']);
        self::assertSame('', $config['passphrase']);
    }

    public function testSftpAdapterPassesNullPrivateKeyWhenUnset(): void
    {
        $props = $this->inspectSftpProviderProperties($this->ftpConfig([
            'type' => RemoteStorageTypeEnum::SFTP,
            'port' => 22,
            'password' => 'secret',
            'private_key' => '   ',
            'passphrase' => 'ignored',
        ]));

        self::assertSame('secret', $props['password']);
        self::assertNull($props['privateKey']);
        self::assertNull($props['passphrase']);
    }

    public function testSftpAdapterResolvesRelativePrivateKeyAndDisablesPasswordFallback(): void
    {
        $props = $this->inspectSftpProviderProperties($this->ftpConfig([
            'type' => RemoteStorageTypeEnum::SFTP,
            'port' => 22,
            'password' => 'ignored-when-key-set',
            'private_key' => 'keys/id_ed25519',
            'passphrase' => 'key-secret',
        ]));

        $expectedKey = PathUtility::getRootPath() . 'keys' . DIRECTORY_SEPARATOR . 'id_ed25519';
        self::assertNull($props['password']);
        self::assertSame($expectedKey, $props['privateKey']);
        self::assertSame('key-secret', $props['passphrase']);
    }

    public function testSftpAdapterPreservesAbsolutePrivateKeyWithoutPassphrase(): void
    {
        $absoluteKey = $this->root . DIRECTORY_SEPARATOR . 'id_ed25519';
        $props = $this->inspectSftpProviderProperties($this->ftpConfig([
            'type' => RemoteStorageTypeEnum::SFTP,
            'port' => 22,
            'password' => '',
            'private_key' => $absoluteKey,
            'passphrase' => '',
        ]));

        self::assertNull($props['password']);
        self::assertSame($absoluteKey, $props['privateKey']);
        self::assertNull($props['passphrase']);
    }

    public function testSftpAdapterRejectsMissingDirectoryAndPublicKeyBeforeConnecting(): void
    {
        $missing = $this->root . DIRECTORY_SEPARATOR . 'missing_key';
        $publicKeyPath = $this->root . DIRECTORY_SEPARATOR . 'id_ed25519.pub';
        file_put_contents($publicKeyPath, 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl test@example');

        foreach ([$missing, $this->root, $publicKeyPath] as $badPath) {
            $service = new RemoteStorageService($this->ftpConfig([
                'type' => RemoteStorageTypeEnum::SFTP,
                'port' => 22,
                'password' => '',
                'private_key' => $badPath,
                'passphrase' => '',
            ]), queueWorker: true);

            self::assertFalse($service->testConnection());
            self::assertStringContainsString('Unable to load SSH private key.', $service->getLastError());
        }
    }

    public function testIsConnectionFailureTreatsUnableToLoadPrivateKeyAsConnectionFailure(): void
    {
        $adapter = $this->createMock(FilesystemAdapter::class);
        $service = $this->makeService($this->ftpConfig(['type' => RemoteStorageTypeEnum::SFTP, 'port' => 22]), $adapter);

        self::assertTrue($service->isConnectionFailure(new UnableToLoadPrivateKey('bad key')));
    }

    public function testCreateWebpageRejectsTemplateOutsideRoot(): void
    {
        $outside = tempnam(sys_get_temp_dir(), 'pb-outside-tpl-');
        self::assertIsString($outside);
        file_put_contents($outside, '<?php echo "leak";');

        try {
            $ftp = $this->ftpConfig(['template_location' => $outside]);
            $this->setConfiguration($ftp);
            $adapter = $this->createMock(FilesystemAdapter::class);
            $adapter->method('fileExists')->willReturn(false);
            $adapter->expects(self::never())->method('write');
            $service = $this->makeService($ftp, $adapter);

            $this->expectException(\RuntimeException::class);
            $service->createWebpage();
        } finally {
            @unlink($outside);
        }
    }

    public function testSftpAdapterRejectsLeadingTrailingNullByteAndOversizedPrivateKey(): void
    {
        foreach (["\0/etc/photobooth/id_ed25519", "/etc/photobooth/id_ed25519\0"] as $nullBytePath) {
            try {
                new RemoteStorageService($this->ftpConfig([
                    'type' => RemoteStorageTypeEnum::SFTP,
                    'port' => 22,
                    'password' => '',
                    'private_key' => $nullBytePath,
                    'passphrase' => '',
                ]), queueWorker: true);
                self::fail('Expected UnableToLoadPrivateKey for private_key containing null bytes.');
            } catch (UnableToLoadPrivateKey) {
                self::addToAssertionCount(1);
            }
        }

        $oversized = $this->root . DIRECTORY_SEPARATOR . 'big_key';
        file_put_contents($oversized, str_repeat('A', 65537));
        $service = new RemoteStorageService($this->ftpConfig([
            'type' => RemoteStorageTypeEnum::SFTP,
            'port' => 22,
            'password' => '',
            'private_key' => $oversized,
            'passphrase' => '',
        ]), queueWorker: true);

        self::assertFalse($service->testConnection());
        self::assertStringContainsString('Unable to load SSH private key.', $service->getLastError());
    }

    /**
     * @return array{password: mixed, privateKey: mixed, passphrase: mixed}
     */
    private function inspectSftpProviderProperties(array $ftpConfig): array
    {
        $service = new RemoteStorageService($ftpConfig, queueWorker: true);
        $filesystem = (new ReflectionProperty(RemoteStorageService::class, 'filesystem'))->getValue($service);
        $adapter = (new ReflectionProperty($filesystem, 'adapter'))->getValue($filesystem);
        $provider = (new ReflectionProperty($adapter, 'connectionProvider'))->getValue($adapter);

        $reflection = new \ReflectionObject($provider);
        if ($reflection->hasProperty('options')) {
            /** @var array $options */
            $options = $reflection->getProperty('options')->getValue($provider);

            return [
                'password' => $options['password'],
                'privateKey' => $options['privateKey'],
                'passphrase' => $options['passphrase'],
            ];
        }

        return [
            'password' => $reflection->getProperty('password')->getValue($provider),
            'privateKey' => $reflection->getProperty('privateKey')->getValue($provider),
            'passphrase' => $reflection->getProperty('passphrase')->getValue($provider),
        ];
    }

    private function ftpConfig(array $overrides = []): array
    {
        return array_replace([
            'enabled' => true,
            'type' => RemoteStorageTypeEnum::FTP,
            'host' => 'ftp.example.test',
            'port' => 21,
            'username' => 'user',
            'password' => 'pass',
            'path' => 'gallery',
            'title' => 'Event',
            'url' => 'https://gallery.example.test',
            'qr_link' => '',
            'template_location' => 'template.php',
            'template_config_location' => '',
        ], $overrides);
    }

    private function setConfiguration(array $ftpConfig): void
    {
        $configService = $this->createMock(ConfigurationService::class);
        $configService->method('getConfiguration')->willReturn([
            'ftp' => $ftpConfig,
            'ui' => ['language' => 'en'],
            'colors' => [
                'primary' => '#000000',
                'secondary' => '#111111',
                'font' => '#333333',
            ],
            'fonts' => [
                'button_font_color' => '#222222',
            ],
        ]);
        $GLOBALS[ConfigurationService::class] = $configService;
    }

    private function makeService(array $ftpConfig, FilesystemAdapter $adapter): RemoteStorageService
    {
        return new class ($ftpConfig, $adapter) extends RemoteStorageService {
            public function __construct(array $config, private readonly FilesystemAdapter $testAdapter)
            {
                parent::__construct($config);
            }

            protected function getAdapter(array $config): FilesystemAdapter
            {
                return $this->testAdapter;
            }
        };
    }
}
