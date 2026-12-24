<?php

declare(strict_types=1);

namespace Photobooth\Ai;

/**
 * @phpstan-type ModelDetails array{name?: string, kind?: 'image'|'text'|'other', resolutions?: list<string>}
 * @phpstan-type ModelListing array{ok: bool, models: list<string>, message: string, modelDetails?: array<int|string, ModelDetails>}
 */
interface ModelListingProviderInterface
{
    /**
     * @param array<string, mixed> $providerConfig
     * @return ModelListing
     */
    public function listModels(array $providerConfig): array;
}
