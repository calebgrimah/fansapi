<?php

namespace App\Enums;

/** What one upstream attempt amounted to. Stored in refresh_attempts.outcome. */
enum RefreshOutcome: string
{
    case Success = 'success';          // valid response, newer revision accepted
    case Unchanged = 'unchanged';      // valid response, same revision: data confirmed current
    case Stale = 'stale';              // valid response, OLDER revision: discarded
    case RateLimited = 'rate_limited'; // HTTP 429
    case Transient = 'transient';      // timeout / connection / 5xx
    case Invalid = 'invalid';          // 2xx but body failed validation
    case Permanent = 'permanent';      // 401/403/404/410/other 4xx

    /** Counts as a successful refresh (the data was verified current). */
    public function isRefresh(): bool
    {
        return $this === self::Success || $this === self::Unchanged;
    }

    public function isFailure(): bool
    {
        return in_array($this, [self::RateLimited, self::Transient, self::Invalid, self::Permanent], true);
    }
}
