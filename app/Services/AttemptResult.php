<?php

namespace App\Services;

use App\Enums\RefreshOutcome;

final readonly class AttemptResult
{
    public function __construct(
        public RefreshOutcome $outcome,
        public ?int $httpStatus,
        public ?string $reason = null,
        public ?int $revision = null,
        public int $durationMs = 0,
        public ?int $retryAfterSeconds = null,
    ) {}
}
