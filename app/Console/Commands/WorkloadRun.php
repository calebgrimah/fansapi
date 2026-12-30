<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\Profile;
use App\Services\Mode;
use App\Services\RefreshScheduler;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;

/**
 * Repeatable two-account workload (needs `docker compose up` so Horizon + web are running).
 *
 *   account A: 30 profiles, 150k likes. All due at t=0 (a burst of 30 jobs), due again every
 *              10s. Upstream answers A with 429 (80%) / empty-body 500 (20%) from t=0 to t=25s.
 *   account B: 10 profiles, 80k likes. Due every 3s. Upstream is always healthy for B.
 *   t=10s     : upstream switches EVERY profile to the new response shape (profile.likes).
 *   t=25s     : A's rate limit clears; we watch A recover until t=duration.
 *   4 Horizon workers throughout. Scheduling is driven from here, once per second.
 */
#[Signature('workload:run {--mode=fixed : fixed|legacy} {--duration=60} {--limit-seconds=25}')]
#[Description('Run the repeatable A(rate-limited)/B(healthy) workload and write storage/workload/<mode>.json')]
class WorkloadRun extends Command
{
    private const A_COUNT = 30;
    private const B_COUNT = 10;
    private const A_LIKES = 150_000;
    private const B_LIKES = 80_000;

