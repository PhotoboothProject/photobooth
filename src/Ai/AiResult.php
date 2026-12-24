<?php

declare(strict_types=1);

namespace Photobooth\Ai;

final readonly class AiResult
{
    public function __construct(
        public bool $ok,
        public string $status = 'completed',
        public ?string $outputImagePath = null,
        public ?string $mimeType = null,
        public ?string $usedProviderId = null,
        public int $durationMs = 0,
        public ?string $providerRequestId = null,
        public ?string $errorCode = null,
        public ?string $errorMessage = null,
        public ?string $text = null,
        public ?string $outputImageBytes = null,
    ) {
    }
}
