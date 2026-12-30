<?php

return [
    // "fixed" = the fix. "legacy" = reconstruction of the broken pre-incident handler,
    // kept only so the same workload can be replayed before/after. A runtime override
    // lives in Redis (see App\Services\Mode) so workers need no restart to switch.
    'mode' => env('FANSAPI_MODE', 'fixed'),

    // Fake upstream route is enabled in local/testing by default; opt-in elsewhere via env.
    'fake_upstream_enabled' => env('FANSAPI_FAKE_UPSTREAM'),

    'upstream' => [
        // "fake" = local incident fake (strict revision required); "live" = real HTTP gateway/upstream.
        'driver' => env('UPSTREAM_DRIVER', 'fake'),
        'base_url' => env('UPSTREAM_BASE_URL', 'http://web:8000/fake-upstream'),
        'path_template' => env('UPSTREAM_PATH_TEMPLATE', '/api2/v2/users/{username}'),
        'token' => env('UPSTREAM_TOKEN', ''),
        'proxy' => env('UPSTREAM_PROXY'),  // optional HTTP/SOCKS proxy URL for egress routing
        'require_revision' => env('UPSTREAM_REQUIRE_REVISION'), // null => true for fake, false for live
        'timeout' => 10,                // total HTTP timeout, seconds (must stay < job timeout)
        'connect_timeout' => 3,
        'max_response_bytes' => 1_048_576, // 1 MiB cap: prevents giant HTML/error pages from OOMing workers
        'retry_after_max_seconds' => 300,  // clamp upstream Retry-After header to a sane ceiling
        'headers' => array_filter([
            'User-Agent' => env('UPSTREAM_USER_AGENT'),
            'app-token' => env('UPSTREAM_APP_TOKEN'),
            'x-bc' => env('UPSTREAM_X_BC'),
            'Cookie' => env('UPSTREAM_COOKIE'),
        ], fn ($v) => is_string($v) && $v !== ''),
    ],

    'refresh' => [
        'threshold' => 100_000,   // strictly above => hot group; exactly 100,000 is cold
        'hot_hours' => 24,
        'cold_hours' => 72,
        'failure_backoff_minutes' => 15,   // after a job gives up (transient/invalid)
        'permanent_backoff_hours' => 6,    // after a permanent failure (404/401/403...)
    ],

    // Only used by the reconstructed legacy handler: sleeps inline when it sees a 429.
    'legacy' => ['rate_limit_sleep' => [3, 8], 'inline_tries' => 3],

    'queue' => [
        'job_timeout' => 30,             // seconds; < worker timeout (35) < retry_after (90)
        'overlap_lock_seconds' => 45,    // > job_timeout, < retry_after
        'account_concurrency' => 3,      // max concurrent jobs per account; < 4 workers so one account can never take them all
        'cooldown_min' => 3,             // 429 cooldown, randomised in [min, max] seconds
        'cooldown_max' => 8,
        'max_transient' => 4,            // timeouts/5xx tolerated per job before it gives up
        'max_invalid' => 2,              // malformed 200s tolerated before giving up
        'retry_until_minutes' => 30,     // hard ceiling on how long one job may keep retrying
        'claim_ttl_minutes' => 45,       // > retry_until; a claim older than this is considered lost
        'schedule_batch' => 500,
        'global_breaker_account_threshold' => 3,  // distinct accounts hitting 401/403/challenge to trip global breaker
        'global_breaker_window_seconds' => 60,
        'global_breaker_cooldown_seconds' => 30,
    ],
];
