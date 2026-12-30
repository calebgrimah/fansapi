<?php

namespace Tests;

use App\Jobs\RefreshProfile;
use App\Models\Account;
use App\Models\Profile;
use App\Services\Mode;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Throwable;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Redis::flushdb();   // isolated redis db (REDIS_DB=5 in phpunit.xml)
        Mode::clear();
        config(['fansapi.legacy.rate_limit_sleep' => [0, 0]]);
    }

    protected function fixture(string $name): string
    {
        return file_get_contents(__DIR__.'/fixtures/responses/'.$name);
    }

    /** The profile from the incident: last valid likes 120,000 at revision 10. */
    protected function profile(int $likes = 120_000, int $revision = 10, string $username = 'madison420ivy', ?Account $account = null): Profile
    {
        $account ??= Account::firstOrCreate(['name' => 'acct-a']);

        return Profile::create([
            'account_id' => $account->id,
            'username' => $username,
            'name' => 'Madison Ivy',
            'likes' => $likes,
            'revision' => $revision,
            'last_success_at' => now()->subDay(),
            'next_refresh_at' => now()->subMinute(),
            'refresh_queued_at' => now(),
        ]);
    }

    /** Fake the upstream with one status/body. */
    protected function upstream(int $status, string $body): void
    {
        Http::swap(new Factory);   // Http::fake() appends stubs and the FIRST match wins; start clean
        Http::fake(['*' => Http::response($body, $status)]);
    }

    protected function upstreamTimesOut(): void
    {
        Http::swap(new Factory);
        Http::fake(['*' => fn () => throw new ConnectionException('cURL error 28: Operation timed out')]);
    }

    /** Run one job in-process through its real middleware stack; return any exception it raised. */
    protected function runRefresh(Profile $profile): ?Throwable
    {
        try {
            RefreshProfile::dispatchSync($profile->id, $profile->account_id);
        } catch (Throwable $e) {
            return $e;
        }

        return null;
    }
}
