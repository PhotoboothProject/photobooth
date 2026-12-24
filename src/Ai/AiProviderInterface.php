<?php

declare(strict_types=1);

namespace Photobooth\Ai;

interface AiProviderInterface
{
    public function driver(): string;

    /**
     * @param array<string, mixed> $providerConfig
     */
    public function transform(AiJob $job, array $providerConfig): AiResult;

    /**
     * @param array<string, mixed> $providerConfig
     * @return array{ok: bool, message: string}
     */
    public function testConnection(array $providerConfig): array;
}
