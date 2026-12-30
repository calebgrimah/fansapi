<?php

namespace Tests\Feature;

use App\Models\RefreshAttempt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Black-box regression tests: run the real job against a faked upstream and assert on
 * what ends up in the database. Profile under test: last valid likes 120,000 @ revision 10.
 */
class DataProtectionTest extends TestCase
{
    use RefreshDatabase;

    // ---- response format ---------------------------------------------------------

    public function test_old_format_is_accepted(): void
    {
        $p = $this->profile();
        $this->upstream(200, $this->fixture('old_format_r11.json'));

        $this->runRefresh($p);

        $p->refresh();
        $this->assertSame(121000, $p->likes);
        $this->assertSame(11, $p->revision);
        $this->assertSame('success', $p->last_attempt_status);
        $this->assertTrue($p->last_success_at->isToday());
    }

    public function test_new_format_profile_likes_is_accepted(): void
    {
        $p = $this->profile();
        $this->upstream(200, $this->fixture('new_format.json'));

        $this->runRefresh($p);

        $p->refresh();
        $this->assertSame(121000, $p->likes);          // NOT 0
        $this->assertSame(11, $p->revision);
        $this->assertSame('success', $p->last_attempt_status);
    }

    public function test_explicit_zero_is_valid_in_both_formats(): void
    {
        foreach (['old_format_zero.json', 'new_format_zero.json'] as $file) {
            $p = $this->profile(username: "zero-$file");
            $this->upstream(200, $this->fixture($file));

            $this->runRefresh($p);

            $p->refresh();
            $this->assertSame(0, $p->likes, $file);
            $this->assertSame(12, $p->revision, $file);
            $this->assertSame('success', $p->last_attempt_status, $file);
        }
    }

    public static function invalidBodies(): array
    {
        return [
            'likes missing (old shape)' => ['missing_likes.json'],
            'likes missing (new shape)' => ['new_format_missing_likes.json'],
            'likes null' => ['null_likes.json'],
            'likes negative' => ['negative_likes.json'],
            'likes non-numeric text' => ['text_likes.json'],
            'likes float' => ['float_likes.json'],
            'revision missing' => ['missing_revision.json'],
            'not json' => ['not_json.txt'],
        ];
    }

    #[DataProvider('invalidBodies')]
    public function test_malformed_2xx_never_touches_stored_data_or_counts_as_success(string $file): void
    {
        $p = $this->profile();
        $before = $p->fresh();
        $this->upstream(200, $this->fixture($file));

        $this->runRefresh($p);

        $p->refresh();
        $this->assertSame(120000, $p->likes);
        $this->assertSame(10, $p->revision);
        $this->assertEquals($before->last_success_at, $p->last_success_at);   // not advanced
        $this->assertNotSame('success', $p->last_attempt_status);
        $this->assertNotNull($p->last_failure_at);
        $this->assertNotEmpty($p->last_failure_reason);
        $this->assertNotNull($p->last_attempt_at);
    }

    // ---- failed requests ---------------------------------------------------------

    public static function failures(): array
    {
        return [
            '429 without Retry-After' => [429, '{"error":"rate limit"}'],
            '500 empty body' => [500, ''],
            '503 html' => [503, '<html>unavailable</html>'],
            '404' => [404, '{"error":"not found"}'],
            '403' => [403, '{"error":"forbidden"}'],
        ];
    }

    #[DataProvider('failures')]
    public function test_http_failures_keep_last_valid_profile_and_are_not_a_success(int $status, string $body): void
    {
        $p = $this->profile();
        $before = $p->fresh();
        $this->upstream($status, $body);

        $this->runRefresh($p);

        $p->refresh();
        $this->assertSame(120000, $p->likes);
        $this->assertSame(10, $p->revision);
        $this->assertEquals($before->last_success_at, $p->last_success_at);
        $this->assertNotSame('success', $p->last_attempt_status);
        $this->assertNotNull($p->last_failure_at);
        $this->assertStringContainsString((string) $status, $p->last_failure_reason);
    }

