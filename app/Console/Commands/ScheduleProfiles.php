<?php

namespace App\Console\Commands;

use App\Services\RefreshScheduler;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('profiles:schedule')]
#[Description('Enqueue one refresh job per due profile (skips profiles that already have one pending)')]
class ScheduleProfiles extends Command
{
    public function handle(RefreshScheduler $scheduler): int
    {
        $this->info('enqueued '.$scheduler->dispatchDue());

        return self::SUCCESS;
    }
}
