<?php

namespace Tests\Feature;

use App\Legacy\LegacyProfileHandler;
use App\Upstream\ProfileClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Documents what the BROKEN handler did. These pass today by design: they pin the
 * incident so nobody "fixes" the legacy class by accident, and they are the reproduction
 * referenced in the README. The regression tests that must stay green live in
 * DataProtectionTest.
 */
class IncidentReproductionTest extends TestCase
{
    use RefreshDatabase;

    private function legacyRun(int $status, string $body): \App\Models\Profile
    {
        $this->upstream($status, $body);
        $p = $this->profile();
        (new LegacyProfileHandler)->handle($p, app(ProfileClient::class));

        return $p->fresh();
    }

    public function test_old_format_works_so_nothing_looks_wrong_before_the_change(): void
    {
        $p = $this->legacyRun(200, $this->fixture('old_format_r11.json'));
        $this->assertSame(121000, $p->likes);
    }

    public function test_new_format_silently_zeroes_likes_and_reports_success(): void
    {
        $p = $this->legacyRun(200, $this->fixture('new_format.json'));   // really 121000

        $this->assertSame(0, $p->likes);                                  // data loss
        $this->assertSame('success', $p->last_attempt_status);            // "success"
        $this->assertTrue($p->last_success_at->isToday());                // lie
        $this->assertSame(10, $p->revision);                              // revision ignored
    }

    public function test_http_429_is_recorded_as_a_successful_refresh_with_zero_likes(): void
    {
        $p = $this->legacyRun(429, '{"error":"too many requests"}');
        $this->assertSame(0, $p->likes);
        $this->assertSame('success', $p->last_attempt_status);
    }

    public function test_http_500_empty_body_is_recorded_as_a_successful_refresh_with_zero_likes(): void
    {
        $p = $this->legacyRun(500, '');
        $this->assertSame(0, $p->likes);
        $this->assertSame('success', $p->last_attempt_status);
    }

    public function test_an_older_response_arriving_last_overwrites_newer_data(): void
    {
        $this->profile(121000, 11);
        $this->upstream(200, $this->fixture('old_format.json'));          // rev 10, likes 120000
        $p = \App\Models\Profile::first();
        (new LegacyProfileHandler)->handle($p, app(ProfileClient::class));
        $this->assertSame(120000, $p->fresh()->likes);                    // regressed
    }
}
