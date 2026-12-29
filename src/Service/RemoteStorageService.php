<?php

namespace Photobooth\Service;

use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\FilesystemException;
use League\Flysystem\Ftp\FtpAdapter;
use League\Flysystem\Ftp\FtpConnectionException;
use League\Flysystem\Ftp\FtpConnectionOptions;
use League\Flysystem\PhpseclibV3\ConnectionProvider;
use League\Flysystem\PhpseclibV3\SftpAdapter;
use League\Flysystem\PhpseclibV3\SftpConnectionProvider;
use League\Flysystem\PhpseclibV3\UnableToAuthenticate;
use League\Flysystem\PhpseclibV3\UnableToConnectToSftpHost;
use League\Flysystem\PhpseclibV3\UnableToEstablishAuthenticityOfHost;
use League\Flysystem\PhpseclibV3\UnableToLoadPrivateKey;
use League\Flysystem\UnixVisibility\PortableVisibilityConverter;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Exception\ConnectionClosedException;
use phpseclib3\Exception\NoKeyLoadedException;
use phpseclib3\Exception\TimeoutException;
use phpseclib3\Net\SFTP;
use Photobooth\Enum\RemoteStorageTypeEnum;
use Photobooth\Logger\NamedLogger;
use Photobooth\Utility\ArrayUtility;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\SlugUtility;
use RuntimeException;
use Throwable;

class RemoteStorageService
{
    private const DEFAULT_QUEUE_TIMEOUT_SECONDS = 30;
    private const MAX_PRIVATE_KEY_BYTES = 65536;

    protected array $config;
    protected NamedLogger $logger;
    protected Filesystem $filesystem;
    protected string $lastError = '';

    public function __construct(?array $config = null, private readonly bool $queueWorker = false)
    {
        $this->config = $config ?? ConfigurationService::getInstance()->getConfiguration()['ftp'];
        $this->logger = LoggerService::getInstance()->getLogger('remotestorage');
        $this->filesystem = new Filesystem($this->getAdapter($this->config));
    }

