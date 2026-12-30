<?php

namespace App\Services;

use Illuminate\Support\Facades\Redis;

/**
 * Global upstream circuit breaker for systemic auth/challenge failures (e.g. rotated
 * signing rules or upstream gateway outage).
 *
 * Unlike a single-profile 404 (which is permanent for that profile), seeing 401/403 or
 * anti-bot HTML challenges across multiple distinct accounts within a short window
 * indicates a global upstream issue. Tripping the breaker pauses outbound calls via
 * AccountGate deferrals instead of marking thousands of healthy profiles permanently
 * failed for 6 hours.
 */
class UpstreamCircuitBreaker
{
    private const OPEN_KEY = 'fansapi:circuit:upstream:open';
    private const ACCOUNTS_KEY = 'fansapi:circuit:upstream:auth_accounts';

    public static function recordAuthFailure(int $accountId): bool
    {
        $threshold = (int) config('fansapi.queue.global_breaker_account_threshold', 3);
        $window = (int) config('fansapi.queue.global_breaker_window_seconds', 60);
        $cooldown = (int) config('fansapi.queue.global_breaker_cooldown_seconds', 30);

        Redis::sadd(self::ACCOUNTS_KEY, (string) $accountId);
        Redis::expire(self::ACCOUNTS_KEY, $window);

        if ((int) Redis::scard(self::ACCOUNTS_KEY) >= $threshold) {
            Redis::setex(self::OPEN_KEY, $cooldown, '1');

            return true;
        }

        return false;
    }

    public static function remaining(): int
    {
        return max(0, (int) ceil(Redis::pttl(self::OPEN_KEY) / 1000));
    }

    public static function reset(): void
    {
        Redis::del(self::OPEN_KEY, self::ACCOUNTS_KEY);
    }
}
