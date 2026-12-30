<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Profile;
use App\Models\RefreshAttempt;
use App\Services\ProfileStore;
use App\Upstream\ParsedProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Real concurrency: separate OS processes (pcntl_fork), each with its own Postgres
 * connection, racing on one row. Data is COMMITTED here (no wrapping transaction) and
 * cleaned up afterwards.
 */
class ConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    protected array $connectionsToTransact = [];

    protected function tearDown(): void
    {
        DB::table('refresh_attempts')->delete();
        DB::table('profiles')->delete();
        DB::table('accounts')->delete();
        parent::tearDown();
    }

    private function race(int $children, callable $work): void
    {
        DB::disconnect();    // no connection may be shared across fork()
        $pids = [];
        for ($i = 0; $i < $children; $i++) {
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid);
            if ($pid === 0) {
                try {
                    DB::purge();
                    $work($i);
                    exit(0);
                } catch (\Throwable $e) {
                    fwrite(STDERR, $e->getMessage());
                    exit(1);
                }
            }
            $pids[] = $pid;
        }
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
            $this->assertSame(0, pcntl_wexitstatus($status), 'child failed');
        }
        DB::reconnect();
    }

    public function test_concurrent_creation_of_the_same_profile_yields_one_row(): void
    {
        $account = Account::create(['name' => 'race']);

        $this->race(8, fn () => Profile::ensure($account->id, 'madison420ivy'));

        $this->assertSame(1, Profile::where('username', 'madison420ivy')->count());
    }

    public function test_concurrent_and_out_of_order_revisions_converge_on_the_newest(): void
    {
        $p = $this->profile(120_000, 10);
        $revisions = [11, 12, 10, 12, 11, 9, 12, 11];          // arrival order is arbitrary

        $this->race(count($revisions), function (int $i) use ($p, $revisions) {
            $rev = $revisions[$i];
            app(ProfileStore::class)->applyValid($p->id, new ParsedProfile(100_000 + $rev, $rev, null, []), "job-$i", 1, 1);
        });

        $p->refresh();
        $this->assertSame(12, $p->revision);
        $this->assertSame(100_012, $p->likes);                  // likes always belong to the accepted revision
        $this->assertSame(1, Profile::count());
        $this->assertSame(count($revisions), RefreshAttempt::count());
        // each distinct revision above the stored one can only be "success" at most once
        $this->assertLessThanOrEqual(3, RefreshAttempt::where('outcome', 'success')->count());
        $this->assertSame(1, RefreshAttempt::where('outcome', 'success')->where('revision', 12)->count());
        $this->assertSame(2, RefreshAttempt::where('outcome', 'unchanged')->where('revision', 12)->count());
    }
}
