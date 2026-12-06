<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md §2).

namespace App\Services\Mgmt;

/**
 * Reference implementation of the AGENT's verification order (spec §2, steps
 * 1-4). The console never needs it at runtime; it exists so the shared test
 * vectors are checked by PHP exactly as the Rust agent checks them.
 */
class Verifier
{
    /**
     * @param  array{kid?:string,payload?:string,sig?:string}  $envelope
     * @param  array<string,string>  $keys  kid => raw 32-byte public key
     * @param  array<int,string>  $seen  job ids already seen
     */
    public static function verdict(array $envelope, array $keys, int $now, string $deviceId, string $deviceUuid, array $seen = []): string
    {
        $kid = (string) ($envelope['kid'] ?? '');
        $payload = base64_decode((string) ($envelope['payload'] ?? ''), true);
        $sig = base64_decode((string) ($envelope['sig'] ?? ''), true);

        if (! isset($keys[$kid]) || $payload === false || $sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return 'bad_signature';
        }
        if (! sodium_crypto_sign_verify_detached($sig, $payload, $keys[$kid])) {
            return 'bad_signature';
        }

        $job = json_decode($payload, true);
        if (! is_array($job) || ($job['v'] ?? null) !== 1) {
            return 'bad_version';
        }
        if (($job['device_id'] ?? null) !== $deviceId || ($job['device_uuid'] ?? null) !== $deviceUuid) {
            return 'wrong_device';
        }

        $issued = (int) ($job['issued_at'] ?? 0);
        $expires = (int) ($job['expires_at'] ?? 0);
        if ($now > $expires) {
            return 'expired';
        }
        if ($issued - 300 > $now) {
            return 'not_yet_valid';
        }
        if (in_array($job['job_id'] ?? '', $seen, true)) {
            return 'replay';
        }

        return 'valid';
    }
}
