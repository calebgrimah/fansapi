<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redis;

/**
 * Local stand-in for the OnlyFans profile endpoint (the real one needs a signed session
 * and cannot be used for repeatable tests). Behaviour is driven from Redis so the workload
 * can change it while workers are running:
 *   fake:account:{id}  mode=ok|429|500|flaky|malformed|404, until=<unix float>
 *   fake:profile:{u}   likes, revision, format=old|new
 *   fake:stats         per-account counters: calls:{id}, ok:{id}, 429:{id}, 500:{id}
 * Every OK response bumps `revision` (a strictly increasing upstream version per profile).
 * 429 deliberately carries NO Retry-After header, like the incident.
 */
class FakeUpstreamController
{
    public function __invoke(Request $request, string $username)
    {
        $acct = (string) $request->header('X-Account-Id', '0');
        Redis::hincrby('fake:stats', "calls:$acct", 1);

        $cfg = Redis::hgetall("fake:account:$acct") ?: [];
        $mode = ((float) ($cfg['until'] ?? 0)) > microtime(true) ? ($cfg['mode'] ?? 'ok') : 'ok';
        if ($mode === 'flaky') {
            $mode = random_int(1, 100) <= 80 ? '429' : '500';
        }

        if ($mode === '429') {
            Redis::hincrby('fake:stats', "429:$acct", 1);
            $headers = ['Content-Type' => 'application/json'];
            if (! empty($cfg['retry_after'])) {
                $headers['Retry-After'] = (string) $cfg['retry_after'];
            }

            return response('{"error":"rate limit exceeded"}', 429, $headers);
        }
        if ($mode === '500') {
            Redis::hincrby('fake:stats', "500:$acct", 1);

            return response('', 500);
        }

        $profile = Redis::hgetall("fake:profile:$username");
        if (! $profile || $mode === '404') {
            return response('{"error":"not found"}', 404, ['Content-Type' => 'application/json']);
        }
        if ($mode === 'malformed') {
            return response('{"revision": 1}', 200, ['Content-Type' => 'application/json']);
        }

        Redis::hincrby('fake:stats', "ok:$acct", 1);
        $revision = Redis::hincrby("fake:profile:$username", 'revision', 1);
        $likes = (int) $profile['likes'];

        $fields = [
            'username' => $username,
            'name' => $profile['name'] ?? $username,
            'about' => $profile['about'] ?? "Official profile for {$username}",
            'avatar' => $profile['avatar'] ?? "https://cdn.fansapi.test/avatars/{$username}.jpg",
            'header' => $profile['header'] ?? "https://cdn.fansapi.test/headers/{$username}.jpg",
            'likes' => $likes,
            'postsCount' => (int) ($profile['posts_count'] ?? 420),
            'photosCount' => (int) ($profile['photos_count'] ?? 310),
            'videosCount' => (int) ($profile['videos_count'] ?? 110),
            'subscribePrice' => (float) ($profile['subscribe_price'] ?? 9.99),
            'isVerified' => filter_var($profile['is_verified'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'location' => $profile['location'] ?? 'Los Angeles, CA',
            'website' => $profile['website'] ?? "https://onlyfans.com/{$username}",
        ];

        $body = ($profile['format'] ?? 'old') === 'new'
            ? ['revision' => $revision, 'profile' => $fields]
            : ['revision' => $revision] + $fields;

        return response()->json($body);
    }
}
