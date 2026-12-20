<?php

declare(strict_types=1);

namespace Photobooth\Ai;

use Photobooth\Enum\FolderEnum;
use Photobooth\Service\ConfigurationService;
use Photobooth\Utility\ImageUtility;

/**
 * Wires the AI services to Photobooth paths and starts the background worker.
 */
final class AiRuntime
{
    public static function profilesFile(): string
    {
        $custom = FolderEnum::DATA->absolute() . '/ai/profiles.json';

        return is_file($custom) ? $custom : dirname(__DIR__, 2) . '/config/ai-providers.example.json';
    }

    public static function themesFile(): string
    {
        $custom = FolderEnum::DATA->absolute() . '/ai/themes.json';

        return is_file($custom) ? $custom : dirname(__DIR__, 2) . '/config/ai-themes.example.json';
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function profiles(): array
    {
        $configured = self::profileFromAdminConfig();
        if ($configured !== null) {
            $profiles = [$configured];
            if (($configured['driver'] ?? '') !== 'dry_run') {
                $profiles[] = [
                    'id' => 'dry-run-local',
                    'driver' => 'dry_run',
                    'label' => 'Dry Run / Offline Fallback',
                    'enabled' => true,
                    'model' => 'fixture-copy',
                    'timeoutSeconds' => 5,
                    'priority' => 99,
                ];
            }

            return $profiles;
        }

        $profilesFile = self::profilesFile();
        if (!is_file($profilesFile)) {
            return [];
        }
        $decoded = json_decode((string) @file_get_contents($profilesFile), true);
        $profiles = is_array($decoded) ? ($decoded['providers'] ?? $decoded['profiles'] ?? $decoded) : [];

        return is_array($profiles) ? array_values(array_filter($profiles, 'is_array')) : [];
    }

    /**
     * Builds the primary provider profile from Photobooth's central Admin config ($config['ai']).
     *
     * @return array<string, mixed>|null
     */
    private static function profileFromAdminConfig(): ?array
    {
        if (!class_exists(\Photobooth\Service\ConfigurationService::class)) {
            return null;
        }
        $ai = \Photobooth\Service\ConfigurationService::getInstance()->getConfiguration()['ai'] ?? null;
        if (!is_array($ai)) {
            return null;
        }
        $driver = (string) ($ai['provider'] ?? '');
        $model = trim((string) ($ai['model'] ?? ''));
        if ($driver === '' || !in_array($driver, AiSchema::DRIVERS, true)) {
            return null;
        }
        if ($driver !== 'dry_run' && $model === '') {
            return null;
        }

        $timeout = max(1, (int) ($ai['timeout_seconds'] ?? 40));
        $profile = [
            'id' => 'admin-primary',
            'driver' => $driver,
            'label' => 'Admin Config',
            'enabled' => true,
            'model' => $driver === 'dry_run' ? 'fixture-copy' : $model,
            'timeoutSeconds' => $timeout,
            'priority' => 1,
        ];
        $baseUrl = trim((string) ($ai['base_url'] ?? ''));
        if ($baseUrl !== '') {
            $profile['baseUrl'] = $baseUrl;
        }

        return $profile;
    }

    public static function themeManager(): ThemeManager
    {
        return new ThemeManager(self::themesFile());
    }

    public static function store(): AiJobStore
    {
        return new AiJobStore(FolderEnum::VAR->absolute() . '/ai-jobs');
    }

    public static function configStore(): AiConfigStore
    {
        return new AiConfigStore(
            dataDir: FolderEnum::DATA->absolute() . '/ai',
            templateDir: dirname(__DIR__, 2) . '/config',
        );
    }

    public static function registry(): ProviderRegistry
    {
        $registry = new ProviderRegistry();
        $registry->register(new GeminiImageAdapter());
        $registry->register(new OpenAiImageAdapter());
        $registry->register(new OpenAiCompatibleAdapter());
        $registry->register(new OpenRouterAdapter());
        $registry->register(new ReplicateAdapter());
        $registry->register(new ComfyUiAdapter());
        $registry->register(new DryRunAdapter());

        return $registry;
    }

    /**
     * @return array{day: string, dayCount: int, eventCount: int}
     */
    public static function usage(): array
    {
        return self::store()->readUsage();
    }

    public static function incrementUsage(): void
    {
        self::store()->incrementUsage();
    }

    /**
     * @param array<string, mixed> $settings
     */
    public static function service(array $settings = [], bool $launch = true): AiQueueService
    {
        $aiConfig = ConfigurationService::getInstance()->getConfiguration()['ai'] ?? [];
        $configTimeout = max(1, (int) ($aiConfig['timeout_seconds'] ?? 40));
        if (!array_key_exists('maxJobsPerEvent', $settings)) {
            $settings['maxJobsPerEvent'] = (int) ($aiConfig['max_jobs_per_event'] ?? 0);
        }

        return new AiQueueService(
            store: self::store(),
            sourceRootDir: FolderEnum::TEMP->absolute(),
            aiOutputDir: FolderEnum::DATA->absolute() . '/ai/results',
            providerConfigs: self::profiles(),
            themeManager: self::themeManager(),
            settings: $settings,
            registry: self::registry(),
            launcher: $launch ? [self::class, 'launchWorker'] : null,
            publisher: GalleryPublisher::publish(...),
            jobDeadlineSeconds: max(AiQueueService::JOB_DEADLINE_SECONDS, $configTimeout + 20),
            collageAssembler: GalleryPublisher::assembleCollage(...),
        );
    }

    public static function autoThemeService(): AutoThemeService
    {
        $previewGenerator = static function (array $theme): array {
            $profiles = self::profiles();
            $profile = $profiles[0] ?? null;
            if ($profile === null || !is_string($profile['driver'] ?? null) || !self::registry()->has($profile['driver'])) {
                return ['ok' => false, 'message' => 'No AI image provider configured for preview generation.'];
            }
            try {
                $demoImages = ImageUtility::getDemoImages(1, true, false);
                $sourcePath = $demoImages[0] ?? '';
            } catch (\Throwable) {
                $sourcePath = '';
            }
            if ($sourcePath === '' || !is_file($sourcePath)) {
                return ['ok' => false, 'message' => 'No demo image found for preview generation.'];
            }

            $adapter = self::registry()->get($profile['driver']);
            $profileForCall = $profile;
            if (!empty($theme['modelOverride'])) {
                $profileForCall['model'] = (string) $theme['modelOverride'];
            }
            $normalizedPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'autopreview_in_' . bin2hex(random_bytes(6)) . '.jpg';
            $inputPath = ImageNormalizer::normalize($sourcePath, $normalizedPath) ?? $sourcePath;
            $job = new AiJob(
                jobId: 'autopreview_' . bin2hex(random_bytes(6)),
                clientRequestId: 'autopreview_' . AiSchema::AUTO_THEME_ID,
                sourceImagePath: $inputPath,
                themeId: AiSchema::AUTO_THEME_ID,
                prompt: PromptExpander::expand((string) ($theme['prompt'] ?? '')),
                negativePrompt: PromptExpander::expand((string) ($theme['negativePrompt'] ?? '')),
                timeoutSeconds: max(1, (int) ($profile['timeoutSeconds'] ?? 40)),
                providerOptions: ['aiOutputDir' => sys_get_temp_dir()],
            );
            try {
                $result = $adapter->transform($job, $profileForCall);
            } finally {
                if (is_file($normalizedPath)) {
                    @unlink($normalizedPath);
                }
            }
            if (!$result->ok || $result->outputImagePath === null || !is_file($result->outputImagePath)) {
                return ['ok' => false, 'message' => ($result->errorCode ?? 'ERROR') . ($result->errorMessage ? ': ' . $result->errorMessage : '')];
            }

            $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->file($result->outputImagePath);
            if (!is_string($mime) || !isset($allowed[$mime])) {
                @unlink($result->outputImagePath);

                return ['ok' => false, 'message' => 'Unsupported preview image MIME type.'];
            }

            $previewDir = FolderEnum::DATA->absolute() . '/ai/previews';
            if (!is_dir($previewDir) && !@mkdir($previewDir, 0o775, true) && !is_dir($previewDir)) {
                @unlink($result->outputImagePath);

                return ['ok' => false, 'message' => 'Preview directory could not be created.'];
            }
            $fileName = bin2hex(random_bytes(8)) . '.' . $allowed[$mime];
            $destPath = $previewDir . '/' . $fileName;
            if (!@rename($result->outputImagePath, $destPath)) {
                $copied = @copy($result->outputImagePath, $destPath);
                @unlink($result->outputImagePath);
                if (!$copied) {
                    return ['ok' => false, 'message' => 'Preview image could not be saved.'];
                }
            }

            $oldPreview = basename((string) ($theme['previewImage'] ?? ''));
            if ($oldPreview !== '' && $oldPreview !== $fileName) {
                $oldPath = $previewDir . '/' . $oldPreview;
                if (is_file($oldPath)) {
                    @unlink($oldPath);
                }
            }

            self::incrementUsage();

            return ['ok' => true, 'previewImage' => $fileName];
        };

        return new AutoThemeService(
            store: self::configStore(),
            promptGenerator: new PromptGenerator(),
            previewGenerator: $previewGenerator,
            launcher: [self::class, 'launchAutoThemeWorker'],
            lockFile: FolderEnum::VAR->absolute() . '/ai-jobs/auto-theme.lock',
        );
    }

    /**
     * Starts bin/ai-worker.php detached (POSIX and Windows).
     */
    public static function launchWorker(string $jobId): void
    {
        if (!AiJobStore::isValidId($jobId)) {
            return;
        }
        self::spawnWorker($jobId);
    }

    public static function launchAutoThemeWorker(): void
    {
        self::spawnWorker('--auto-theme');
    }

    private static function spawnWorker(string $arg): void
    {
        $script = dirname(__DIR__, 2) . '/bin/ai-worker.php';
        if (PHP_SAPI === 'cli' && PHP_BINARY !== '') {
            $php = PHP_BINARY;
        } elseif (PHP_OS_FAMILY === 'Windows') {
            $candidate = PHP_BINDIR . '\\php.exe';
            $php = is_file($candidate) ? $candidate : 'php';
        } else {
            $candidate = PHP_BINDIR . '/php';
            $php = is_file($candidate) && is_executable($candidate) ? $candidate : 'php';
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $cmd = 'cmd /c start /B "" ' . escapeshellarg($php) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($arg) . ' > NUL 2>&1';
            $proc = proc_open(
                $cmd,
                [['file', 'NUL', 'r'], ['file', 'NUL', 'w'], ['file', 'NUL', 'w']],
                $pipes,
                null,
                null,
                ['bypass_shell' => true],
            );
            if (is_resource($proc)) {
                proc_close($proc);
            }

            return;
        }

        exec(escapeshellarg($php) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($arg) . ' < /dev/null > /dev/null 2>&1 &');
    }
}
