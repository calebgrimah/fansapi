<?php

namespace App\Jobs\Middleware;

use App\Jobs\RefreshProfile;
use App\Services\AccountCooldown;
use App\Services\UpstreamCircuitBreaker;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

/**
 * Account & upstream isolation. Runs BEFORE the job body, never sleeps:
 *  1. global upstream breaker open -> release with delay (signing/gateway drift protection)
 *  2. account cooling after a 429  -> release with delay (no HTTP call, no worker held)
 *  3. else take one of N per-account concurrency slots; none free -> release 1-2s
 * N (3) < worker count (4), so a hot/failing account can never occupy every worker.
 * The slot has a TTL (job timeout + margin) so a killed worker cannot leak it forever.
 */
class AccountGate
{
    public function handle(RefreshProfile $job, callable $next): void
    {
        $account = $job->accountId;

        if (($globalLeft = UpstreamCircuitBreaker::remaining()) > 0) {
            $delay = $globalLeft + random_int(1, 3);
            Log::warning('global upstream breaker open, job deferred', $job->logContext() + [
                'event' => 'deferred_global_breaker',
                'retry_in' => $delay,
            ]);
            $job->release($delay);

            return;
        }

        if (($left = AccountCooldown::remaining($account)) > 0) {
            $delay = $left + random_int(0, 2);
            Log::info('account cooling, job deferred', $job->logContext() + ['event' => 'deferred_cooldown', 'retry_in' => $delay]);
            $job->release($delay);

            return;
        }

        Redis::funnel("fansapi:account:$account")
            ->limit(config('fansapi.queue.account_concurrency'))
            ->releaseAfter(config('fansapi.queue.overlap_lock_seconds'))
            ->block(0)
            ->then(
                fn () => $next($job),
                function () use ($job) {
                    $delay = random_int(1, 2);
                    Log::info('account at concurrency cap, job deferred', $job->logContext() + ['event' => 'deferred_cap', 'retry_in' => $delay]);
                    $job->release($delay);
                },
            );
    }
}
