<?php

// Modified by GIA Consulting: GIA RD remote management.

namespace App\Console\Commands;

use App\Models\MgmtAlertEvent;
use App\Services\Mgmt\JobService;
use App\Services\Mgmt\TelemetryService;
use Illuminate\Console\Command;

/** Nightly: telemetry history older than 24 h, old terminal jobs, old resolved alerts. */
class MgmtPrune extends Command
{
    protected $signature = 'mgmt:prune';

    protected $description = 'GIA RD management: prune telemetry history, old jobs and resolved alerts';

    public function handle(JobService $jobs, TelemetryService $telemetry): int
    {
        $t = $telemetry->prune();
        $j = $jobs->prune();
        $days = (int) config('mgmt.job_retention_days', 90);
        $a = $days > 0 ? MgmtAlertEvent::where('state', 'resolved')->where('created_at', '<', now()->subDays($days))->delete() : 0;
        $this->line("telemetry {$t}, jobs {$j}, alerts {$a}");

        return self::SUCCESS;
    }
}