    public function createWebpage(): void
    {
        if ($this->fileExists($this->getStorageFolder() . '/index.php') && $this->fileExists($this->getStorageFolder() . '/config.inc.php')) {
            return;
        }

        $templateLocation = $this->resolveContainedPath((string) $this->config['template_location']);
        $template = $templateLocation !== null ? @file_get_contents($templateLocation) : false;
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
                '--button-font-color' => $config['fonts']['button_font_color'] ?? '#ffffff',
                '--font-color' => $config['colors']['font'],
            ]
        ];

        // Allow developers to customize the generated webpage configuration
        // (e.g. for a custom template set via template_location): the file
        // must return an array which is merged over the defaults above.
        $overrideLocation = PathUtility::getAbsolutePath((string) $this->config['template_config_location']);
        $realOverride = $this->resolveContainedPath((string) $this->config['template_config_location']);
        if ($realOverride !== null) {
            $overrides = include $realOverride;
            if (is_array($overrides)) {
                $parameters = array_replace_recursive($parameters, $overrides);
            } else {
                $this->logger->warning('Template config override did not return an array, ignoring.', [$realOverride]);
            }
        } elseif ($overrideLocation !== '' && is_file($overrideLocation)) {
            $this->logger->warning('Template config override is outside the Photobooth root directory, ignoring.', [$overrideLocation]);
        }

        $this->write($this->getStorageFolder() . '/config.inc.php', "<?php\n\nreturn " . ArrayUtility::export($parameters) . ";\n");
        $this->write($this->getStorageFolder() . '/index.php', $template);
    }

    /**
     * Whether a public URL is configured, i.e. QR codes should point to the
     * remote storage instead of the local Photobooth.
     */
    public function hasPublicUrl(): bool
    {
        return (bool) $this->config['enabled'] && trim((string) $this->config['url']) !== '';
    }

    /**
     * Public URL of the storage folder (the remote gallery), without trailing slash.
     */
    public function getWebpageUri(): string
    {
        return rtrim($this->replacePlaceholders(trim((string) $this->config['url'])), '/');
    }

    /**
     * Public link to a single uploaded photo, as encoded in the QR code:
     * the gallery URL followed by the "qr_link" setting, where %file% is
     * replaced by the filename. An empty "qr_link" links to the gallery.
     */
    public function getPhotoUrl(string $filename): string
    {
        $link = trim((string) $this->config['qr_link']);

        return $this->getWebpageUri() . str_replace('%file%', rawurlencode($filename), $link);
    }

    /**
     * Folder on the remote server the files are uploaded to, relative to
     * the server root. Written exactly as configured in "path"; only the
     * %title% placeholder is replaced (by the slug of the title).
     */
    public function getStorageFolder(): string
    {
        $path = str_replace('\\', '/', $this->replacePlaceholders((string) $this->config['path']));
        $segments = array_filter(explode('/', $path), fn (string $segment): bool => $segment !== '');

        return implode('/', $segments);
    }

    protected function replacePlaceholders(string $value): string
    {
        return str_replace('%title%', SlugUtility::create((string) $this->config['title']), $value);
    }

    public function getDestinationId(): string
    {
        return hash('sha256', json_encode([
            $this->config['type']->value,
            strtolower((string) $this->config['host']),
            $this->config['port'],
            (string) $this->config['username'],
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
                || $error instanceof UnableToLoadPrivateKey
                || $error instanceof ConnectionClosedException
                || $error instanceof TimeoutException
            ) {
                return true;
            }
            $error = $error->getPrevious();
        } while ($error !== null);

        return false;
    }

    /**
     * Lists regular file basenames directly inside a remote directory.
     * Returns an empty map when the directory does not exist yet.
     *
     * @return array<string, true>
     */
    public function listFileNames(string $directory): array
    {
        try {
            $adapter = (new \ReflectionProperty($this->filesystem, 'adapter'))->getValue($this->filesystem);
            if ($adapter instanceof SftpAdapter) {
                return $this->listSftpFileNames($adapter, $directory);
            }
            if ($adapter instanceof FtpAdapter) {
                return $this->listFtpFileNames($adapter, $directory);
            }
            if (!$this->filesystem->directoryExists($directory)) {
                return [];
            }
            $files = [];
            foreach ($this->filesystem->listContents($directory, false) as $item) {
                if ($item->isFile()) {
                    $files[basename($item->path())] = true;
                }
            }

            return $files;
        } catch (RuntimeException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new RuntimeException('Unable to list remote directory ' . $directory . ': ' . self::describeException($exception), 0, $exception);
        }
    }

    /**
     * @return array<string, true>
     */
    private function listSftpFileNames(SftpAdapter $adapter, string $directory): array
    {
        /** @var ConnectionProvider $provider */
        $provider = (new \ReflectionProperty($adapter, 'connectionProvider'))->getValue($adapter);
        $sftp = $provider->provideConnection();
        $location = '/' . trim($directory, '/');
        $listing = $sftp->rawlist($location, false);
        if ($listing === false) {
            $stat = $sftp->stat($location);
            $error = (string) $sftp->getLastSFTPError();
            if (
                $stat === false
                && (str_contains($error, 'SSH_FX_NO_SUCH_FILE') || stripos($error, 'No such file') !== false)
            ) {
                return [];
            }
            throw new RuntimeException('Unable to list SFTP directory ' . $directory . ($error !== '' ? ': ' . $error : '.'));
        }

        $files = [];
        foreach ($listing as $filename => $attributes) {
            $name = (string) $filename;
            if ($name === '.' || $name === '..') {
                continue;
            }
            if (is_array($attributes) && ($attributes['type'] ?? null) === 1) {
                $files[$name] = true;
            }
        }

        return $files;
    }

    /**
     * @return array<string, true>
     */
    private function listFtpFileNames(FtpAdapter $adapter, string $directory): array
    {
        $method = new \ReflectionMethod($adapter, 'connection');
        $connection = $method->invoke($adapter);
        $previousDir = @ftp_pwd($connection);
        if ($previousDir === false) {
            throw new RuntimeException('FTP connection lost while checking ' . $directory . '.');
        }
        $location = '/' . trim($directory, '/');
        $cwdResponse = @ftp_raw($connection, 'CWD ' . $location);
        $firstLine = is_array($cwdResponse) ? (string) ($cwdResponse[0] ?? '') : '';
        if ($cwdResponse === null || $firstLine === '') {
            throw new RuntimeException('FTP connection error while checking ' . $directory . '.');
        }
        if (!str_starts_with($firstLine, '250')) {
            if (
                str_starts_with($firstLine, '550')
                && preg_match('/no such|not found|does not exist/i', $firstLine) === 1
                && preg_match('/permission|denied|access/i', $firstLine) !== 1
            ) {
                return [];
            }
            throw new RuntimeException('Unable to access FTP directory ' . $directory . ': ' . trim($firstLine));
        }

        try {
            $mlsd = @ftp_mlsd($connection, '.');
            if (is_array($mlsd)) {
                $files = [];
                foreach ($mlsd as $entry) {
                    if (($entry['type'] ?? '') === 'file' && isset($entry['name']) && is_string($entry['name'])) {
                        $files[basename($entry['name'])] = true;
                    }
                }

                return $files;
            }

            $nlist = @ftp_nlist($connection, '.');
            if ($nlist === false) {
                $rawlist = @ftp_rawlist($connection, '.');
                if ($rawlist === []) {
                    return [];
                }
                throw new RuntimeException('Unable to list FTP directory ' . $directory . '.');
            }
            @ftp_raw($connection, 'TYPE I');
            $files = [];
            foreach ($nlist as $item) {
                $name = basename($item);
                if ($name === '' || $name === '.' || $name === '..') {
                    continue;
                }
                if (@ftp_size($connection, $name) >= 0) {
                    $files[$name] = true;
                }
            }

            return $files;
        } finally {
            @ftp_chdir($connection, $previousDir);
        }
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

    /** @param resource $contents */
    public function writeStream(string $location, $contents): void
    {
        $this->logger->debug('Uploading...', [$location]);
        $this->filesystem->writeStream($location, $contents);
    }

    public function delete(string $location): void
    {
        $this->logger->debug('Deleting...', [$location]);
        $this->filesystem->delete($location);
    }

    public function testConnection(): bool
    {
        $this->logger->debug('Testing upload connection.');
        try {
            if (!$this->filesystem->directoryExists('/')) {
                throw new RuntimeException('Could not access the remote account root.');
            }
            $this->lastError = '';
            $this->logger->debug('Connection established.');
            return true;
        } catch (Throwable $exception) {
            $this->lastError = self::describeException($exception);
            $this->logger->error('Connection failed.', ['exception' => $this->lastError]);
        }

        return false;
    }

    /**
     * Reason of the last failed testConnection() call.
     */
    public function getLastError(): string
    {
        return $this->lastError;
    }

    /**
     * Flysystem wraps the actual cause (e.g. a failed login) into generic
     * exceptions like "creating parent directory failed": append the
     * messages of the previous exceptions so the real reason is visible.
     */
    public static function describeException(\Throwable $exception): string
    {
        $messages = [];
        for ($e = $exception; $e !== null; $e = $e->getPrevious()) {
            $message = trim((string) preg_replace('/\s+/', ' ', $e->getMessage()));
            if ($message !== '' && !in_array($message, $messages, true)) {
                $messages[] = $message;
            }
        }

        return implode(' <- ', $messages);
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
                'host' => $config['host'],
                'root' => '/',
                'username' => $config['username'],
                'password' => $config['password'],
                'port' => $config['port'],
            ] + ($this->queueWorker ? ['timeout' => $this->getQueueTimeout($config)] : []))
        );
    }

    private function resolveContainedPath(string $path): ?string
    {
        if ($path === '' || str_contains($path, "\0")) {
            return null;
        }
        $realRoot = realpath(PathUtility::getRootPath());
        $realPath = realpath(PathUtility::getAbsolutePath($path));
        if ($realRoot === false || $realPath === false || !is_file($realPath)) {
            return null;
        }
        $prefix = rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (DIRECTORY_SEPARATOR === '\\') {
            return str_starts_with(strtolower($realPath), strtolower($prefix)) ? $realPath : null;
        }

        return str_starts_with($realPath, $prefix) ? $realPath : null;
    }

    protected function resolvePrivateKey(string $privateKey): ?string
    {
        if (str_contains($privateKey, "\0")) {
            throw new UnableToLoadPrivateKey('Unable to load SSH private key.');
        }
        $privateKey = trim($privateKey);
        if ($privateKey === '') {
            return null;
        }
        if (PathUtility::isAbsolutePath($privateKey)) {
            return $privateKey;
        }

        return PathUtility::getRootPath() . ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $privateKey), DIRECTORY_SEPARATOR);
    }

    protected function loadPrivateKeyContents(string $privateKeyPath, ?string $passphrase): string
    {
        if (str_contains($privateKeyPath, "\0") || !is_file($privateKeyPath) || !is_readable($privateKeyPath)) {
            throw new UnableToLoadPrivateKey('Unable to load SSH private key.');
        }

        $size = @filesize($privateKeyPath);
        if ($size === false || $size === 0 || $size > self::MAX_PRIVATE_KEY_BYTES) {
            throw new UnableToLoadPrivateKey('Unable to load SSH private key.');
        }

        $contents = @file_get_contents($privateKeyPath, false, null, 0, self::MAX_PRIVATE_KEY_BYTES + 1);
        if ($contents === false || $contents === '' || strlen($contents) > self::MAX_PRIVATE_KEY_BYTES) {
            throw new UnableToLoadPrivateKey('Unable to load SSH private key.');
        }

        try {
            if ($passphrase !== null) {
                PublicKeyLoader::loadPrivateKey($contents, $passphrase);
            } else {
                PublicKeyLoader::loadPrivateKey($contents);
            }
        } catch (NoKeyLoadedException $exception) {
            throw new UnableToLoadPrivateKey('Unable to load SSH private key.', $exception);
        }

        return $contents;
    }

    private function getQueueTimeout(array $config): int
    {
        return max(5, min(60, (int) ($config['timeout'] ?? self::DEFAULT_QUEUE_TIMEOUT_SECONDS)));
    }

    protected function getAdapterForSftp(array $config): SftpAdapter
    {
        $privateKey = $this->resolvePrivateKey((string) ($config['private_key'] ?? ''));
        $passphrase = (string) ($config['passphrase'] ?? '');
        $password = (string) ($config['password'] ?? '');
        $effectivePassphrase = ($privateKey !== null && $passphrase !== '') ? $passphrase : null;
        $options = [
            'host' => $config['host'],
            'username' => $config['username'],
            'password' => ($privateKey === null && $password !== '') ? $password : null,
            'privateKey' => $privateKey,
            'passphrase' => $effectivePassphrase,
            'port' => $config['port'],
        ] + ($this->queueWorker ? ['timeout' => $this->getQueueTimeout($config), 'maxTries' => 0] : []);

        $provider = $privateKey === null
            ? SftpConnectionProvider::fromArray($options)
            : new class ($options, $privateKey, $effectivePassphrase, fn (string $path, ?string $secret): string => $this->loadPrivateKeyContents($path, $secret)) implements ConnectionProvider {
                private ?SftpConnectionProvider $inner = null;

                /**
                 * @param \Closure(string, ?string): string $loader
                 */
                public function __construct(
                    private readonly array $options,
                    private readonly string $privateKeyPath,
                    private readonly ?string $passphrase,
                    private readonly \Closure $loader,
                ) {
                }

                public function provideConnection(): SFTP
                {
                    if ($this->inner === null) {
                        $options = $this->options;
                        $options['privateKey'] = ($this->loader)($this->privateKeyPath, $this->passphrase);
                        $this->inner = SftpConnectionProvider::fromArray($options);
                    }

                    return $this->inner->provideConnection();
                }

                public function disconnect(): void
                {
                    $this->inner?->disconnect();
                }
            };

        return new SftpAdapter(
            $provider,
            '/',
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
