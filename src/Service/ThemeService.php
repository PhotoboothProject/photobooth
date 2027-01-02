<?php

namespace Photobooth\Service;

use Photobooth\Collage;
use Photobooth\Helper;
use Photobooth\Utility\PathUtility;
use ZipArchive;

class ThemeService
{
    private string $themeDirectory;
    /** @var string[] */
    private array $assetExtensions = [
        'png',
        'jpg',
        'jpeg',
        'gif',
        'webp',
        'svg',
        'avif',
        'heic',
        'bmp',
        // video assets (e.g. screensaver video)
        'mp4',
        'webm',
        'm4v',
        'mov',
        // font assets
        'ttf',
        'otf',
        'woff',
        'woff2',
    ];

    public function __construct()
    {
        $this->themeDirectory = PathUtility::getAbsolutePath('private/themes');

        if (!is_dir($this->themeDirectory)) {
            @mkdir($this->themeDirectory, 0775, true);
        }
    }

    public static function getInstance(): self
    {
        if (!isset($GLOBALS[self::class])) {
            $GLOBALS[self::class] = new self();
        }

        return $GLOBALS[self::class];
    }

    /**
     * @return array<string,array<string,mixed>>
     */
    public function getAll(): array
    {
        $directory = $this->themeDirectory;
        $themes = [];
        if (!is_dir($directory)) {
            return $themes;
        }

        $files = glob($directory . DIRECTORY_SEPARATOR . '*.theme.config.json');
        if ($files === false) {
            return $themes;
        }

        foreach ($files as $file) {
            $name = basename($file, '.theme.config.json');
            if (isset($themes[$name])) {
                continue;
            }

            $raw = @file_get_contents($file);
            if ($raw === false) {
                continue;
            }

            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                continue;
            }

            $themes[$name] = $decoded;
        }

