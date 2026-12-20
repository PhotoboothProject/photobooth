<?php

declare(strict_types=1);

namespace Photobooth\Ai;

interface ModelListingProviderInterface
{
    /**
     * @param array<string, mixed> $providerConfig
     * @return array{ok: bool, models: list<string>, message: string}
     */
    public function listModels(array $providerConfig): array;
}
