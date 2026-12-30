<?php

namespace Tests\Feature;

use App\Jobs\Middleware\AccountGate;
use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\RefreshAttempt;
use App\Services\AccountCooldown;
use App\Upstream\ProfileClient;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Mockery;
use Tests\TestCase;

class QueueBehaviourTest extends TestCase
{
    use RefreshDatabase;

    /** A queue-job stub so we can see release()/fail() decisions. */
    private function stubJob(string $uuid = 'job-1', int $attempts = 1): Job
    {
        $j = Mockery::mock(Job::class)->shouldIgnoreMissing();
        $j->shouldReceive('uuid')->andReturn($uuid);
        $j->shouldReceive('attempts')->andReturn($attempts);

        return $j;
    }

    private function runWith(RefreshProfile $cmd, Job $job): void
    {
        $cmd->setJob($job);
        app()->call([$cmd, 'handle']);
    }

    public function test_429_starts_a_randomised_account_cooldown_and_requeues_without_burning_a_worker(): void
    {
        $p = $this->profile();
        $this->upstream(429, '{"error":"slow down"}');
        $job = $this->stubJob();
        $job->shouldReceive('release')->once()->withArgs(fn ($d) => $d >= 3 && $d <= 10);

        $this->runWith(new RefreshProfile($p->id, $p->account_id), $job);

        $remaining = AccountCooldown::remaining($p->account_id);
        $this->assertGreaterThanOrEqual(1, $remaining);
        $this->assertLessThanOrEqual(8, $remaining);
        $this->assertNotNull($p->fresh()->refresh_queued_at, 'still pending: claim kept');
        $this->assertSame('rate_limited', $p->fresh()->last_attempt_status);
    }

    public function test_cooldown_delays_every_job_of_that_account_without_calling_upstream(): void
    {
        $p = $this->profile();
        AccountCooldown::start($p->account_id);
        $this->upstream(200, $this->fixture('new_format.json'));
        $job = $this->stubJob();
        $job->shouldReceive('release')->once();

        (new AccountGate)->handle($cmd = (new RefreshProfile($p->id, $p->account_id))->setJob($job), function () {
            $this->fail('job body must not run while the account is cooling');
        });

        Http::assertNothingSent();
    }

    public function test_one_accounts_cooldown_does_not_affect_another_account(): void
    {
        $a = $this->profile(username: 'a1', account: Account::create(['name' => 'A']));
        $b = $this->profile(username: 'b1', account: Account::create(['name' => 'B']));
        AccountCooldown::start($a->account_id);
        $this->upstream(200, $this->fixture('new_format.json'));

        $ran = false;
        (new AccountGate)->handle((new RefreshProfile($b->id, $b->account_id))->setJob($this->stubJob()), function () use (&$ran) {
            $ran = true;
        });

        $this->assertTrue($ran);
    }

    public function test_per_account_concurrency_cap_leaves_workers_for_other_accounts(): void
    {
        config(['fansapi.queue.account_concurrency' => 2]);
        $p = $this->profile();
        $gate = new AccountGate;
        $job = fn () => (new RefreshProfile($p->id, $p->account_id))->setJob($this->stubJob());

        $thirdRan = null;
        $gate->handle($job(), function () use ($gate, $job, &$thirdRan) {          // slot 1
            $gate->handle($job(), function () use ($gate, $job, &$thirdRan) {      // slot 2
                $third = $this->stubJob();
                $third->shouldReceive('release')->once()->withArgs(fn ($d) => $d >= 1 && $d <= 2);
                $thirdRan = false;
                $gate->handle((new RefreshProfile(1, $job()->accountId))->setJob($third), function () use (&$thirdRan) {
                    $thirdRan = true;                                              // slot 3: must NOT run
                });
            });
        });

        $this->assertFalse($thirdRan);
    }

    public function test_the_same_profile_never_runs_twice_at_once(): void
    {
        $p = $this->profile();
        $this->upstream(200, $this->fixture('new_format.json'));
        $lock = Cache::lock('laravel-queue-overlap:'.RefreshProfile::class.":profile-{$p->id}", 45);
        $this->assertTrue($lock->get());                       // "another worker" holds it

        $this->runRefresh($p);                                  // duplicate is dropped, not run

        Http::assertNothingSent();
        $this->assertSame(0, RefreshAttempt::count());
        $this->assertSame(120000, $p->fresh()->likes);
    }

