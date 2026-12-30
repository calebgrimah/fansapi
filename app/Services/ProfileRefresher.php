<?php

namespace App\Services;

use App\Enums\RefreshOutcome;
use App\Models\Profile;
use App\Upstream\InvalidProfileResponse;
use App\Upstream\ProfileClient;
use App\Upstream\ProfileResponseParser;

/**
 * One upstream attempt: fetch -> classify -> validate -> persist.
 * Classification is the policy table the queue layer acts on:
 *
 *   transport error / timeout, 5xx (incl. empty body), 408 -> Transient   (retry, backoff)
 *   429 (with or without Retry-After)                     -> RateLimited (account cooldown)
 *   2xx that fails validation                             -> Invalid     (retry twice)
 *   other 4xx (401/403/404/410...), unexpected 3xx        -> Permanent   (no retry)
 *   2xx that validates                                    -> Success / Unchanged / Stale
 */
class ProfileRefresher
{
    public function __construct(
        private ProfileClient $client,
        private ProfileResponseParser $parser,
        private ProfileStore $store,
    ) {}

    public function attempt(Profile $profile, ?string $jobUuid, int $attemptNo): AttemptResult
    {
        $started = microtime(true);
        $response = $this->client->fetch($profile);
        $ms = fn () => (int) ((microtime(true) - $started) * 1000);
        $status = $response->status;

        [$outcome, $reason] = match (true) {
            $status === null => [RefreshOutcome::Transient, 'no response: '.($response->transportError ?? 'transport error')],
            $status === 429 => [RefreshOutcome::RateLimited, 'HTTP 429 rate limited'],
            $status >= 500 || $status === 408 => [RefreshOutcome::Transient, "HTTP $status".($response->body === '' ? ' (empty body)' : '')],
            $status >= 200 && $status < 300 => [null, null],
            default => [RefreshOutcome::Permanent, "HTTP $status"],
        };

        if ($outcome === null) {
            try {
                $parsed = $this->parser->parse($response->body);
            } catch (InvalidProfileResponse $e) {
                [$outcome, $reason] = [RefreshOutcome::Invalid, 'invalid response: '.$e->getMessage()];
            }

            if (isset($parsed)) {
                $outcome = $this->store->applyValid($profile->id, $parsed, $jobUuid, $attemptNo, $ms(), $status);

                return new AttemptResult($outcome ?? RefreshOutcome::Unchanged, $status, null, $parsed->revision, $ms());
            }
        }

        $this->store->recordFailure($profile->id, $outcome, $status, $reason, $jobUuid, $attemptNo, $ms());

        return new AttemptResult($outcome, $status, $reason, null, $ms(), $response->retryAfterSeconds);
    }
}