    public function test_timeout_keeps_last_valid_profile_and_is_not_a_success(): void
    {
        $p = $this->profile();
        $before = $p->fresh();
        $this->upstreamTimesOut();

        $this->runRefresh($p);

        $p->refresh();
        $this->assertSame(120000, $p->likes);
        $this->assertEquals($before->last_success_at, $p->last_success_at);
        $this->assertNotNull($p->last_failure_at);
        $this->assertStringContainsStringIgnoringCase('timed out', $p->last_failure_reason);
    }

    public function test_last_attempt_last_success_and_failure_details_stay_distinct(): void
    {
        $p = $this->profile();

        $this->upstream(200, $this->fixture('new_format.json'));
        $this->runRefresh($p);
        $successAt = $p->fresh()->last_success_at;

        $this->travel(5)->minutes();
        $this->upstream(500, '');
        $this->runRefresh($p);

        $p->refresh();
        $this->assertEquals($successAt, $p->last_success_at);                 // still the success
        $this->assertTrue($p->last_attempt_at->gt($successAt));               // later attempt
        $this->assertSame('transient', $p->last_attempt_status);
        $this->assertStringContainsString('500', $p->last_failure_reason);    // failure detail kept
        $this->assertSame(121000, $p->likes);                                 // data from the success
    }

    // ---- ordering ----------------------------------------------------------------

    public function test_older_revision_arriving_last_does_not_overwrite_newer_data(): void
    {
        $p = $this->profile();

        $this->upstream(200, $this->fixture('new_format.json'));              // rev 11 / 121000
        $this->runRefresh($p);

        $this->upstream(200, $this->fixture('new_format_r10.json'));          // late rev 10 / 120000
        $this->runRefresh($p);

        $p->refresh();
        $this->assertSame(121000, $p->likes);
        $this->assertSame(11, $p->revision);
        $this->assertSame('stale', $p->last_attempt_status);
        $this->assertSame(1, RefreshAttempt::where('outcome', 'stale')->count());
    }

    public function test_same_revision_again_is_idempotent(): void
    {
        $p = $this->profile();
        $this->upstream(200, $this->fixture('new_format.json'));

        $this->runRefresh($p);
        $this->runRefresh($p);

        $p->refresh();
        $this->assertSame(121000, $p->likes);
        $this->assertSame(11, $p->revision);
        $this->assertSame(1, \App\Models\Profile::count());
    }

    public function test_no_request_is_sent_to_the_upstream_with_the_token_in_the_url(): void
    {
        $p = $this->profile();
        $this->upstream(200, $this->fixture('new_format.json'));
        $this->runRefresh($p);

        Http::assertSent(fn ($r) => ! str_contains($r->url(), 'test-secret-token')
            && $r->hasHeader('Authorization', 'Bearer test-secret-token'));
    }

    public function test_oversized_response_body_is_rejected_without_corrupting_stored_data(): void
    {
        config(['fansapi.upstream.max_response_bytes' => 128]);
        $p = $this->profile();
        $this->upstream(200, str_repeat('a', 512));

        $this->runRefresh($p);

        $p->refresh();
        $this->assertSame(120000, $p->likes);
        $this->assertSame(10, $p->revision);
        $this->assertSame('transient', $p->last_attempt_status);
        $this->assertStringContainsString('exceeded 128 bytes', $p->last_failure_reason);
    }

    public function test_actual_2xx_http_status_and_full_profile_fields_are_persisted(): void
    {
        $p = $this->profile();
        $this->upstream(201, json_encode([
            'revision' => 11,
            'profile' => [
                'name' => 'Madison Ivy',
                'about' => 'Full bio',
                'likes' => 121000,
                'postsCount' => 425,
                'photosCount' => 315,
                'videosCount' => 110,
                'subscribePrice' => 9.99,
                'isVerified' => true,
            ],
        ]));

        $this->runRefresh($p);

        $p->refresh();
        $this->assertSame(121000, $p->likes);
        $this->assertSame('Full bio', $p->about);
        $this->assertSame(425, $p->posts_count);
        $this->assertTrue($p->is_verified);
        $this->assertNull($p->refresh_queued_at);
        $this->assertSame(201, RefreshAttempt::latest('id')->first()->http_status);
    }
}
