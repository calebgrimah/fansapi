<?php

namespace App\Console\Commands;

use App\Jobs\RefreshProfile;
use App\Models\Profile;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('profiles:refresh {username=madison420ivy} {--sync : run in-process instead of queueing} {--force : enqueue even if a job is already pending}')]
#[Description('Refresh one profile now')]
class ProfilesRefresh extends Command
{
    public function handle(): int
    {
        $p = Profile::where('username', $this->argument('username'))->firstOrFail();

        if ($this->option('sync')) {
            RefreshProfile::dispatchSync($p->id, $p->account_id);
            $p->refresh();
            $this->line(json_encode($p->only([
                'username', 'name', 'likes', 'posts_count', 'revision',
                'last_attempt_status', 'last_success_at', 'last_failure_reason',
            ]), JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $query = Profile::whereKey($p->id);
        if (! $this->option('force')) {
            $query->whereNull('refresh_queued_at');
        }
        $claimed = $query->update(['refresh_queued_at' => now()]);

        if ($claimed === 0) {
            $this->warn("Refresh already pending for {$p->username} (use --force to enqueue anyway).");

            return self::SUCCESS;
        }

        try {
            RefreshProfile::dispatch($p->id, $p->account_id);
        } catch (\Throwable $e) {
            Profile::whereKey($p->id)->update(['refresh_queued_at' => null]);
            throw $e;
        }

        $this->info("Queued refresh for {$p->username} (profile_id={$p->id}, account_id={$p->account_id}).");

        return self::SUCCESS;
    }
}
