<?php

// Modified by GIA Consulting: GIA RD remote management.

namespace App\Console\Commands;

use App\Services\Mgmt\Signer;
use Illuminate\Console\Command;

/** Create the management signing key. Refuses to overwrite; prints only the PUBLIC key. */
class MgmtKeygen extends Command
{
    protected $signature = 'mgmt:keygen';

    protected $description = 'Create the GIA RD management Ed25519 signing key (refuses to overwrite)';

    public function handle(): int
    {
        $path = (string) config('mgmt.signing_key_path');
        try {
            $public = (new Signer($path))->generate();
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Signing key written to {$path} (mode 0600). Back it up; never share it.");
        $this->line('Public key (GIA_MGMT_PUBKEY): '.base64_encode($public));
        $this->line('Key id (kid): '.Signer::kidFor($public));

        return self::SUCCESS;
    }
}
