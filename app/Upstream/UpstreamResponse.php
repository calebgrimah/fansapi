<?php

namespace App\Upstream;

/** What came back (or didn't) from one upstream call. No Eloquent, no behaviour. */
final readonly class UpstreamResponse
{
    public function __construct(
        public ?int $status,             // null = no HTTP response (timeout / connection / size-cap error)
        public string $body = '',
        public ?string $transportError = null,
        public ?int $retryAfterSeconds = null,
        public bool $isChallenge = false,
    ) {}
}
