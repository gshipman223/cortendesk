<?php

// Modified by GIA Consulting: shared helpers for the GIA RD remote management tests.

use App\Models\Device;
use App\Models\MgmtDeviceToken;
use App\Services\Mgmt\Access;
use App\Services\Mgmt\Signer;

const MGMT_TEST_SEED = "\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07\x07";

function mgmtUseTestKey(): string
{
    $secret = Signer::secretKeyFromSeed(MGMT_TEST_SEED);
    Signer::useSecretKeyForTesting($secret);
    Access::flush();

    return sodium_crypto_sign_publickey_from_secretkey($secret);
}

function mgmtDevice(array $attrs = []): Device
{
    static $n = 0;
    $n++;

    return Device::create(array_merge([
        'rustdesk_id' => (string) (500000000 + $n),
        'uuid' => base64_encode('mgmt-test-uuid-'.$n),
        'hostname' => 'HOST-'.$n,
        'os' => 'windows / Windows 11 Pro',
        'status' => Device::STATUS_ACTIVE,
        'last_online_at' => now(),
    ], $attrs));
}

/** Give the device an active token and return the bearer. */
function mgmtToken(Device $device, array $attrs = []): string
{
    $token = 'tok-'.bin2hex(random_bytes(16));
    MgmtDeviceToken::create(array_merge([
        'device_id' => $device->id,
        'token_hash' => hash('sha256', $token),
    ], $attrs));

    return $token;
}

function mgmtBody(Device $device, array $extra = []): array
{
    return array_merge(['id' => $device->rustdesk_id, 'uuid' => $device->uuid], $extra);
}

function mgmtDecode(array $envelope): array
{
    return json_decode(base64_decode($envelope['payload']), true);
}
