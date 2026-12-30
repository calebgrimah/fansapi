<?php

namespace App\Services;

use App\Jobs\RefreshProfile;
use Illuminate\Support\Facades\DB;

/**
 * Finds due profiles and enqueues ONE job each. "Pending" is a database claim
 * (profiles.refresh_queued_at), taken atomically in the same statement that selects the
 * rows. FOR UPDATE SKIP LOCKED lets several schedulers run without overlap or blocking.
 * A claim older than claim_ttl is treated as lost (worker died / Redis flushed) and re-taken.
 * Cost per tick is bounded by `schedule_batch`, and only ids travel in the payload.
 */
class RefreshScheduler
{
    public function dispatchDue(?int $limit = null): int
    {
        $limit ??= config('fansapi.queue.schedule_batch');
        $now = now();
        $stale = $now->copy()->subMinutes(config('fansapi.queue.claim_ttl_minutes'));

        $claimed = DB::select(
            'UPDATE profiles SET refresh_queued_at = ?
              WHERE id IN (
                SELECT id FROM profiles
                 WHERE next_refresh_at <= ?
                   AND (refresh_queued_at IS NULL OR refresh_queued_at < ?)
                 ORDER BY next_refresh_at
                 LIMIT ?
                 FOR UPDATE SKIP LOCKED)
            RETURNING id, account_id',
            [$now, $now, $stale, $limit],
        );

        foreach ($claimed as $index => $row) {
            try {
                RefreshProfile::dispatch($row->id, $row->account_id);
            } catch (\Throwable $e) {
                // Redis unavailable: drop the claim for this row AND every remaining undispatched row
                // in the batch so none of them sit stranded until claim_ttl_minutes expires.
                $remainingIds = array_map(
                    fn ($r) => $r->id,
                    array_slice($claimed, $index),
                );
                DB::table('profiles')->whereIn('id', $remainingIds)->update(['refresh_queued_at' => null]);
                throw $e;
            }
        }

        return count($claimed);
    }
}
