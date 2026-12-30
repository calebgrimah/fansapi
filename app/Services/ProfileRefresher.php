<?php

namespace App\Services;

use App\Enums\RefreshOutcome;
use App\Models\Profile;
use App\Upstream\Contracts\UpstreamDriver;
use App\Upstream\InvalidProfileResponse;
use App\Upstream\ProfileResponseParser;
use Carbon\CarbonImmutable;

/**
 * One upstream attempt: fetch -> classify -> validate -> persist.
 * Classification is the policy table the queue layer acts on:
 *
 *   transport error / timeout / oversized / 5xx / 408 / challenge -> Transient   (retry, backoff)
 *   429 (with or without Retry-After)                             -> RateLimited (account cooldown)
 *   2xx that fails validation                                     -> Invalid     (retry twice)
 *   401/403 across >=N accounts (signing/gateway drift)           -> Transient   (trips global breaker)
 *   isolated 4xx (401/403/404/410...), unexpected 3xx             -> Permanent   (no retry)
 *   2xx that validates                                            -> Success / Unchanged / Stale
 */
class ProfileRefresher
{
    public function __construct(
        private UpstreamDriver $client,
        private ProfileResponseParser $parser,
        private ProfileStore $store,
    ) {}

    public function attempt(Profile $profile, ?string $jobUuid, int $attemptNo): AttemptResult
    {
        $fetchStartedAt = CarbonImmutable::now();
        $started = microtime(true);
        $response = $this->client->fetch($profile);
        $ms = fn () => (int) ((microtime(true) - $started) * 1000);
        $status = $response->status;

        if ($response->isChallenge) {
            UpstreamCircuitBreaker::recordAuthFailure($profile->account_id);
            [$outcome, $reason] = [RefreshOutcome::Transient, "HTTP {$status} upstream challenge/HTML"];
        } elseif ($status === 401 || $status === 403) {
            $tripped = UpstreamCircuitBreaker::recordAuthFailure($profile->account_id);
            [$outcome, $reason] = $tripped
                ? [RefreshOutcome::Transient, "HTTP {$status} (global auth circuit breaker open)"]
                : [RefreshOutcome::Permanent, "HTTP {$status}"];
        } else {
            [$outcome, $reason] = match (true) {
                $status === null => [RefreshOutcome::Transient, 'no response: '.($response->transportError ?? 'transport error')],
                $status === 429 => [RefreshOutcome::RateLimited, 'HTTP 429 rate limited'],
                $status >= 500 || $status === 408 => [RefreshOutcome::Transient, "HTTP $status".($response->body === '' ? ' (empty body)' : '')],
                $status >= 200 && $status < 300 => [null, null],
                default => [RefreshOutcome::Permanent, "HTTP $status"],
            };
        }

        if ($outcome === null) {
            $requireRevision = config('fansapi.upstream.require_revision');
            if ($requireRevision === null) {
                $requireRevision = config('fansapi.upstream.driver', 'fake') !== 'live';
            }

            try {
                $parsed = $this->parser->parse($response->body, (bool) $requireRevision);
            } catch (InvalidProfileResponse $e) {
                [$outcome, $reason] = [RefreshOutcome::Invalid, 'invalid response: '.$e->getMessage()];
            }

            if (isset($parsed)) {
                $outcome = $this->store->applyValid($profile->id, $parsed, $jobUuid, $attemptNo, $ms(), $status, $fetchStartedAt);

                return new AttemptResult($outcome ?? RefreshOutcome::Unchanged, $status, null, $parsed->revision, $ms());
            }
        }

        $this->store->recordFailure($profile->id, $outcome, $status, $reason, $jobUuid, $attemptNo, $ms());

        return new AttemptResult($outcome, $status, $reason, null, $ms(), $response->retryAfterSeconds);
    }
}
