<?php

// Modified by GIA Consulting: GIA RD remote management.

namespace App\Console\Commands;

use App\Services\Mgmt\AlertService;
use Illuminate\Console\Command;

/** Daily alert digest (rules with "digest" on). */
class MgmtDigest extends Command
{
    protected $signature = 'mgmt:digest';

    protected $description = 'GIA RD management: send the daily alert digest emails';

    public function handle(AlertService $alerts): int
    {
        $this->line('digests sent: '.$alerts->sendDigests());

        return self::SUCCESS;
    }
}
