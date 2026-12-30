<?php

namespace App\Services;

use Illuminate\Support\Facades\Redis;

/**
 * Per-account circuit breaker. After a 429, honours Retry-After if supplied (clamped
 * to retry_after_max_seconds) or cools for a randomised 3-8s when absent. Jobs for that
 * account are pushed back to the queue with a delay instead of calling upstream or
 * sleeping, so no worker is held. Randomisation prevents thundering-herd retries.
 */
class AccountCooldown
{
    public static function start(int $accountId, ?int $retryAfterSeconds = null): int
    {
        $max = (int) config('fansapi.upstream.retry_after_max_seconds', 300);
        $seconds = ($retryAfterSeconds !== null && $retryAfterSeconds > 0)
            ? min($retryAfterSeconds, $max)
            : random_int(config('fansapi.queue.cooldown_min'), config('fansapi.queue.cooldown_max'));

        Redis::setex(self::key($accountId), $seconds, '1');

        return $seconds;
    }

    public static function remaining(int $accountId): int
    {
        return max(0, (int) ceil(Redis::pttl(self::key($accountId)) / 1000));
    }

    private static function key(int $accountId): string
    {
        return "fansapi:cooldown:account:$accountId";
    }
}