    public function handle(RefreshScheduler $scheduler): int
    {
        $mode = $this->option('mode');
        $duration = (int) $this->option('duration');
        $limit = (int) $this->option('limit-seconds');
        abort_unless(in_array($mode, ['fixed', 'legacy'], true), 1, 'mode must be fixed|legacy');

        [$a, $b] = $this->reset($mode);
        $start = microtime(true);
        $runStart = now();
        Redis::hmset("fake:account:{$a->id}", ['mode' => 'flaky', 'until' => $start + $limit]);
        $this->info("mode=$mode duration={$duration}s A rate-limited for {$limit}s (A=#{$a->id}, B=#{$b->id})");
        $this->line(sprintf('%4s %7s %7s %7s %9s %9s %6s', 't', 'A valid', 'B valid', 'B false', 'oldest A', 'oldest B', 'queue'));

        $series = [];
        $flipped = false;

        for ($t = 0; $t <= $duration; $t++) {
            if (! $flipped && $t >= 10) {
                $this->forEachProfile(fn ($u) => Redis::hset("fake:profile:$u", 'format', 'new'));
                $flipped = true;
            }

            // arrivals: B every 3s, A every 10s (A's first wave at t=0 is the 30-job burst)
            $due = array_filter([$t % 3 === 0 ? $b->id : null, $t % 10 === 0 ? $a->id : null]);
            if ($due) {
                Profile::whereIn('account_id', $due)->whereNull('refresh_queued_at')->update(['next_refresh_at' => now()]);
            }
            $scheduler->dispatchDue(500);

            $row = $this->sample($t, $a, $b, $runStart);
            $series[] = $row;
            if ($t % 5 === 0) {
                $this->line(sprintf('%4d %7d %7d %7d %8.1fs %8.1fs %6d', $t, $row['a_valid'], $row['b_valid'], $row['b_false'], $row['a_oldest_s'], $row['b_oldest_s'], $row['queue']));
            }

            usleep((int) max(0, (($start + $t + 1) - microtime(true)) * 1_000_000));
        }

        $report = $this->report($mode, $a, $b, $series, $runStart, $limit);
        @mkdir(storage_path('workload'), 0775, true);
        file_put_contents(storage_path("workload/$mode.json"), json_encode($report, JSON_PRETTY_PRINT));
        $this->newLine();
        $this->line(json_encode($report['summary'], JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }

    /** Wipe workload state, seed A/B, point the (long-running) workers at $mode. */
    private function reset(string $mode): array
    {
        DB::table('refresh_attempts')->truncate();
        DB::statement('TRUNCATE profiles, accounts RESTART IDENTITY CASCADE');
        DB::table('failed_jobs')->truncate();
        Queue::connection('redis')->clear('default');
        Redis::del('fake:stats');
        Mode::set($mode);

        $a = Account::create(['name' => 'A (rate-limited)']);
        $b = Account::create(['name' => 'B (healthy)']);
        foreach ([[$a, 'a', self::A_COUNT, self::A_LIKES], [$b, 'b', self::B_COUNT, self::B_LIKES]] as [$acct, $p, $n, $likes]) {
            Redis::del("fake:account:{$acct->id}", "fansapi:cooldown:account:{$acct->id}", "fansapi:account:{$acct->id}");
            for ($i = 1; $i <= $n; $i++) {
                $u = sprintf('%s-%03d', $p, $i);
                Profile::create(['account_id' => $acct->id, 'username' => $u, 'name' => $u, 'likes' => $likes,
                    'revision' => 1, 'next_refresh_at' => now()->addDay()]);
                Redis::del("fake:profile:$u");
                Redis::hmset("fake:profile:$u", ['likes' => $likes, 'revision' => 1, 'format' => 'old']);
            }
        }
        Profile::query()->where('account_id', $a->id)->update(['next_refresh_at' => now()]);   // A's burst

        return [$a, $b];
    }

    private function forEachProfile(callable $fn): void
    {
        foreach (Profile::pluck('username') as $u) {
            $fn($u);
        }
    }

    private function sample(int $t, Account $a, Account $b, $runStart): array
    {
        $counts = $this->counts($runStart);
        $oldest = DB::table('profiles')->whereNotNull('refresh_queued_at')
            ->selectRaw('account_id, max(extract(epoch from (?::timestamp - refresh_queued_at))) as age', [now()])
            ->groupBy('account_id')->pluck('age', 'account_id');

        return [
            't' => $t,
            'a_valid' => $counts[$a->id]['valid'] ?? 0,
            'b_valid' => $counts[$b->id]['valid'] ?? 0,
            'b_false' => ($counts[$b->id]['reported'] ?? 0) - ($counts[$b->id]['valid'] ?? 0),
            'a_oldest_s' => round((float) ($oldest[$a->id] ?? 0), 1),
            'b_oldest_s' => round((float) ($oldest[$b->id] ?? 0), 1),
            'queue' => Queue::connection('redis')->size('default'),
        ];
    }

    /** reported = job said "refreshed"; valid = refresh whose stored likes is real (HTTP 200, likes > 0). */
    private function counts($runStart): array
    {
        return DB::table('refresh_attempts')
            ->selectRaw("account_id,
                count(*) filter (where outcome in ('success','unchanged')) as reported,
                count(*) filter (where outcome in ('success','unchanged') and http_status = 200 and (likes is null or likes > 0)) as valid,
                count(*) as attempts")
            ->groupBy('account_id')->get()->keyBy('account_id')
            ->map(fn ($r) => ['reported' => (int) $r->reported, 'valid' => (int) $r->valid, 'attempts' => (int) $r->attempts])
            ->all();
    }

    private function report(string $mode, Account $a, Account $b, array $series, $runStart, int $limit): array
    {
        $counts = $this->counts($runStart);
        $stats = Redis::hgetall('fake:stats') ?: [];
        $per = [];
        foreach ([$a, $b] as $acct) {
            $c = $counts[$acct->id] ?? ['reported' => 0, 'valid' => 0, 'attempts' => 0];
            $calls = (int) ($stats["calls:{$acct->id}"] ?? 0);
            $per[$acct->name] = [
                'upstream_calls' => $calls,
                'upstream_429' => (int) ($stats["429:{$acct->id}"] ?? 0),
                'upstream_500' => (int) ($stats["500:{$acct->id}"] ?? 0),
                'recorded_attempts' => $c['attempts'],
                'jobs_reported_success' => $c['reported'],
                'valid_refreshes' => $c['valid'],
                'false_successes' => $c['reported'] - $c['valid'],
                'attempts_per_valid_refresh' => $c['valid'] ? round($c['attempts'] / $c['valid'], 2) : null,
                'upstream_calls_per_valid_refresh' => $c['valid'] ? round($calls / $c['valid'], 2) : null,
            ];
        }

        $truth = ['a' => self::A_LIKES, 'b' => self::B_LIKES];
        $dataCheck = [
            'profiles' => Profile::count(),
            'distinct_usernames' => Profile::distinct('username')->count('username'),
            'likes_zero_or_null' => Profile::where(fn ($q) => $q->where('likes', 0)->orWhereNull('likes'))->count(),
            'likes_wrong_vs_upstream_truth' => Profile::where(fn ($q) => $q->where('username', 'like', 'a-%')->where('likes', '!=', $truth['a']))
                ->orWhere(fn ($q) => $q->where('username', 'like', 'b-%')->where('likes', '!=', $truth['b']))->count(),
            'last_success_but_last_attempt_failed' => Profile::whereIn('last_attempt_status', ['rate_limited', 'transient', 'invalid', 'permanent'])->whereNotNull('last_success_at')->count(),
            'profiles_with_failure_details' => Profile::whereNotNull('last_failure_reason')->count(),
            'failed_jobs' => DB::table('failed_jobs')->count(),
        ];

        $afterClear = array_values(array_filter($series, fn ($r) => $r['t'] > $limit));
        $firstA = null;
        $aAtClear = collect($series)->firstWhere('t', $limit)['a_valid'] ?? 0;
        foreach ($afterClear as $r) {
            if ($r['a_valid'] > $aAtClear) {
                $firstA = $r['t'];
                break;
            }
        }
        $bDuring = (collect($series)->firstWhere('t', $limit)['b_valid'] ?? 0);

        return [
            'summary' => [
                'mode' => $mode,
                'per_account' => $per,
                'b_valid_refreshes_during_A_rate_limit_window' => $bDuring,
                'max_oldest_waiting_job_age_s' => [
                    'A' => max(array_column($series, 'a_oldest_s')),
                    'B' => max(array_column($series, 'b_oldest_s')),
                ],
                'oldest_waiting_job_age_at_end_s' => ['A' => end($series)['a_oldest_s'], 'B' => end($series)['b_oldest_s']],
                'A_first_valid_refresh_after_limit_cleared_at_t' => $firstA,
                'data_check' => $dataCheck,
            ],
            'series' => $series,
        ];
    }
}