    public function test_permanent_failure_is_not_retried_and_is_pushed_far_out(): void
    {
        $p = $this->profile();
        $this->upstream(404, '{"error":"gone"}');
        $job = $this->stubJob();
        $job->shouldReceive('release')->never();
        $job->shouldReceive('fail')->once();

        $this->runWith(new RefreshProfile($p->id, $p->account_id), $job);

        $this->assertSame('permanent', $p->fresh()->last_attempt_status);
        Http::assertSentCount(1);
    }

    public function test_failed_hook_releases_claim_and_backs_off_so_it_cannot_hot_loop(): void
    {
        $p = $this->profile();
        $job = new RefreshProfile($p->id, $p->account_id);

        $job->failed(new \App\Jobs\PermanentUpstreamFailure('HTTP 404'));

        $p->refresh();
        $this->assertNull($p->refresh_queued_at);
        $this->assertEqualsWithDelta(6 * 3600, now()->diffInSeconds($p->next_refresh_at, true), 5);
        $this->assertSame(120000, $p->likes);
    }

    public function test_timeouts_are_retried_with_growing_backoff_then_the_job_gives_up(): void
    {
        $p = $this->profile();
        $this->upstreamTimesOut();
        $delays = [];
        $job = $this->stubJob('same-job');
        $job->shouldReceive('release')->andReturnUsing(function ($d) use (&$delays) { $delays[] = $d; });
        $failed = 0;
        $job->shouldReceive('fail')->andReturnUsing(function () use (&$failed) { $failed++; });

        for ($i = 0; $i < 4; $i++) {
            $this->runWith(new RefreshProfile($p->id, $p->account_id), $job);
        }

        $this->assertCount(3, $delays);                          // attempts 1-3 re-queued
        $this->assertTrue($delays[0] >= 3 && $delays[0] <= 5);
        $this->assertTrue($delays[1] >= 6 && $delays[1] <= 10);
        $this->assertTrue($delays[2] >= 12 && $delays[2] <= 20);
        $this->assertSame(1, $failed);                           // 4th failure: give up
        $this->assertSame(4, RefreshAttempt::where('job_uuid', 'same-job')->count());
        $this->assertSame(120000, $p->fresh()->likes);
    }

    public function test_malformed_200_is_retried_only_twice(): void
    {
        $p = $this->profile();
        $this->upstream(200, $this->fixture('missing_likes.json'));
        $job = $this->stubJob('bad-body');
        $job->shouldReceive('release')->once();
        $job->shouldReceive('fail')->once();

        $this->runWith(new RefreshProfile($p->id, $p->account_id), $job);
        $this->runWith(new RefreshProfile($p->id, $p->account_id), $job);
        $this->assertSame(120000, $p->fresh()->likes);
    }

    public function test_job_timing_invariants(): void
    {
        $job = new RefreshProfile(1, 1);
        $http = config('fansapi.upstream.timeout');
        $workerTimeout = config('horizon.defaults.supervisor-1.timeout');
        $retryAfter = config('queue.connections.redis.retry_after');

        $this->assertLessThan($job->timeout, $http);                              // http < job
        $this->assertLessThan($workerTimeout, $job->timeout);                     // job < worker
        $this->assertLessThan($retryAfter, $workerTimeout);                       // worker < retry_after
        $this->assertGreaterThan($job->timeout, config('fansapi.queue.overlap_lock_seconds'));
        $this->assertLessThan($retryAfter, config('fansapi.queue.overlap_lock_seconds'));
        $this->assertGreaterThan(config('fansapi.queue.retry_until_minutes'), config('fansapi.queue.claim_ttl_minutes'));
    }

    public function test_429_with_retry_after_header_honours_header_delay(): void
    {
        $p = $this->profile();
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['*' => Http::response('{"error":"slow down"}', 429, ['Retry-After' => '15'])]);

        $job = $this->stubJob();
        $job->shouldReceive('release')->once()->withArgs(fn ($d) => $d >= 15 && $d <= 17);

        $this->runWith(new RefreshProfile($p->id, $p->account_id), $job);

        $remaining = AccountCooldown::remaining($p->account_id);
        $this->assertGreaterThanOrEqual(13, $remaining);
        $this->assertLessThanOrEqual(15, $remaining);
    }

    public function test_without_overlapping_runs_before_account_gate(): void
    {
        $middleware = (new RefreshProfile(1, 1))->middleware();

        $this->assertInstanceOf(\Illuminate\Queue\Middleware\WithoutOverlapping::class, $middleware[0]);
        $this->assertInstanceOf(AccountGate::class, $middleware[1]);
    }
}
