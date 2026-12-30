<?php

namespace Tests\Feature;

use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use App\Services\RefreshScheduler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SchedulingTest extends TestCase
{
    use RefreshDatabase;

    public static function cadence(): array
    {
        return [
            '99,999 -> 72h' => [99_999, 72],
            'exactly 100,000 -> 72h' => [100_000, 72],
            '100,001 -> 24h' => [100_001, 24],
            '120,000 -> 24h' => [120_000, 24],
            'zero -> 72h' => [0, 72],
        ];
    }

    #[DataProvider('cadence')]
    public function test_next_refresh_depends_on_likes_threshold(int $likes, int $hours): void
    {
        $p = $this->profile(50, 10);
        $this->upstream(200, json_encode(['revision' => 11, 'profile' => ['likes' => $likes]]));

        $this->runRefresh($p);

        $this->assertEqualsWithDelta($hours * 3600, now()->diffInSeconds($p->fresh()->next_refresh_at, true), 5);
    }

    public function test_unchanged_revision_still_advances_the_schedule(): void
    {
        // otherwise a profile that did not change upstream would be re-queued every minute
        $p = $this->profile(120_000, 10);
        $this->upstream(200, $this->fixture('old_format.json'));   // revision 10 = same

        $this->runRefresh($p);

        $p->refresh();
        $this->assertSame('unchanged', $p->last_attempt_status);
        $this->assertEqualsWithDelta(24 * 3600, now()->diffInSeconds($p->next_refresh_at, true), 5);
    }

    public function test_due_profiles_are_enqueued_once_and_not_again_while_pending(): void
    {
        Queue::fake();
        $acct = Account::create(['name' => 'x']);
        $due = Profile::ensure($acct->id, 'due');
        Profile::ensure($acct->id, 'later', ['next_refresh_at' => now()->addHour()]);

        $scheduler = app(RefreshScheduler::class);

        $this->assertSame(1, $scheduler->dispatchDue());
        $this->assertSame(0, $scheduler->dispatchDue());     // still pending: not scheduled again
        $this->assertSame(0, $scheduler->dispatchDue());
        Queue::assertPushed(RefreshProfile::class, 1);
        $this->assertNotNull($due->fresh()->refresh_queued_at);
    }

    public function test_a_lost_claim_is_retaken_after_the_ttl(): void
    {
        Queue::fake();
        $acct = Account::create(['name' => 'x']);
        Profile::ensure($acct->id, 'lost');
        $scheduler = app(RefreshScheduler::class);

        $this->assertSame(1, $scheduler->dispatchDue());
        $this->travel(config('fansapi.queue.claim_ttl_minutes') + 1)->minutes();
        $this->assertSame(1, $scheduler->dispatchDue());     // worker died / queue flushed: recovered
    }

    public function test_finished_job_releases_claim_and_profile_is_not_due_again(): void
    {
        Queue::fake();
        $acct = Account::create(['name' => 'x']);
        $p = Profile::ensure($acct->id, 'cycle');
        app(RefreshScheduler::class)->dispatchDue();
        $job = Queue::pushed(RefreshProfile::class)->first();   // the job the scheduler enqueued
        $this->assertNotNull($p->fresh()->refresh_queued_at);

        $this->upstream(200, $this->fixture('new_format.json'));
        app()->call([$job, 'handle']);

        $p->refresh();
        $this->assertNull($p->refresh_queued_at);
        $this->assertSame(0, app(RefreshScheduler::class)->dispatchDue());   // next refresh is 24h away
    }

    public function test_partial_dispatch_failure_releases_all_remaining_claims_in_batch(): void
    {
        $acct = Account::create(['name' => 'batch']);
        $p1 = Profile::ensure($acct->id, 'batch-1', ['next_refresh_at' => now()->subSeconds(3)]);
        $p2 = Profile::ensure($acct->id, 'batch-2', ['next_refresh_at' => now()->subSeconds(2)]);
        $p3 = Profile::ensure($acct->id, 'batch-3', ['next_refresh_at' => now()->subSeconds(1)]);

        $calls = 0;
        $mock = \Mockery::mock(\Illuminate\Contracts\Bus\Dispatcher::class);
        $mock->shouldReceive('dispatch')->andReturnUsing(function () use (&$calls) {
            $calls++;
            if ($calls === 2) {
                throw new \RuntimeException('Redis connection refused');
            }
        });
        $this->app->instance(\Illuminate\Contracts\Bus\Dispatcher::class, $mock);

        try {
            app(RefreshScheduler::class)->dispatchDue(10);
            $this->fail('expected dispatch failure');
        } catch (\RuntimeException) {
            // expected
        }

        // Exactly 1 profile was dispatched (keeps claim); the failing row AND the remaining
        // undispatched row must both have their claims cleared (Postgres RETURNING order is arbitrary).
        $this->assertSame(1, Profile::where('account_id', $acct->id)->whereNotNull('refresh_queued_at')->count());
        $this->assertSame(2, Profile::where('account_id', $acct->id)->whereNull('refresh_queued_at')->count());
    }

    public function test_profiles_refresh_async_sets_claim_and_avoids_duplicate_enqueue(): void
    {
        Queue::fake();
        $acct = Account::create(['name' => 'cli']);
        $p = Profile::ensure($acct->id, 'cli-user', ['next_refresh_at' => now()->addDay()]);

        $this->artisan('profiles:refresh', ['username' => 'cli-user'])
            ->expectsOutputToContain('Queued refresh')
            ->assertSuccessful();

        $this->assertNotNull($p->fresh()->refresh_queued_at);
        Queue::assertPushed(RefreshProfile::class, 1);

        // Second call without --force should not enqueue a duplicate
        $this->artisan('profiles:refresh', ['username' => 'cli-user'])
            ->expectsOutputToContain('already pending')
            ->assertSuccessful();

        Queue::assertPushed(RefreshProfile::class, 1);
    }
}
