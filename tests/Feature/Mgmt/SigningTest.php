<?php

// Modified by GIA Consulting: signing, key commands and the shared test vectors.

use App\Models\User;
use App\Services\Mgmt\JobService;
use App\Services\Mgmt\Signer;
use App\Services\Mgmt\Verifier;

require_once __DIR__.'/../../Mgmt/helpers.php';

afterEach(fn () => Signer::useSecretKeyForTesting(null));

it('reproduces the published vector key from the TEST-ONLY seed', function () {
    $v = json_decode(file_get_contents(base_path('docs/gia/mgmt-test-vectors.json')), true);
    $secret = Signer::secretKeyFromSeed(str_repeat("\x42", 32));
    $pub = sodium_crypto_sign_publickey_from_secretkey($secret);

    expect(base64_encode($pub))->toBe($v['public_key'])
        ->and(Signer::kidFor($pub))->toBe($v['kid'])
        ->and($v['notice'])->toContain('TEST ONLY');
});

it('gives every vector its expected verdict', function () {
    $v = json_decode(file_get_contents(base_path('docs/gia/mgmt-test-vectors.json')), true);
    $keys = [$v['kid'] => base64_decode($v['public_key'])];

    expect($v['cases'])->toHaveCount(7);
    foreach ($v['cases'] as $case) {
        $got = Verifier::verdict($case['envelope'], $keys, $v['now'], $v['device_id'], $v['device_uuid'], $v['seen_job_ids']);
        expect($got)->toBe($case['expected'], $case['name']);
    }
    $this->artisan('mgmt:vectors')->assertSuccessful();
});

it('signs the raw payload bytes so the agent-side verifier accepts them', function () {
    Signer::useSecretKeyForTesting(Signer::secretKeyFromSeed(str_repeat("\x42", 32)));
    $signer = new Signer;
    $bytes = '{"v":1,"job_id":"01JF8000000000000000000000","device_id":"10001","device_uuid":"Z2lhLXZlY3Rvci1kZXZpY2U=","action":"agent.ping","params":{},"issued_at":1796500000,"expires_at":1796500600,"issuer":"vector"}';
    $env = $signer->envelope($bytes);

    expect($env['kid'])->toBe('3097e2de')
        ->and(base64_decode($env['payload']))->toBe($bytes)
        // Ed25519 is deterministic: identical to the committed valid_ping vector.
        ->and($env['sig'])->toBe('DSq39DnPAFH7fxWfbZpzny7b988X9VQm1UvNcqaovZtA/lTF2KD2DS/0z94r3DECvZbbP/LzR8FczvAUvqD7BA==');

    $tampered = $env;
    $tampered['payload'] = base64_encode(str_replace('vector', 'evil', $bytes));
    expect(Verifier::verdict($tampered, ['3097e2de' => $signer->publicKey()], 1796500000, '10001', 'Z2lhLXZlY3Rvci1kZXZpY2U='))->toBe('bad_signature');
});

it('creates a key once, 0600, prints only the public key, and refuses to overwrite', function () {
    $path = sys_get_temp_dir().'/mgmt-key-'.bin2hex(random_bytes(4)).'/signing.key';
    config(['mgmt.signing_key_path' => $path]);

    $this->artisan('mgmt:keygen')->expectsOutputToContain('Public key')->assertSuccessful();
    expect(file_exists($path))->toBeTrue()
        ->and(fileperms($path) & 0777)->toBe(0600);

    $secretB64 = trim(file_get_contents($path));
    $pub = base64_encode(sodium_crypto_sign_publickey_from_secretkey(base64_decode($secretB64)));
    $this->artisan('mgmt:keygen')->assertFailed();
    expect(trim(file_get_contents($path)))->toBe($secretB64);

    $this->artisan('mgmt:pubkey')->expectsOutput($pub)->doesntExpectOutputToContain($secretB64)->assertSuccessful();

    @unlink($path);
    @rmdir(dirname($path));
});

it('builds payloads exactly as spec section 2 describes', function () {
    $pub = mgmtUseTestKey();
    $device = mgmtDevice();
    $admin = User::factory()->admin()->create(['username' => 'gavin']);

    $job = app(JobService::class)->create($device, 'agent.ping', [], $admin);
    $payload = json_decode(base64_decode($job->payload), true);

    expect(array_keys($payload))->toBe(['v', 'job_id', 'device_id', 'device_uuid', 'action', 'params', 'issued_at', 'expires_at', 'issuer'])
        ->and($payload['v'])->toBe(1)
        ->and($payload['job_id'])->toBe($job->ulid)->toHaveLength(26)
        ->and($payload['device_uuid'])->toBe($device->uuid)
        ->and($payload['issuer'])->toBe('gavin')
        ->and($payload['expires_at'] - $payload['issued_at'])->toBe(600)
        ->and(base64_decode($job->payload))->toContain('"params":{}')
        ->and(sodium_crypto_sign_verify_detached(base64_decode($job->sig), base64_decode($job->payload), $pub))->toBeTrue()
        ->and($job->kid)->toBe(Signer::kidFor($pub));
});
