<?php

// Modified by GIA Consulting: GIA RD remote management.

namespace App\Console\Commands;

use App\Services\Mgmt\AlertService;
use App\Services\Mgmt\JobService;
use App\Services\Mgmt\ScheduleService;
use Illuminate\Console\Command;

/** Every minute: expire stale jobs, run due schedules, evaluate alert rules. */
class MgmtTick extends Command
{
    protected $signature = 'mgmt:tick';

    protected $description = 'GIA RD management: expire jobs, run schedules, evaluate alerts';

    public function handle(JobService $jobs, AlertService $alerts, ScheduleService $schedules): int
    {
        $expired = $jobs->expireFor();
        $ran = JobService::enabled() ? $schedules->runDue() : 0;
        $stats = $alerts->evaluate();
        $this->line("expired {$expired}, schedules {$ran}, alerts opened {$stats['opened']} resolved {$stats['resolved']} mailed {$stats['mailed']}");

        return self::SUCCESS;
    }
}
