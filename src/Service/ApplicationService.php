<?php

namespace Photobooth\Service;

use Photobooth\Utility\PathUtility;

class ApplicationService
{
    private const GITHUB_REPO = 'PhotoboothProject/photobooth';

    protected string $version;
    protected string $packageVersion = '';
    protected bool $isDevBuild = false;

    public function __construct()
    {
        $this->version = $this->calculatePhotoboothVersion();
    }

    public function getTitle(): string
    {
        return 'Photobooth';
    }

    public function getVersion(): string
    {
        return $this->version;
    }

    public function isDevBuild(): bool
    {
        return $this->isDevBuild;
    }

    protected function calculatePhotoboothVersion(): string
    {
        $packageJsonPath = PathUtility::getRootPath() . DIRECTORY_SEPARATOR . 'package.json';
        if (!is_file($packageJsonPath)) {
            throw new \Exception('Package file not found.');
        }
        $packageContent = file_get_contents($packageJsonPath);
        if ($packageContent === false) {
            throw new \Exception('Error loading package file: ' . $packageJsonPath);
        }
        $package = json_decode($packageContent, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \Exception('Error decoding package file: ' . json_last_error_msg());
        }

        $this->packageVersion = (string) ($package['version'] ?? 'unknown');
        if (str_ends_with(strtolower($this->packageVersion), '-dev')) {
            $this->isDevBuild = true;
            return $this->getGitVersion();
        }

        $this->isDevBuild = false;
        return $this->packageVersion;
    }

    private function getGitVersion(): string
    {
        if (!function_exists('shell_exec')) {
            return 'dev';
        }
        $rootArg = escapeshellarg(PathUtility::getRootPath());
        $stderr = DIRECTORY_SEPARATOR === '\\' ? '2>NUL' : '2>/dev/null';
        $hash = trim((string) shell_exec('git -C ' . $rootArg . ' rev-parse --short HEAD ' . $stderr));
        $date = trim((string) shell_exec('git -C ' . $rootArg . ' log -1 --format=%cd --date=short ' . $stderr));

        if ($hash && $date) {
            return sprintf('%s-dev %s', $hash, $date);
        }

        return $hash ? sprintf('%s-dev', $hash) : 'dev';
    }

    /**
     * @return array<mixed>
     */
    protected function fetchGitHubJson(string $url): array
    {
        $options = [
            'http' => [
                'method' => 'GET',
                'header' => 'User-Agent: ' . self::GITHUB_REPO . "\r\n",
                'timeout' => 5,
            ],
        ];

        $context = stream_context_create($options);
        $content = @file_get_contents($url, false, $context);
        if ($content === false) {
            throw new \Exception('Failed to fetch data from GitHub API');
        }

        $data = json_decode($content, true);
        if (!is_array($data)) {
            throw new \Exception('Invalid data returned from GitHub API');
        }

        return $data;
    }

    protected function normalizeReleaseVersion(string $tagName): string
    {
        return ltrim(trim($tagName), 'vV');
    }

    protected function isPreReleaseVersion(string $version): bool
    {
        return (bool) preg_match('/-(?:alpha|beta|rc)(?:[.\-]?\d*)?$/i', trim($version));
    }

    protected function extractDevCommitSha(string $version): ?string
    {
        if (preg_match('/^([0-9a-f]{7,40})-dev\b/i', trim($version), $matches) === 1) {
            return strtolower($matches[1]);
        }

        return null;
    }

    protected function getLatestDevCommit(): string
    {
        $url = 'https://api.github.com/repos/' . self::GITHUB_REPO . '/branches/dev';
        $data = $this->fetchGitHubJson($url);
        $commit = $data['commit'] ?? null;
        if (!is_array($commit) || !isset($commit['sha']) || !is_string($commit['sha']) || $commit['sha'] === '') {
            throw new \Exception('Invalid branch data returned from GitHub API');
        }

        $shortSha = substr($commit['sha'], 0, 8);
        $rawDate = $commit['commit']['committer']['date'] ?? ($commit['commit']['author']['date'] ?? null);
        if (is_string($rawDate) && preg_match('/^\d{4}-\d{2}-\d{2}/', $rawDate, $matches) === 1) {
            return sprintf('%s-dev %s', $shortSha, $matches[0]);
        }

        return sprintf('%s-dev', $shortSha);
    }

    public function getLatestRelease(?bool $includePreReleases = null): string
    {
        if ($this->isDevBuild && $includePreReleases === null) {
            return $this->getLatestDevCommit();
        }

        $usePreReleases = $includePreReleases ?? $this->isPreReleaseVersion($this->version);
        if ($usePreReleases) {
            $url = 'https://api.github.com/repos/' . self::GITHUB_REPO . '/releases?per_page=20';
            $releases = $this->fetchGitHubJson($url);
            $bestVersion = null;
            foreach ($releases as $release) {
                if (!is_array($release) || !empty($release['draft'])) {
                    continue;
                }
                if (!isset($release['tag_name']) || !is_string($release['tag_name']) || $release['tag_name'] === '') {
                    continue;
                }
                $candidate = $this->normalizeReleaseVersion($release['tag_name']);
                if ($candidate === '') {
                    continue;
                }
                if ($bestVersion === null || version_compare($bestVersion, $candidate, '<')) {
                    $bestVersion = $candidate;
                }
            }
            if ($bestVersion === null) {
                throw new \Exception('No releases returned from GitHub API');
            }
            return $bestVersion;
        }

        $url = 'https://api.github.com/repos/' . self::GITHUB_REPO . '/releases/latest';
        $data = $this->fetchGitHubJson($url);
        if (!isset($data['tag_name']) || !is_string($data['tag_name']) || $data['tag_name'] === '') {
            throw new \Exception('Invalid data returned from GitHub API');
        }

        return $this->normalizeReleaseVersion($data['tag_name']);
    }

    /**
     * Check whether an update to the photobooth software is available.
     */
    public function checkUpdate(?string $remoteVersion = null): bool
    {
        try {
            $remoteVersion ??= $this->getLatestRelease();
            $localVersion = $this->getVersion();

            if ($this->isDevBuild) {
                $remoteSha = $this->extractDevCommitSha($remoteVersion);
                if ($remoteSha !== null) {
                    $localSha = $this->extractDevCommitSha($localVersion);
                    if ($localSha === null) {
                        return false;
                    }
                    $compareLength = min(strlen($localSha), strlen($remoteSha));
                    return substr($localSha, 0, $compareLength) !== substr($remoteSha, 0, $compareLength);
                }

                return $this->packageVersion !== '' && version_compare($this->packageVersion, $remoteVersion, '<');
            }

            return version_compare($localVersion, $remoteVersion, '<');
        } catch (\Exception $e) {
            return false;
        }
    }

    public static function getInstance(): self
    {
        if (!isset($GLOBALS[self::class])) {
            $GLOBALS[self::class] = new self();
        }

        return $GLOBALS[self::class];
    }
}
