<?php

namespace Photobooth\Service;

use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\FilesystemException;
use League\Flysystem\Ftp\FtpAdapter;
use League\Flysystem\Ftp\FtpConnectionException;
use League\Flysystem\Ftp\FtpConnectionOptions;
use League\Flysystem\PhpseclibV3\SftpAdapter;
use League\Flysystem\PhpseclibV3\SftpConnectionProvider;
use League\Flysystem\PhpseclibV3\UnableToAuthenticate;
use League\Flysystem\PhpseclibV3\UnableToConnectToSftpHost;
use League\Flysystem\PhpseclibV3\UnableToEstablishAuthenticityOfHost;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnixVisibility\PortableVisibilityConverter;
use phpseclib3\Exception\ConnectionClosedException;
use phpseclib3\Exception\TimeoutException;
use Photobooth\Enum\RemoteStorageTypeEnum;
use Photobooth\Logger\NamedLogger;
use Photobooth\Utility\ArrayUtility;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\SlugUtility;
use RuntimeException;
use Throwable;

class RemoteStorageService
{
    private const QUEUE_TIMEOUT_SECONDS = 8;

    protected array $config;
    protected NamedLogger $logger;
    protected Filesystem $filesystem;

    public function __construct(private readonly bool $queueWorker = false)
    {
        $this->config = ConfigurationService::getInstance()->getConfiguration()['ftp'];
        $this->logger = LoggerService::getInstance()->getLogger('remotestorage');
        $this->filesystem = new Filesystem($this->getAdapter($this->config));
    }

    public function createWebpage(): void
    {
        if ($this->fileExists($this->getStorageFolder() . '/index.php') && $this->fileExists($this->getStorageFolder() . '/config.inc.php')) {
            return;
        }

        $templateLocation = PathUtility::getAbsolutePath($this->config['template_location']);
        $template = is_file($templateLocation) ? @file_get_contents($templateLocation) : false;
        if ($template === false || $template === '') {
            throw new RuntimeException('Remote gallery template is missing, empty, or unreadable.');
        }

        $config = ConfigurationService::getInstance()->getConfiguration();
        $languageService = LanguageService::getInstance();

        $parameters = [
            'meta' => [
                'sitename' => 'Photobooth',
                'lang' => $config['ui']['language'],
                'title' => htmlentities($config['ftp']['title']),
                'max-age' => 60,
            ],
            'paths' => [
                'images' => 'images',
                'thumbs' => 'thumbs',
            ],
            'files' => [
                'download_prefix' => SlugUtility::create($config['ftp']['title']),
            ],
            'labels' => [
                'close' => $languageService->translate('close'),
                'share' => $languageService->translate('shareMessage'),
                'download' => $languageService->translate('download'),
                'download_confirmation_images' => $languageService->translate('download_confirmation_images'),
            ],
            'theme' => [
                '--primary-color' => $config['colors']['primary'],
                '--secondary-color' => $config['colors']['secondary'],
                '--button-font-color' => $config['colors']['button_font'],
                '--font-color' => $config['colors']['font'],
            ]
        ];

        // Allow developers to customize the generated webpage configuration
        // (e.g. for a custom template set via template_location): the file
        // must return an array which is merged over the defaults above.
        $overrideLocation = PathUtility::getAbsolutePath((string) $this->config['template_config_location']);
        if (is_file($overrideLocation)) {
            $overrides = include $overrideLocation;
            if (is_array($overrides)) {
                $parameters = array_replace_recursive($parameters, $overrides);
            } else {
                $this->logger->warning('Template config override did not return an array, ignoring.', [$overrideLocation]);
            }
        }

        $this->write($this->getStorageFolder() . '/config.inc.php', "<?php\n\nreturn " . ArrayUtility::export($parameters) . ";\n");
        $this->write($this->getStorageFolder() . '/index.php', $template);
    }

    public function getWebpageUri(): string
    {
        $template = (string) $this->config['urlTemplate'];
        $template = str_replace('%website%', $this->config['website'], $template);
        $template = str_replace('%folder%', $this->config['folder'], $template);
        $template = str_replace('%title%', SlugUtility::create($this->config['title']), $template);

        return $template;
    }

