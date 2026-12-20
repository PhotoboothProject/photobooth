<?php

declare(strict_types=1);

namespace Photobooth\Ai;

final readonly class AiJob
{
    /**
     * @param array<string, mixed> $providerOptions
     */
    public function __construct(
        public string $jobId,
        public string $clientRequestId,
        public string $sourceImagePath,
        public string $themeId,
        public string $prompt,
        public string $negativePrompt = '',
        public string $aspectRatio = '3:2',
        public float $strength = 0.75,
        public bool $applyFrameToResult = false,
        public int $timeoutSeconds = 45,
        public array $providerOptions = [],
    ) {
    }
}
