<?php

// Modified by GIA Consulting: GIA RD remote management.

namespace App\Console\Commands;

use App\Services\Mgmt\Signer;
use App\Services\Mgmt\Verifier;
use Illuminate\Console\Command;

/**
 * Check docs/gia/mgmt-test-vectors.json with the PHP signer/verifier: the
 * TEST-ONLY seed (32 x 0x42) must give the published key and kid, and every
 * case must produce its expected verdict.
 */
class MgmtVectors extends Command
{
    protected $signature = 'mgmt:vectors {path? : vectors file}';

    protected $description = 'Verify the shared GIA RD management test vectors';

    public function handle(): int
    {
        $path = $this->argument('path') ?: base_path('docs/gia/mgmt-test-vectors.json');
        $v = json_decode((string) @file_get_contents($path), true);
        if (! is_array($v)) {
            $this->error("cannot read {$path}");

            return self::FAILURE;
        }

        $secret = Signer::secretKeyFromSeed(str_repeat("\x42", 32));
        $pub = sodium_crypto_sign_publickey_from_secretkey($secret);
        $ok = base64_encode($pub) === $v['public_key'] && Signer::kidFor($pub) === $v['kid'];
        $this->line(($ok ? 'ok  ' : 'FAIL').' public key / kid from test seed');

        foreach ($v['cases'] as $case) {
            $got = Verifier::verdict($case['envelope'], [$v['kid'] => base64_decode($v['public_key'])], (int) $v['now'],
                (string) $v['device_id'], (string) $v['device_uuid'], (array) $v['seen_job_ids']);
            $pass = $got === $case['expected'];
            $ok = $ok && $pass;
            $this->line(($pass ? 'ok  ' : 'FAIL')." {$case['name']}: {$got}");
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
