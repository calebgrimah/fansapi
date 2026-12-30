<?php

namespace Tests\Feature;

use App\Jobs\Middleware\AccountGate;
use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use App\Services\ProfileStore;
use App\Services\UpstreamCircuitBreaker;
use App\Upstream\Contracts\RequestSigner;
use App\Upstream\ParsedProfile;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class LiveAdapterTest extends TestCase
{
    use RefreshDatabase;

    public function test_live_driver_parses_native_favorited_count_without_revision_and_uses_gzip_and_path_template(): void
    {
        config([
            'fansapi.upstream.driver' => 'live',
            'fansapi.upstream.base_url' => 'https://gateway.example',
            'fansapi.upstream.path_template' => '/v1/profiles/{username}',
            'fansapi.upstream.headers' => ['User-Agent' => 'FansAPI-Worker/1.0'],
        ]);

        $p = $this->profile(120_000, 10);
        $this->upstream(200, json_encode([
            'username' => 'madison420ivy',
            'name' => 'Madison Ivy',
            'about' => 'Live profile bio',
            'favoritedCount' => 135_500,
            'postsCount' => 512,
            'photosCount' => 380,
            'videosCount' => 132,
            'subscribePrice' => 12.99,
            'isVerified' => true,
        ]));

        $this->runRefresh($p);

        $p->refresh();
        $this->assertSame(135_500, $p->likes);
        $this->assertSame(512, $p->posts_count);
        $this->assertSame('Live profile bio', $p->about);
        $this->assertSame('success', $p->last_attempt_status);
        $this->assertNotNull($p->last_fetched_at);

        Http::assertSent(fn ($req) => $req->url() === 'https://gateway.example/v1/profiles/madison420ivy'
            && $req->hasHeader('Accept-Encoding', 'gzip, deflate')
            && $req->hasHeader('User-Agent', 'FansAPI-Worker/1.0'));
    }

    public function test_live_mode_fences_out_of_order_responses_using_fetch_started_at(): void
    {
        $p = $this->profile(120_000, 10);
        $store = app(ProfileStore::class);

        $newerStart = CarbonImmutable::now();
        $olderStart = $newerStart->subSeconds(5);

        $first = $store->applyValid($p->id, new ParsedProfile(140_000, null, 'Madison Ivy', []), 'j1', 1, 10, 200, $newerStart);
        $second = $store->applyValid($p->id, new ParsedProfile(130_000, null, 'Madison Ivy', []), 'j2', 1, 10, 200, $olderStart);

        $p->refresh();
        $this->assertSame('success', $first->value);
        $this->assertSame('stale', $second->value);
        $this->assertSame(140_000, $p->likes);
    }

    public function test_cloudflare_html_challenge_is_classified_as_transient_not_permanent(): void
    {
        $p = $this->profile();
        Http::swap(new Factory);
        Http::fake(['*' => Http::response(
            '<!doctype html><html><head><title>Just a moment...</title></head><body>cf-browser-verification</body></html>',
            403,
            ['Content-Type' => 'text/html', 'Server' => 'cloudflare', 'cf-mitigated' => 'challenge'],
        )]);

        $job = Mockery::mock(Job::class)->shouldIgnoreMissing();
        $job->shouldReceive('uuid')->andReturn('challenge-job');
        $job->shouldReceive('attempts')->andReturn(1);
        $job->shouldReceive('release')->once();
        $job->shouldReceive('fail')->never();

        $cmd = (new RefreshProfile($p->id, $p->account_id))->setJob($job);
        app()->call([$cmd, 'handle']);

        $p->refresh();
        $this->assertSame(120_000, $p->likes);
        $this->assertSame('transient', $p->last_attempt_status);
        $this->assertStringContainsString('challenge', $p->last_failure_reason);
    }

    public function test_multi_account_auth_failures_trip_global_circuit_breaker_and_defer_jobs(): void
    {
        config([
            'fansapi.queue.global_breaker_account_threshold' => 3,
            'fansapi.queue.global_breaker_cooldown_seconds' => 30,
        ]);

        $this->upstream(401, '{"error":"invalid signature"}');

        $profiles = [];
        for ($i = 1; $i <= 3; $i++) {
            $acct = Account::create(['name' => "acct-$i"]);
            $profiles[] = $this->profile(120_000, 10, "user-$i", $acct);
        }

        // First 2 distinct accounts: still treated as per-account permanent until threshold reached
        $this->runRefresh($profiles[0]);
        $this->runRefresh($profiles[1]);
        $this->assertSame(0, UpstreamCircuitBreaker::remaining());

        // 3rd distinct account trips the global breaker -> classified transient, breaker opens
        $job3 = Mockery::mock(Job::class)->shouldIgnoreMissing();
        $job3->shouldReceive('uuid')->andReturn('trip-job');
        $job3->shouldReceive('attempts')->andReturn(1);
        $job3->shouldReceive('release')->once();
        $job3->shouldReceive('fail')->never();
        app()->call([(new RefreshProfile($profiles[2]->id, $profiles[2]->account_id))->setJob($job3), 'handle']);

        $this->assertGreaterThan(0, UpstreamCircuitBreaker::remaining());
        $this->assertSame('transient', $profiles[2]->fresh()->last_attempt_status);

        // Next job on a 4th healthy account is deferred by AccountGate without calling upstream
        $acct4 = Account::create(['name' => 'acct-4']);
        $p4 = $this->profile(120_000, 10, 'user-4', $acct4);
        $this->upstream(200, $this->fixture('new_format.json'));
        $job4 = Mockery::mock(Job::class)->shouldIgnoreMissing();
        $job4->shouldReceive('release')->once();

        (new AccountGate)->handle((new RefreshProfile($p4->id, $p4->account_id))->setJob($job4), function () {
            $this->fail('job must be deferred while global circuit breaker is open');
        });

        Http::assertNothingSent();
    }

    public function test_isolated_404s_across_accounts_do_not_trip_global_breaker(): void
    {
        $this->upstream(404, '{"error":"not found"}');

        for ($i = 1; $i <= 4; $i++) {
            $acct = Account::create(['name' => "nf-$i"]);
            $p = $this->profile(120_000, 10, "missing-$i", $acct);
            $this->runRefresh($p);
            $this->assertSame('permanent', $p->fresh()->last_attempt_status);
        }

        $this->assertSame(0, UpstreamCircuitBreaker::remaining());
    }

    public function test_custom_request_signer_can_be_swapped_via_container(): void
    {
        $this->app->bind(RequestSigner::class, fn () => new class implements RequestSigner
        {
            public function headers(string $method, string $path, Profile $profile): array
            {
                return [
                    'X-Custom-Sign' => "signed:{$method}:{$path}",
                    'X-Account-Id' => (string) $profile->account_id,
                ];
            }
        });

        $p = $this->profile();
        $this->upstream(200, $this->fixture('new_format.json'));

        $this->runRefresh($p);

        Http::assertSent(fn ($req) => $req->hasHeader('X-Custom-Sign', 'signed:GET:/api2/v2/users/madison420ivy'));
    }
}
