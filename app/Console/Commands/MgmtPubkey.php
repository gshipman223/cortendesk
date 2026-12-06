<?php

// Modified by GIA Consulting: GIA RD remote management.

namespace App\Console\Commands;

use App\Services\Mgmt\Signer;
use Illuminate\Console\Command;

/** Print the management public key and kid (never the secret). */
class MgmtPubkey extends Command
{
    protected $signature = 'mgmt:pubkey';

    protected $description = 'Print the GIA RD management public key (base64) and key id';

    public function handle(Signer $signer): int
    {
        try {
            $this->line($signer->publicKeyBase64());
            $this->line('kid: '.$signer->kid());
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
