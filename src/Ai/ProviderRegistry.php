<?php

declare(strict_types=1);

namespace Photobooth\Ai;

use InvalidArgumentException;

final class ProviderRegistry
{
    /** @var array<string, AiProviderInterface> */
    private array $providers = [];

    public function register(AiProviderInterface $provider): void
    {
        $this->providers[$provider->driver()] = $provider;
    }

    public function has(string $driver): bool
    {
        return isset($this->providers[$driver]);
    }

    public function get(string $driver): AiProviderInterface
    {
        if (!isset($this->providers[$driver])) {
            throw new InvalidArgumentException(sprintf('Unknown AI provider driver: %s', $driver));
        }

        return $this->providers[$driver];
    }

    /**
     * @return array<string, AiProviderInterface>
     */
    public function all(): array
    {
        return $this->providers;
    }
}
