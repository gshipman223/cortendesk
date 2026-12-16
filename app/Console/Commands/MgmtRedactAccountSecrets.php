<?php

// Modified by GIA Consulting: wipe sealed local-account secrets left on terminal jobs.

namespace App\Console\Commands;

use App\Services\Mgmt\JobService;
use App\Services\Mgmt\LocalAccounts\LocalAccountVault;
use Illuminate\Console\Command;

/** Every minute: expire stale jobs, then null any sealed password still attached to a finished one. */
class MgmtRedactAccountSecrets extends Command
{
    protected $signature = 'mgmt:redact-account-secrets';

    protected $description = 'Null sealed local-account passwords once their job has finished, timed out, been cancelled, or expired';

    public function handle(JobService $jobs, LocalAccountVault $vault): int
    {
        $expired = $jobs->expireFor();
        $wiped = $vault->sweep();
        $this->line("expired {$expired}, redacted {$wiped}");

        return self::SUCCESS;
    }
}
