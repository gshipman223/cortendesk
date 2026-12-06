<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md §2).

namespace App\Services\Mgmt;

use RuntimeException;

/**
 * Ed25519 job signing (spec §2). The secret key file holds base64 of the
 * 64-byte sodium secret key. The signature covers the RAW payload bytes, so
 * nothing is ever canonicalised: whatever bytes we sign are the bytes we ship.
 *
 * The secret is read on demand and never cached in a property that could end
 * up in a serialised Livewire snapshot, a log line or an exception dump.
 */
class Signer
{
    /** Test hook: a 64-byte secret key used instead of the key file. */
    private static ?string $override = null;

    public function __construct(private ?string $path = null)
    {
        $this->path ??= (string) config('mgmt.signing_key_path');
    }

    public static function useSecretKeyForTesting(?string $secretKey): void
    {
        self::$override = $secretKey;
    }

    /** Deterministic keypair from a 32-byte seed (vector generation / tests only). */
    public static function secretKeyFromSeed(string $seed): string
    {
        if (strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            throw new RuntimeException('seed must be 32 bytes');
        }

        return sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($seed));
    }

    public static function kidFor(string $publicKey): string
    {
        return substr(hash('sha256', $publicKey), 0, 8);
    }

    public function isConfigured(): bool
    {
        try {
            $this->secretKey();

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    public function publicKey(): string
    {
        return sodium_crypto_sign_publickey_from_secretkey($this->secretKey());
    }

    public function publicKeyBase64(): string
    {
        return base64_encode($this->publicKey());
    }

    public function kid(): string
    {
        return self::kidFor($this->publicKey());
    }

    /**
     * Sign payload bytes and return the wire envelope (spec §2).
     *
     * @return array{kid:string,payload:string,sig:string}
     */
    public function envelope(string $payloadBytes): array
    {
        $secret = $this->secretKey();
        $sig = sodium_crypto_sign_detached($payloadBytes, $secret);
        $kid = self::kidFor(sodium_crypto_sign_publickey_from_secretkey($secret));
        sodium_memzero($secret);

        return [
            'kid' => $kid,
            'payload' => base64_encode($payloadBytes),
            'sig' => base64_encode($sig),
        ];
    }

    /** Create a new key file. Refuses to overwrite. Returns the public key (raw). */
    public function generate(): string
    {
        $path = $this->path;
        if ($path === '' || file_exists($path)) {
            throw new RuntimeException("refusing to overwrite existing signing key at {$path}");
        }

        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException("cannot create {$dir}");
        }

        $keypair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($keypair);
        $public = sodium_crypto_sign_publickey($keypair);

        $old = umask(0077);
        try {
            // x mode: fails if the file appeared since the check above.
            $fh = @fopen($path, 'x');
            if ($fh === false) {
                throw new RuntimeException("refusing to overwrite existing signing key at {$path}");
            }
            fwrite($fh, base64_encode($secret));
            fclose($fh);
            @chmod($path, 0600);
        } finally {
            umask($old);
            sodium_memzero($secret);
            sodium_memzero($keypair);
        }

        return $public;
    }

    private function secretKey(): string
    {
        if (self::$override !== null) {
            return self::$override;
        }

        $path = $this->path;
        if ($path === '' || ! is_readable($path)) {
            throw new RuntimeException('management signing key not found; run php artisan mgmt:keygen');
        }

        $raw = base64_decode(trim((string) file_get_contents($path)), true);
        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new RuntimeException('management signing key is not base64 of a 64-byte Ed25519 secret key');
        }

        return $raw;
    }
}
