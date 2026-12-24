<?php

declare(strict_types=1);

namespace Photobooth\Ai;

/** @phpstan-import-type ModelListing from ModelListingProviderInterface */
final class OpenAiImageAdapter implements AiProviderInterface, ModelListingProviderInterface
{
    private const DEFAULT_BASE_URL = 'https://api.openai.com/v1';

    private OpenAiCompatibleAdapter $delegate;

    /**
     * @param (callable(string, string, list<string>, array<string, mixed>|string|null, int): array{status: int, body: string, error: ?string, timedOut: bool})|null $httpClient
     */
    public function __construct(?callable $httpClient = null, ?UrlGuard $urlGuard = null)
    {
        $this->delegate = new OpenAiCompatibleAdapter($httpClient, $urlGuard);
    }

    public function driver(): string
    {
        return 'openai';
    }

    /**
     * @param array<string, mixed> $providerConfig
     */
    public function transform(AiJob $job, array $providerConfig): AiResult
    {
        return $this->delegate->transform($job, $this->normalizeConfig($providerConfig));
    }

    /**
     * @param array<string, mixed> $providerConfig
     * @return array{ok: bool, message: string}
     */
    public function testConnection(array $providerConfig): array
    {
        return $this->delegate->testConnection($this->normalizeConfig($providerConfig));
    }

    /**
     * @param array<string, mixed> $providerConfig
     * @return ModelListing
     */
    public function listModels(array $providerConfig): array
    {
        return $this->delegate->listModels($this->normalizeConfig($providerConfig));
    }

    /**
     * @param array<string, mixed> $providerConfig
     * @return array<string, mixed>
     */
    private function normalizeConfig(array $providerConfig): array
    {
        $config = $providerConfig;
        $baseUrl = trim((string) ($providerConfig['baseUrl'] ?? ''));
        $config['baseUrl'] = $baseUrl !== '' ? $baseUrl : self::DEFAULT_BASE_URL;
        $config['editsPath'] = '/images/edits';
        $config['requireApiKey'] = true;
        $config['id'] = (string) ($providerConfig['id'] ?? 'openai-primary');

        return $config;
    }
}
