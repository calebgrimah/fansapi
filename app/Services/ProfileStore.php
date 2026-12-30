<?php

namespace App\Services;

use App\Enums\RefreshOutcome;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Upstream\ParsedProfile;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The only place that writes refresh results. Every write takes a row lock on the profile
 * and happens in one transaction together with its refresh_attempts row, so:
 *  - concurrent/duplicate jobs serialise on the row; the revision comparison is then made
 *    against the committed value, never a stale read;
 *  - a crash cannot leave "profile updated, attempt missing" (or the reverse).
 */
class ProfileStore
{
    /** Apply a VALIDATED response. Never called with anything but a ParsedProfile. */
    public function applyValid(
        int $profileId,
        ParsedProfile $r,
        ?string $jobUuid,
        int $attemptNo,
        int $durationMs,
        int $httpStatus = 200,
        ?CarbonInterface $fetchStartedAt = null,
    ): ?RefreshOutcome {
        return DB::transaction(function () use ($profileId, $r, $jobUuid, $attemptNo, $durationMs, $httpStatus, $fetchStartedAt) {
            $p = Profile::whereKey($profileId)->lockForUpdate()->first();
            if (! $p) {
                return null;
            }

            if ($r->revision !== null) {
                $outcome = match (true) {
                    $r->revision > $p->revision => RefreshOutcome::Success,
                    $r->revision === $p->revision => RefreshOutcome::Unchanged,
                    default => RefreshOutcome::Stale,
                };
            } else {
                // Live upstream without synthetic revision: fence using monotonic fetch-start timestamp.
                $startedAt = $fetchStartedAt ?? now();
                $outcome = ($p->last_fetched_at !== null && $startedAt->lt($p->last_fetched_at))
                    ? RefreshOutcome::Stale
                    : RefreshOutcome::Success;
            }

            $update = [
                'last_attempt_at' => now(),
                'last_attempt_status' => $outcome->value,
                'refresh_queued_at' => null,
            ];

            if ($outcome === RefreshOutcome::Success) {
                $update += [
                    'likes' => $r->likes,
                    'revision' => $r->revision ?? $p->revision,
                    'last_fetched_at' => $fetchStartedAt ?? now(),
                    'name' => $r->name ?? $p->name,
                    'about' => $r->about ?? $p->about,
                    'avatar' => $r->avatar ?? $p->avatar,
                    'header' => $r->header ?? $p->header,
                    'posts_count' => $r->postsCount ?? $p->posts_count,
                    'photos_count' => $r->photosCount ?? $p->photos_count,
                    'videos_count' => $r->videosCount ?? $p->videos_count,
                    'subscribe_price' => $r->subscribePrice ?? $p->subscribe_price,
                    'is_verified' => $r->isVerified ?? $p->is_verified,
                    'location' => $r->location ?? $p->location,
                    'website' => $r->website ?? $p->website,
                    'payload' => $r->payload,
                ];
            }

            if ($outcome->isRefresh()) {
                // Same revision still proves the stored data is current, so the schedule advances
                // (otherwise an unchanged profile would be re-queued every minute).
                $update += [
                    'last_success_at' => now(),
                    'consecutive_failures' => 0,
                    'next_refresh_at' => Profile::nextRefreshAt($outcome === RefreshOutcome::Success ? $r->likes : (int) $p->likes),
                ];
            }
            // Stale: newer data already accepted (and already rescheduled). Touch nothing else.

            $p->update($update);

            $this->attempt($p, $jobUuid, $attemptNo, $outcome, $httpStatus, null, $r->revision,
                $outcome === RefreshOutcome::Success ? $r->likes : null, $durationMs);

            return $outcome;
        });
    }

    /** Record a failed attempt. Never touches likes, revision, last_success_at. */
    public function recordFailure(
        int $profileId,
        RefreshOutcome $outcome,
        ?int $httpStatus,
        string $reason,
        ?string $jobUuid,
        int $attemptNo,
        int $durationMs,
        ?CarbonInterface $nextRefreshAt = null,
    ): void {
        DB::transaction(function () use ($profileId, $outcome, $httpStatus, $reason, $jobUuid, $attemptNo, $durationMs, $nextRefreshAt) {
            $p = Profile::whereKey($profileId)->lockForUpdate()->first();
            if (! $p) {
                return;
            }

            $reason = mb_substr($reason, 0, 500);
            $update = [
                'last_attempt_at' => now(),
                'last_attempt_status' => $outcome->value,
                'last_failure_at' => now(),
                'last_failure_reason' => $reason,
                'consecutive_failures' => $p->consecutive_failures + 1,
            ];
            if ($nextRefreshAt) {
                $update['next_refresh_at'] = $nextRefreshAt;
            }
            $p->update($update);

            $this->attempt($p, $jobUuid, $attemptNo, $outcome, $httpStatus, $reason, null, null, $durationMs);
        });
    }

    /** Job finished (any way): release the "a job is pending" claim, optionally reschedule. */
    public function release(int $profileId, ?CarbonInterface $nextRefreshAt = null): void
    {
        $update = ['refresh_queued_at' => null];
        if ($nextRefreshAt) {
            $update['next_refresh_at'] = $nextRefreshAt;
        }
        Profile::whereKey($profileId)->update($update);
    }

    private function attempt(Profile $p, ?string $jobUuid, int $attemptNo, RefreshOutcome $outcome, ?int $status, ?string $error, ?int $revision, ?int $likes, int $durationMs): void
    {
        RefreshAttempt::create([
            'profile_id' => $p->id,
            'account_id' => $p->account_id,
            'job_uuid' => $jobUuid,
            'attempt_no' => $attemptNo,
            'outcome' => $outcome->value,
            'http_status' => $status,
            'error' => $error,
            'revision' => $revision,
            'likes' => $likes,
            'duration_ms' => $durationMs,
        ]);
    }
}
