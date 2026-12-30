<?php

namespace App\Jobs;

use App\Enums\RefreshOutcome;
use App\Jobs\Middleware\AccountGate;
use App\Legacy\LegacyProfileHandler;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Services\AccountCooldown;
use App\Services\Mode;
use App\Services\ProfileRefresher;
use App\Services\ProfileStore;
use App\Upstream\ProfileClient;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A job finishing is NOT a refresh succeeding. This job's contract:
 *  - success/unchanged/stale -> done
 *  - 429                     -> account cooldown, re-queued with delay (no attempt burned)
 *  - transient / invalid     -> re-queued with jittered exponential backoff, up to a per-outcome limit
 *  - permanent               -> fail immediately, no retry
 *  - anything else that kills the job (timeout, retryUntil) lands in failed()
 * Whatever happens, the profile's last valid data is only ever changed by ProfileStore.
 */
class RefreshProfile implements ShouldQueue
{
    use Queueable;

    /** Hard stop for one attempt. HTTP timeout (10s) < this (30) < worker timeout (35) < retry_after (90). */
    public int $timeout = 30;

    public bool $failOnTimeout = true;

    /**
     * Laravel's attempt counter also counts 429 deferrals, so it cannot express "give up after 4
     * real failures". Attempts are therefore unlimited by count and bounded by retryUntil (time)
     * plus our own per-outcome counts from refresh_attempts (see failuresSoFar()).
     */
    public int $tries = 0;

    public function __construct(public int $profileId, public int $accountId) {}

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(config('fansapi.queue.retry_until_minutes'));
    }

    public function middleware(): array
    {
        if (Mode::isLegacy()) {
            return [];
        }

        return [
            // Same profile never runs twice at once. Runs BEFORE AccountGate so duplicates are
            // dropped immediately without consuming an account funnel slot or getting re-released.
            // dontRelease: the duplicate is dropped, the running attempt owns the work. Lock
            // expiry (45s) > job timeout (30s) so it cannot lapse under a live run, and <
            // retry_after (90s) so a crashed run does not block the redelivery.
            (new WithoutOverlapping("profile-{$this->profileId}"))
                ->expireAfter(config('fansapi.queue.overlap_lock_seconds'))
                ->dontRelease(),
            new AccountGate,
        ];
    }

    public function handle(ProfileClient $client, ProfileRefresher $refresher, ProfileStore $store): void
    {
        $profile = Profile::find($this->profileId);
        if (! $profile) {
            return;
        }

        if (Mode::isLegacy()) {
            (new LegacyProfileHandler)->handle($profile, $client, $this->uuid(), $this->attemptNo());

            return;
        }

        $result = $refresher->attempt($profile, $this->uuid(), $this->attemptNo());

        Log::log($result->outcome->isFailure() ? 'warning' : 'info', 'refresh attempt', $this->logContext() + [
            'event' => 'attempt',
            'outcome' => $result->outcome->value,
            'http_status' => $result->httpStatus,
            'revision' => $result->revision,
            'duration_ms' => $result->durationMs,
            'reason' => $result->reason,
        ]);

        switch ($result->outcome) {
            case RefreshOutcome::Success:
            case RefreshOutcome::Unchanged:
            case RefreshOutcome::Stale:
                // Claim (refresh_queued_at) was already cleared atomically inside ProfileStore::applyValid().
                break;

            case RefreshOutcome::RateLimited:
                $delay = AccountCooldown::start($this->accountId, $result->retryAfterSeconds) + random_int(0, 2);
                Log::warning('account rate limited', $this->logContext() + [
                    'event' => 'cooldown_started',
                    'retry_in' => $delay,
                    'retry_after_header' => $result->retryAfterSeconds,
                ]);
                $this->release($delay);
                break;

            case RefreshOutcome::Invalid:
            case RefreshOutcome::Transient:
                $n = $this->failuresSoFar($result->outcome);
                $limit = config($result->outcome === RefreshOutcome::Invalid ? 'fansapi.queue.max_invalid' : 'fansapi.queue.max_transient');
                if ($n >= $limit) {
                    $this->fail(new UpstreamFailure("gave up after $n {$result->outcome->value} failures: {$result->reason}"));
                    break;
                }
                // jittered exponential backoff on the REAL failure count: 3-5s, 6-10s, 12-20s...
                $this->release(random_int(3, 5) * (2 ** ($n - 1)));
                break;

            case RefreshOutcome::Permanent:
                $this->fail(new PermanentUpstreamFailure($result->reason));
                break;
        }
    }

    /** Terminal failure (retries exhausted, permanent, timeout, retryUntil). Runs once per job. */
    public function failed(Throwable $e): void
    {
        $store = app(ProfileStore::class);
        $cfg = config('fansapi.refresh');

        $next = $e instanceof PermanentUpstreamFailure
            ? now()->addHours($cfg['permanent_backoff_hours'])
            : now()->addMinutes($cfg['failure_backoff_minutes']);

        if (! $e instanceof UpstreamFailure) {
            // Timeout / retryUntil / unexpected error: handle() never recorded it.
            $store->recordFailure($this->profileId, RefreshOutcome::Transient, null,
                'job failed: '.class_basename($e).': '.$e->getMessage(), $this->uuid(), $this->attemptNo(), 0, $next);
        }

        $store->release($this->profileId, $next);

        Log::error('refresh job gave up', $this->logContext() + [
            'event' => 'job_failed',
            'exception' => class_basename($e),
            'reason' => $e->getMessage(),
            'next_refresh_at' => $next->toIso8601String(),
        ]);
    }

    public function logContext(): array
    {
        return [
            'account_id' => $this->accountId,
            'profile_id' => $this->profileId,
            'job_uuid' => $this->uuid(),
            'attempt' => $this->attemptNo(),
        ];
    }

    private function uuid(): ?string
    {
        return $this->job?->uuid();
    }

    private function attemptNo(): int
    {
        return $this->job?->attempts() ?? 1;
    }

    /** Failures of this kind recorded for this job (including the one just recorded). */
    private function failuresSoFar(RefreshOutcome $outcome): int
    {
        return $this->uuid()
            ? RefreshAttempt::where('job_uuid', $this->uuid())->where('outcome', $outcome->value)->count()
            : 1;
    }
}
