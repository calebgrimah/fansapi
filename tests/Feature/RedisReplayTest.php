<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfile;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * "What if the worker dies after the DB write but before acknowledging the job?"
 * A real Redis queue is used: the job is reserved, its DB work is committed, it is NOT
 * deleted (no ack), the reservation is expired, and Redis hands the same job out again.
 *
 * Proves: at-least-once redelivery of the same payload is harmless (no duplicate profile,
 * no regression, attempt counter increments). Does NOT prove: surviving a real SIGKILL
 * mid-transaction, the true 90s retry_after timing (we move the reservation's score), or
 * a crash between the HTTP call and the DB commit (that case is simply a re-fetch).
 */
class RedisReplayTest extends TestCase
{
    use RefreshDatabase;

    public function test_job_redelivered_after_its_db_write_is_idempotent(): void
    {
        $p = $this->profile();
        $this->upstream(200, $this->fixture('new_format.json'));
        $queue = Queue::connection('redis');
        $queue->clear('replay-test');

        $queue->pushOn('replay-test', new RefreshProfile($p->id, $p->account_id));

        // --- delivery 1: worker reserves the job, commits the DB write, then "dies" (no delete) ---
        $first = $queue->pop('replay-test');
        $this->assertSame(1, $first->attempts());
        $cmd = unserialize($first->payload()['data']['command']);
        $cmd->setJob($first);
        app()->call([$cmd, 'handle']);

        $this->assertSame(121000, $p->fresh()->likes);
        $this->assertSame(1, RefreshAttempt::count());
        $this->assertNull($queue->pop('replay-test'), 'still reserved, not visible');

        // --- reservation expires (what retry_after does after 90s): force it to be due now ---
        $reserved = 'queues:replay-test:reserved';
        foreach (array_keys(Redis::zrange($reserved, 0, -1, ['withscores' => true])) as $member) {
            Redis::zadd($reserved, now()->getTimestamp() - 1, $member);
        }

        // --- delivery 2: same job again, through the real worker path (middleware + ack) ---
        $second = $queue->pop('replay-test');
        $this->assertNotNull($second, 'Redis redelivered the unacknowledged job');
        $this->assertSame(2, $second->attempts());
        $second->fire();

        $p->refresh();
        $this->assertSame(1, Profile::count());
        $this->assertSame(121000, $p->likes);
        $this->assertSame(11, $p->revision);
        $this->assertSame(['success', 'unchanged'], RefreshAttempt::orderBy('id')->pluck('outcome')->all());
        $this->assertSame(0, $queue->size('replay-test'));

        $queue->clear('replay-test');
    }

    public function test_permanent_failure_runs_failed_hook_end_to_end_on_redis_queue(): void
    {
        $p = $this->profile();
        $this->upstream(404, '{"error":"not found"}');
        $queue = Queue::connection('redis');
        $queue->clear('permanent-test');

        $queue->pushOn('permanent-test', new RefreshProfile($p->id, $p->account_id));
        $job = $queue->pop('permanent-test');
        $this->assertNotNull($job);

        $job->fire();

        $p->refresh();
        $this->assertSame(120000, $p->likes);
        $this->assertSame(10, $p->revision);
        $this->assertSame('permanent', $p->last_attempt_status);
        $this->assertNull($p->refresh_queued_at);
        $this->assertEqualsWithDelta(6 * 3600, now()->diffInSeconds($p->next_refresh_at, true), 5);
        $this->assertSame(0, $queue->size('permanent-test'));

        $queue->clear('permanent-test');
    }
}
