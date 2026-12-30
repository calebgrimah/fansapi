<?php

namespace App\Legacy;

use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Upstream\ProfileClient;

/**
 * RECONSTRUCTION of the handler that was in production when the incident started.
 * Kept only to reproduce the failure and to replay the workload "before".
 * Do not reuse. Its bugs, in order of damage:
 *
 *  1. `$json['likes'] ?? 0`: the new response shape (profile.likes), an error body, an
 *     empty body or a missing field all become likes = 0, and 0 is written.
 *  2. Every response, including 429/500/garbage, is stamped as a successful refresh,
 *     so last_success_at lies and the profile is rescheduled 24/72h away.
 *  3. revision is ignored: a late, older response overwrites newer data.
 *  4. On 429 it sleeps inside the worker. With no per-account limit, one rate-limited
 *     account pins every worker while other accounts' jobs age in the queue.
 */
class LegacyProfileHandler
{
    public function handle(Profile $profile, ProfileClient $client, ?string $jobUuid = null, int $attempt = 1): void
    {
        $started = microtime(true);
        $cfg = config('fansapi.legacy');

        for ($i = 0; $i < $cfg['inline_tries']; $i++) {
            $response = $client->fetch($profile);
            if ($response->status !== 429) {
                break;
            }
            sleep(random_int(...$cfg['rate_limit_sleep']));
        }

        $json = json_decode($response->body, true);
        $likes = $json['likes'] ?? 0;                                   // <-- BUG 1

        $profile->update([
            'likes' => $likes,
            'last_attempt_at' => now(),
            'last_attempt_status' => 'success',                         // <-- BUG 2
            'last_success_at' => now(),
            'consecutive_failures' => 0,
            'next_refresh_at' => Profile::nextRefreshAt($likes),
            'refresh_queued_at' => null,
        ]);

        RefreshAttempt::create([
            'profile_id' => $profile->id,
            'account_id' => $profile->account_id,
            'job_uuid' => $jobUuid,
            'attempt_no' => $attempt,
            'outcome' => 'success',
            'http_status' => $response->status,
            'likes' => $likes,
            'duration_ms' => (int) ((microtime(true) - $started) * 1000),
        ]);
    }
}
