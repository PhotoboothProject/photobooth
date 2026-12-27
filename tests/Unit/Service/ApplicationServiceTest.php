<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use Photobooth\Service\ApplicationService;

final class ApplicationServiceTest extends TestCase
{
    public function testStableBuildUsesLatestStableReleaseOnly(): void
    {
        $requestedUrls = new \ArrayObject();
        $service = $this->createStubService(
            version: '4.5.1',
            isDevBuild: false,
            responses: [
                'https://api.github.com/repos/PhotoboothProject/photobooth/releases/latest' => [
                    'tag_name' => 'v4.5.1',
                ],
            ],
            requestedUrls: $requestedUrls
        );

        self::assertSame('4.5.1', $service->getLatestRelease());
        self::assertFalse($service->checkUpdate('4.5.1'));
        self::assertTrue($service->checkUpdate('5.0.0'));
        self::assertSame(
            ['https://api.github.com/repos/PhotoboothProject/photobooth/releases/latest'],
            $requestedUrls->getArrayCopy()
        );
    }

    public function testPreReleaseBuildFindsNewerPreReleaseAndIgnoresDrafts(): void
    {
        $service = $this->createStubService(
            version: '5.0.0-beta1',
            isDevBuild: false,
            responses: [
                'https://api.github.com/repos/PhotoboothProject/photobooth/releases?per_page=20' => [
                    ['tag_name' => 'v4.5.1', 'draft' => false, 'prerelease' => false],
                    ['tag_name' => 'v5.0.0-beta1', 'draft' => false, 'prerelease' => true],
                    ['tag_name' => '5.0.0-beta2', 'draft' => false, 'prerelease' => true],
                    ['tag_name' => 'v5.0.0-rc1', 'draft' => true, 'prerelease' => true],
                ],
            ]
        );

        $latest = $service->getLatestRelease();
        self::assertSame('5.0.0-beta2', $latest);
        self::assertTrue($service->checkUpdate($latest));
        self::assertFalse($service->checkUpdate('4.5.1'));
        self::assertFalse($service->checkUpdate('5.0.0-beta1'));
        self::assertTrue($service->checkUpdate('5.0.0'));
    }

    public function testDevBuildChecksDevBranchCommits(): void
    {
        $service = $this->createStubService(
            version: 'a7d0b2f0-dev 2026-12-27',
            isDevBuild: true,
            responses: [
                'https://api.github.com/repos/PhotoboothProject/photobooth/branches/dev' => [
                    'commit' => [
                        'sha' => 'a7d0b2f0f2843625f9432f0c99abd6aff9b5d8ed',
                        'commit' => [
                            'committer' => ['date' => '2026-12-27T12:00:00Z'],
                        ],
                    ],
                ],
            ]
        );

        $latest = $service->getLatestRelease();
        self::assertSame('a7d0b2f0-dev 2026-12-27', $latest);
        self::assertFalse($service->checkUpdate($latest));
        self::assertFalse($service->checkUpdate('a7d0b2f-dev 2026-12-27'));
        self::assertTrue($service->checkUpdate('b1234567-dev 2026-12-28'));
        self::assertFalse($service->checkUpdate('4.5.1'));
        self::assertTrue($service->checkUpdate('5.0.0-beta1'));
        self::assertTrue($service->checkUpdate('5.0.0'));
    }

    public function testDevBuildWithoutLocalHashReportsNoUpdate(): void
    {
        $service = $this->createStubService(
            version: 'dev',
            isDevBuild: true,
            responses: []
        );

        self::assertFalse($service->checkUpdate('b1234567-dev 2026-12-28'));
    }

    public function testCurrentVersionMatchesBuildChannel(): void
    {
        $packageJson = file_get_contents(dirname(__DIR__, 3) . '/package.json');
        self::assertIsString($packageJson);
        $packageVersion = json_decode($packageJson, true, 512, JSON_THROW_ON_ERROR)['version'];
        self::assertIsString($packageVersion);

        $service = new ApplicationService();
        if (!str_ends_with(strtolower($packageVersion), '-dev')) {
            self::assertFalse($service->isDevBuild());
            self::assertSame($packageVersion, $service->getVersion());
            return;
        }

        self::assertTrue($service->isDevBuild());
        self::assertSame(trim($service->getVersion()), $service->getVersion());
        self::assertMatchesRegularExpression('/^(?:[0-9a-f]{7,40}-dev(?:\s+\d{4}-\d{2}-\d{2})?|dev)$/i', $service->getVersion());
    }

    public function testPreReleaseHandlesAlphaAndRcVersions(): void
    {
        $alphaService = $this->createStubService(
            version: '5.0.0-alpha1',
            isDevBuild: false,
            responses: [
                'https://api.github.com/repos/PhotoboothProject/photobooth/releases?per_page=20' => [
                    ['tag_name' => 'v5.0.0-alpha1', 'draft' => false, 'prerelease' => true],
                    ['tag_name' => 'v5.0.0-rc.1', 'draft' => false, 'prerelease' => true],
                ],
            ]
        );
        self::assertSame('5.0.0-rc.1', $alphaService->getLatestRelease());
        self::assertTrue($alphaService->checkUpdate('5.0.0-rc.1'));
    }

    public function testEmptyReleaseListThrowsException(): void
    {
        $service = $this->createStubService(
            version: '5.0.0-beta1',
            isDevBuild: false,
            responses: [
                'https://api.github.com/repos/PhotoboothProject/photobooth/releases?per_page=20' => [
                    ['tag_name' => 'v5.0.0-beta2', 'draft' => true, 'prerelease' => true],
                ],
            ]
        );

        $this->expectException(\Exception::class);
        $service->getLatestRelease();
    }

    public function testMissingDevCommitShaThrowsException(): void
    {
        $service = $this->createStubService(
            version: 'a7d0b2f0-dev 2026-12-27',
            isDevBuild: true,
            responses: [
                'https://api.github.com/repos/PhotoboothProject/photobooth/branches/dev' => [
                    'commit' => [],
                ],
            ]
        );

        $this->expectException(\Exception::class);
        $service->getLatestRelease();
    }

    /**
     * @param array<string, array<mixed>> $responses
     * @param \ArrayObject<int, string>|null $requestedUrls
     */
    private function createStubService(
        string $version,
        bool $isDevBuild,
        array $responses,
        ?\ArrayObject $requestedUrls = null
    ): ApplicationService {
        $requestedUrls ??= new \ArrayObject();

        return new class ($version, $isDevBuild, $responses, $requestedUrls) extends ApplicationService {
            /**
             * @param array<string, array<mixed>> $responses
             * @param \ArrayObject<int, string> $requestedUrls
             */
            public function __construct(
                string $version,
                bool $isDevBuild,
                private array $responses,
                private \ArrayObject $requestedUrls
            ) {
                $this->version = $version;
                $this->isDevBuild = $isDevBuild;
                $this->packageVersion = $isDevBuild ? '5.0.0-dev' : $version;
            }

            /**
             * @return array<mixed>
             */
            protected function fetchGitHubJson(string $url): array
            {
                $this->requestedUrls->append($url);
                if (!isset($this->responses[$url])) {
                    throw new \RuntimeException('Unexpected URL: ' . $url);
                }
                return $this->responses[$url];
            }
        };
    }
}