    public function getStorageFolder(): string
    {
        $storageFolder = SlugUtility::create($this->config['folder']) . '/' . SlugUtility::create($this->config['title']);

        return $storageFolder;
    }

    public function getDestinationId(): string
    {
        return hash('sha256', json_encode([
            $this->config['type']->value,
            strtolower((string) $this->config['baseURL']),
            $this->config['port'],
            (string) $this->config['username'],
            '/' . $this->config['baseFolder'],
            $this->getStorageFolder(),
        ], JSON_THROW_ON_ERROR));
    }

    public function isConnectionFailure(Throwable $error): bool
    {
        if (self::hasConnectionFailure($error)) {
            return true;
        }
        if (!$error instanceof FilesystemException) {
            return false;
        }

        // A transfer can fail without a cause. Recheck the control connection before processing more files.
        try {
            $this->filesystem->directoryExists('');
        } catch (FilesystemException $probeError) {
            return self::hasConnectionFailure($probeError);
        }

        return false;
    }

    private static function hasConnectionFailure(Throwable $error): bool
    {
        do {
            if (
                $error instanceof FtpConnectionException
                || $error instanceof UnableToConnectToSftpHost
                || $error instanceof UnableToAuthenticate
                || $error instanceof UnableToEstablishAuthenticityOfHost
                || $error instanceof ConnectionClosedException
                || $error instanceof TimeoutException
            ) {
                return true;
            }
            $error = $error->getPrevious();
        } while ($error !== null);

        return false;
    }

    public function fileExists(string $location): bool
    {
        return $this->filesystem->fileExists($location);
    }

    public function write(string $location, string $contents): void
    {
        $this->logger->debug('Uploading...', [$location]);
        $this->filesystem->write($location, $contents);
    }

    public function delete(string $location): void
    {
        $this->logger->debug('Deleting...', [$location]);
        if ($this->fileExists($location)) {
            $this->filesystem->delete($location);
        }
    }

    public function testConnection(): bool
    {
        $this->logger->debug('Testing upload connection.');
        try {
            $files = [];
            $contents = $this->filesystem->listContents('/', false);
            foreach ($contents as $object) {
                $files[] = $object->path();
            }
            $this->logger->debug('Connection established.', [$files]);
            return true;
        } catch (FilesystemException | UnableToListContents | UnableToReadFile $exception) {
            $this->logger->error('Connection failed.', ['exception' => $exception->getMessage()]);
        }

        return false;
    }

    protected function getAdapter(array $config): FilesystemAdapter
    {
        /** @var RemoteStorageTypeEnum $type */
        $type = $config['type'];

        return match ($type) {
            RemoteStorageTypeEnum::FTP => $this->getAdapterForFtp($config),
            RemoteStorageTypeEnum::SFTP => $this->getAdapterForSftp($config),
        };
    }

    protected function getAdapterForFtp(array $config): FtpAdapter
    {
        return new FtpAdapter(
            FtpConnectionOptions::fromArray([
                'host' => $config['baseURL'],
                'root' => '/' . $config['baseFolder'],
                'username' => $config['username'],
                'password' => $config['password'],
                'port' => $config['port'],
            ] + ($this->queueWorker ? ['timeout' => self::QUEUE_TIMEOUT_SECONDS] : []))
        );
    }

    protected function getAdapterForSftp(array $config): SftpAdapter
    {
        return new SftpAdapter(
            SftpConnectionProvider::fromArray([
                'host' => $config['baseURL'],
                'username' => $config['username'],
                'password' => $config['password'],
                'port' => $config['port'],
            ] + ($this->queueWorker ? ['timeout' => self::QUEUE_TIMEOUT_SECONDS, 'maxTries' => 0] : [])),
            '/' . $config['baseFolder'],
            PortableVisibilityConverter::fromArray([
                'file' => [
                    'public' => 0664,
                    'private' => 0664,
                ],
                'dir' => [
                    'public' => 0775,
                    'private' => 0775,
                ],
            ])
        );
    }

    public static function getInstance(): self
    {
        if (!isset($GLOBALS[self::class])) {
            $GLOBALS[self::class] = new self();
        }

        return $GLOBALS[self::class];
    }
}
