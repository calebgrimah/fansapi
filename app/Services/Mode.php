<?php

namespace App\Services;

use Illuminate\Support\Facades\Redis;

/**
 * "fixed" (default) or "legacy". The Redis override lets the workload flip long-lived
 * Horizon workers between before/after behaviour without restarting them.
 */
class Mode
{
    private const KEY = 'fansapi:mode';

    public static function isLegacy(): bool
    {
        return (Redis::get(self::KEY) ?: config('fansapi.mode')) === 'legacy';
    }

    public static function set(string $mode): void
    {
        Redis::set(self::KEY, $mode);
    }

    public static function clear(): void
    {
        Redis::del(self::KEY);
    }
}