        return $themes;
    }

    /**
     * @return array<string,mixed>|null
     */
    public function get(string $name): ?array
    {
        if ($name === '') {
            return null;
        }

        $file = $this->getFilePath($name);
        if (is_file($file)) {
            $raw = @file_get_contents($file);
            if ($raw !== false) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    return self::normalizeTheme($decoded);
                }
            }
        }

        return null;
    }

    /**
     * @param array<string,mixed> $data
     */
    public function save(string $name, array $data): void
    {
        if ($name === '') {
            return;
        }

        $file = $this->getFilePath($name);

        if (!is_dir($this->themeDirectory)) {
            @mkdir($this->themeDirectory, 0775, true);
        }

        @file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT));
    }

    public function delete(string $name): void
    {
        if ($name === '') {
            return;
        }

        $file = $this->getFilePath($name);
        if (is_file($file)) {
            @unlink($file);
        }

        $this->removeThemeSubdirectory($name, 'assets');
        $this->removeThemeSubdirectory($name, 'collage');
    }

    public static function getCollageTextPositionKeys(array $collage): array
    {
        $orientation = ($collage['orientation'] ?? null) === 'portrait' ? 'portrait' : 'landscape';

        return array_map(static fn (string $id): string => Collage::getTextPositionKey($id, $orientation), self::getLayoutIds($collage));
    }

    public static function mergeCollageTextPositions(array $positions, array $theme): array
    {
        $collage = $theme['collage'] ?? null;
        $transferred = $theme['textoncollage']['layout_text_positions'] ?? null;
        if (is_array($collage) && is_array($transferred)) {
            foreach (self::getCollageTextPositionKeys($collage) as $key) {
                if (is_array($transferred[$key] ?? null)) {
                    $positions[$key] = $transferred[$key];
                } else {
                    unset($positions[$key]);
                }
            }
        }

        return $positions;
    }

    public static function getRelativePictureTextPosition(array $source, array $target, array $theme): array
    {
        $themePicture = $theme['textonpicture'] ?? [];
        if (is_array($themePicture['relative_position'] ?? null)) {
            $source = $themePicture;
        }
        $position = is_array($source['relative_position'] ?? null) ? $source['relative_position'] : [];
        foreach (['x', 'y'] as $axis) {
            $key = 'location' . $axis;
            if (!isset($source[$key], $target[$key]) || (int) $target[$key] !== (int) $source[$key]) {
                unset($position[$axis], $position['offset_' . $axis], $position['span_' . $axis]);
            }
        }

        return isset($position['x']) || isset($position['y']) || ($position['scale_with_image'] ?? false) ? $position : [];
    }

    /** @return list<string> */
    private static function getLayoutIds(array $collage): array
    {
        $ids = is_array($collage['layouts_enabled'] ?? null) ? $collage['layouts_enabled'] : [];
        $ids[] = $collage['layout'] ?? '';
        $ids = array_map('trim', array_filter($ids, 'is_string'));

        return array_values(array_unique(array_filter($ids, static fn (string $id): bool => $id !== '')));
    }

    private static function normalizeTheme(array $theme): array
    {
        foreach (['layout', 'orientation', 'layouts_enabled', 'allow_selection'] as $key) {
            $legacyKey = 'collage[' . $key . ']';
            if (isset($theme[$legacyKey]) && !isset($theme['collage'][$key])) {
                $theme['collage'] = is_array($theme['collage'] ?? null) ? $theme['collage'] : [];
                $theme['collage'][$key] = $theme[$legacyKey];
            }
        }

        // Copy legacy v4 font colors from colors.* into empty fonts.* slots
        // so admin color inputs do not clear them to #000000 on load.
        return ConfigurationService::migrateLegacyFontColors($theme);
    }

    /**
     * @return array{success:bool,message?:string,file?:string,downloadName?:string}
     */
    public function exportTheme(string $name): array
    {
        $theme = $this->get($name);
        if ($theme === null) {
            return [
                'success' => false,
                'message' => 'Theme not found',
            ];
        }

        $safeName = $this->getSafeName($name);
        $tempZip = tempnam(sys_get_temp_dir(), 'theme_export_');
        if ($tempZip === false) {
            return [
                'success' => false,
                'message' => 'Unable to create temporary file',
            ];
        }

        $zip = new ZipArchive();
        if ($zip->open($tempZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            return [
                'success' => false,
                'message' => 'Unable to open archive',
            ];
        }

        // add theme config file at its project-relative location
        $themeRelativePath = 'private/themes/' . $safeName . '.theme.config.json';
        $themeJson = json_encode($theme, JSON_PRETTY_PRINT);
        if ($themeJson === false) {
            return [
                'success' => false,
                'message' => 'Unable to encode theme',
            ];
        }
        $zip->addFromString($themeRelativePath, $themeJson);

        $collage = is_array($theme['collage'] ?? null) ? $theme['collage'] : [];
        $orientation = ($collage['orientation'] ?? null) === 'portrait' ? 'portrait' : 'landscape';
        $assets = $this->collectAssetCandidates($theme);
        foreach (self::getLayoutIds($collage) as $id) {
            [$path, $layout, $relative] = Collage::readLayout($id, $orientation, [], $safeName);
            $absolute = $path === null ? false : realpath($path);
            if ($absolute !== false && $relative !== null && str_starts_with($relative, 'private/')
                && self::getPrivateRelativePath($absolute) !== null) {
                if ($layout === null) {
                    $zip->close();
                    @unlink($tempZip);
                    return ['success' => false, 'message' => 'Invalid collage layout JSON: ' . $relative];
                }
                $assets[$relative] = $absolute;
                $assets += $this->collectAssetCandidates($layout);
            }

            if (Collage::getCollageConfigCandidates($id, $orientation, $safeName)['layouts'] !== []) {
                $paths = [
                    !empty($layout['frame']) ? $layout['frame'] : ($collage['frame'] ?? ''),
                    !empty($layout['background']) ? $layout['background'] : ($collage['background'] ?? ''),
                ];
                foreach ($this->collectAssetCandidates($paths) as $media) {
                    $assets += $this->collectAssetCandidates([Helper::getPrefixedFile($media, $id)]);
                }
            }
        }
        foreach ($assets as $relative => $absolute) {
            $zip->addFile($absolute, $relative);
        }

        $zip->close();

        $downloadName = sprintf(
            'photobooth_theme_%s_%s.zip',
            $safeName,
            date('Ymd_His')
        );

        return [
            'success' => true,
            'file' => $tempZip,
            'downloadName' => $downloadName,
        ];
    }

    /**
     * @return array{success:bool,message?:string,name?:string,theme?:array<string,mixed>}
     */
    public function importTheme(string $zipPath, ?string $targetName = null): array
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return [
                'success' => false,
                'message' => 'Could not open archive',
            ];
        }

        // Find theme config in zip
        $themeEntry = null;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!is_array($stat)) {
                continue;
            }
            /** @var array{name:string} $stat */
            $nameInZip = $stat['name'];
            if (str_ends_with($nameInZip, '.theme.config.json')) {
                $themeEntry = [$i, $nameInZip];
                break;
            }
        }

        if ($themeEntry === null) {
            $zip->close();
            return [
                'success' => false,
                'message' => 'Archive does not contain a theme config',
            ];
        }

        [$themeFileIndex, $themeFilename] = $themeEntry;
        $themeContent = $zip->getFromIndex($themeFileIndex);
        if ($themeContent === false) {
            $zip->close();
            return [
                'success' => false,
                'message' => 'Unable to read theme config',
            ];
        }

        $themeData = json_decode($themeContent, true);
        if (!is_array($themeData)) {
            $zip->close();
            return [
                'success' => false,
                'message' => 'Invalid theme config JSON',
            ];
        }
        $themeData = self::normalizeTheme($themeData);

        $themeName = basename($themeFilename, '.theme.config.json');
        $requestedName = is_string($targetName) ? trim($targetName) : '';
        $effectiveName = $requestedName !== '' ? $requestedName : $themeName;
        $safeName = $this->getSafeName($effectiveName);
        $originalSafeName = $this->getSafeName($themeName);
        $originalAssetsPrefix = 'private/themes/' . $originalSafeName . '/assets/';
        $renamedAssetsPrefix = 'private/themes/' . $safeName . '/assets/';

        if ($originalAssetsPrefix !== $renamedAssetsPrefix) {
            $themeData = $this->rewriteThemeAssetPaths($themeData, $originalAssetsPrefix, $renamedAssetsPrefix);
        }

        $lockPath = $this->themeDirectory . DIRECTORY_SEPARATOR . '.import.lock';
        $lock = is_link($lockPath) ? false : @fopen($lockPath, 'c');
        try {
            if ($lock === false || !flock($lock, LOCK_EX)) {
                throw new \RuntimeException('Could not lock theme imports');
            }
            $this->importThemeFiles($zip, $themeFilename, $safeName, $themeData, $originalAssetsPrefix, $renamedAssetsPrefix);
        } catch (\RuntimeException | \JsonException $error) {
            return ['success' => false, 'message' => $error->getMessage()];
        } finally {
            if ($lock !== false) {
                fclose($lock);
            }
            $zip->close();
        }

        return ['success' => true, 'name' => $safeName, 'theme' => $themeData];
    }

    private function importThemeFiles(ZipArchive $zip, string $themeFilename, string $name, array $theme, string $from, string $to): void
    {
        $collage = is_array($theme['collage'] ?? null) ? $theme['collage'] : [];
        $orientation = ($collage['orientation'] ?? null) === 'portrait' ? 'portrait' : 'landscape';
        $originalCollagePrefix = 'private/themes/' . $originalSafeName . '/collage/';
        $renamedCollagePrefix = 'private/themes/' . $safeName . '/collage/';
        $layoutPaths = [];
        foreach (self::getLayoutIds($collage) as $id) {
            $sourceCandidates = Collage::getCollageConfigCandidates($id, $orientation, $originalSafeName);
            $targetCandidates = Collage::getCollageConfigCandidates($id, $orientation, $name);
            $layoutPaths[$id] = [
                'source' => array_merge($sourceCandidates['theme'], $sourceCandidates['layouts'], $sourceCandidates['legacy']),
                'target' => array_merge($targetCandidates['theme'], $targetCandidates['layouts'], $targetCandidates['legacy']),
            ];
        }
        $importableLayouts = $layoutPaths === [] ? [] : array_merge(...array_map(static fn (array $p): array => $p['source'], array_values($layoutPaths)));
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                continue;
            }
            $original = $stat['name'];
            $entryName = PathUtility::fixFilePath($original);
            if ($original === $themeFilename || !str_starts_with($entryName, 'private/') || str_ends_with($entryName, '/')
                || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $entryName) || strpbrk($entryName, "\0:") !== false) {
                continue;
            }
            $extension = strtolower(pathinfo($entryName, PATHINFO_EXTENSION));
            $isLayout = in_array($entryName, $importableLayouts, true);
            if (!$isLayout && !in_array($extension, $this->assetExtensions, true)) {
                continue;
            }
            if (str_starts_with($entryName, $from)) {
                $entryName = $to . substr($entryName, strlen($from));
            } elseif ($isLayout && $originalCollagePrefix !== $renamedCollagePrefix && str_starts_with($entryName, $originalCollagePrefix)) {
                $entryName = $renamedCollagePrefix . substr($entryName, strlen($originalCollagePrefix));
            }
            if (isset($entries[$entryName])) {
                throw new \RuntimeException('Duplicate theme asset: ' . $entryName);
            }
            $entries[$entryName] = [$i, $isLayout];
        }

        $root = PathUtility::getRootPath();
        $staged = [];
        $stagedLayouts = [];
        $published = [];
        try {
            foreach ($entries as $path => [$index, $isLayout]) {
                $content = $zip->getFromIndex($index);
                if ($content === false) {
                    throw new \RuntimeException('Could not read theme asset: ' . $path);
                }
                if ($isLayout) {
                    $layout = json_decode($content, true);
                    if (!is_array($layout)) {
                        throw new \RuntimeException('Invalid collage layout JSON: ' . $path);
                    }
                    if ($from !== $to) {
                        $content = json_encode($this->rewriteThemeAssetPaths($layout, $from, $to), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
                    }
                }
                $staged[$root . $path] = $this->stageImportFile($root . $path, $content);
                if ($isLayout) {
                    $stagedLayouts[$path] = $staged[$root . $path][0];
                }
            }
            foreach ($layoutPaths as $id => $paths) {
                if (array_intersect($paths['target'], array_keys($stagedLayouts)) === []) {
                    continue;
                }
                [, , $effectivePath] = Collage::readLayout((string) $id, $orientation, $stagedLayouts, $name);
                if ($effectivePath === null || !isset($stagedLayouts[$effectivePath])) {
                    throw new \RuntimeException('Local collage layout takes precedence over the imported layout: ' . $id);
                }
            }
            $target = $this->getFilePath($name);
            $staged[$target] = $this->stageImportFile($target, json_encode($theme, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            foreach ($staged as $target => [$file]) {
                if (!@rename($file, $target)) {
                    throw new \RuntimeException('Could not write theme asset: ' . self::getPrivateRelativePath($target));
                }
                $published[] = $target;
            }
        } catch (\RuntimeException | \JsonException $error) {
            $rollbackFailures = [];
            foreach (array_reverse($published) as $target) {
                $backup = $staged[$target][1];
                if ($backup === null ? !@unlink($target) : !@rename($backup, $target)) {
                    $rollbackFailures[] = self::getPrivateRelativePath($target);
                    $staged[$target][1] = null;
                }
            }
            if ($rollbackFailures !== []) {
                throw new \RuntimeException($error->getMessage() . '. Could not restore: ' . implode(', ', $rollbackFailures));
            }
            throw $error;
        } finally {
            foreach ($staged as [$file, $backup]) {
                if (is_file($file)) {
                    @unlink($file);
                }
                if ($backup !== null && is_file($backup)) {
                    @unlink($backup);
                }
            }
        }
    }

    /** @return array{string, ?string} */
    private function stageImportFile(string $target, string $content): array
    {
        $dir = dirname($target);
        $ancestor = $dir;
        while (!is_dir($ancestor) && !is_link($ancestor)) {
            $ancestor = dirname($ancestor);
        }
        $realAncestor = realpath($ancestor);
        if ($realAncestor === false || self::getPrivateRelativePath($realAncestor . DIRECTORY_SEPARATOR) === null
            || is_link($target) || (file_exists($target) && !is_file($target))
            || (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir))) {
            throw new \RuntimeException('Could not access theme asset: ' . self::getPrivateRelativePath($target));
        }

        $file = @tempnam($dir, '.theme-import-');
        $backup = is_file($target) ? @tempnam($dir, '.theme-backup-') : null;
        $perms = $backup === null ? 0666 & ~umask() : fileperms($target) & 0777;
        if ($file === false || $backup === false || ($backup !== null && (!@copy($target, $backup) || !@chmod($backup, $perms)))
            || @file_put_contents($file, $content) !== strlen($content) || !@chmod($file, $perms)) {
            if (is_string($file)) {
                @unlink($file);
            }
            if (is_string($backup)) {
                @unlink($backup);
            }
            throw new \RuntimeException('Could not stage theme asset: ' . self::getPrivateRelativePath($target));
        }

        return [$file, $backup];
    }

    private static function getPrivateRelativePath(string $path): ?string
    {
        $root = PathUtility::fixFilePath(PathUtility::getRootPath());
        $path = PathUtility::fixFilePath($path);

        return str_starts_with($path, $root . 'private/') ? substr($path, strlen($root)) : null;
    }

    private function getFilePath(string $name): string
    {
        $safeName = $this->getSafeName($name);

        return $this->themeDirectory . DIRECTORY_SEPARATOR . $safeName . '.theme.config.json';
    }

    private function getSafeName(string $name): string
    {
        $safeName = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $name);
        if ($safeName === null) {
            $safeName = '';
        }
        if ($safeName === '') {
            $safeName = 'theme';
        }

        return $safeName;
    }

    /**
     * @param array<array-key,mixed> $theme
     * @return array<string,string>
     */
    private function collectAssetCandidates(array $theme): array
    {
        $results = [];
        $this->walkThemeValues($theme, function (string $value) use (&$results) {
            $trimmed = trim($value);
            $pathPart = explode('?', $trimmed)[0];
            $extension = strtolower(pathinfo($pathPart, PATHINFO_EXTENSION));
            if ($extension === '' || !in_array($extension, $this->assetExtensions, true)) {
                return;
            }

            if (PathUtility::isUrl($pathPart)) {
                return;
            }

            try {
                $resolved = PathUtility::resolveFilePath($pathPart);
                $absolute = realpath($resolved);
                $relative = self::getPrivateRelativePath($resolved);
                if ($absolute === false || $relative === null || !is_file($absolute) || !is_readable($absolute)
                    || self::getPrivateRelativePath($absolute) === null) {
                    return;
                }
            } catch (\Throwable) {
                return;
            }

            $results[$relative] = $absolute;
        });

        return $results;
    }

    private function getAssetsDirectory(string $name): string
    {
        $safeName = $this->getSafeName($name);

        return $this->themeDirectory . DIRECTORY_SEPARATOR . $safeName . DIRECTORY_SEPARATOR . 'assets';
    }

    private function removeThemeSubdirectory(string $name, string $subdirectory): void
    {
        $safeName = $this->getSafeName($name);
        $targetDir = $this->themeDirectory . DIRECTORY_SEPARATOR . $safeName . DIRECTORY_SEPARATOR . $subdirectory;
        if (!is_dir($targetDir)) {
            return;
        }

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($targetDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($files as $fileinfo) {
            if ($fileinfo->isDir()) {
                @rmdir($fileinfo->getRealPath());
            } else {
                @unlink($fileinfo->getRealPath());
            }
        }

        @rmdir($targetDir);
        $themeDir = dirname($targetDir);
        $children = glob($themeDir . DIRECTORY_SEPARATOR . '*');
        if (is_dir($themeDir) && ($children === false || count($children) === 0)) {
            @rmdir($themeDir);
        }
    }

    /**
     * Walk nested theme array and call callback for each string value.
     *
     * @param array<array-key,mixed> $data
     * @param callable(string):void $callback
     */
    private function walkThemeValues(array $data, callable $callback): void
    {
        foreach ($data as $value) {
            if (is_array($value)) {
                $this->walkThemeValues($value, $callback);
                continue;
            }

            if (is_string($value)) {
                $callback($value);
            }
        }
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private function rewriteThemeAssetPaths(array $data, string $fromPrefix, string $toPrefix): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->rewriteThemeAssetPaths($value, $fromPrefix, $toPrefix);
                continue;
            }

            if (is_string($value) && str_starts_with($value, $fromPrefix)) {
                $data[$key] = $toPrefix . substr($value, strlen($fromPrefix));
            }
        }

        return $data;
    }
}
