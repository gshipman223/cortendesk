<?php

// Modified by GIA Consulting: gia_mgmt injection into the stock /api/heartbeat reply.

use App\Models\Device;
use App\Models\MgmtJob;
use App\Models\MgmtSetting;
use App\Models\User;
use App\Services\Mgmt\JobService;
use App\Services\Mgmt\Signer;

require_once __DIR__.'/../../Mgmt/helpers.php';

beforeEach(function () {
    $this->pub = mgmtUseTestKey();
    $this->admin = User::factory()->admin()->create();
});
afterEach(fn () => Signer::useSecretKeyForTesting(null));

function mgmtBeat(Device $d, array $extra = [])
{
    return test()->postJson('/api/heartbeat', array_merge(['id' => $d->rustdesk_id, 'uuid' => $d->uuid, 'ver' => 1004002], $extra));
}

it('leaves the stock reply byte-identical when nothing is queued and a token exists', function () {
    $d = mgmtDevice();
    mgmtToken($d);
    mgmtBeat($d)->assertOk(); // settle any first-contact state

    config(['mgmt.enabled' => false]);
    $stock = mgmtBeat($d)->assertOk()->getContent();
    config(['mgmt.enabled' => true]);
    $withMgmt = mgmtBeat($d)->assertOk()->getContent();

    expect($withMgmt)->toBe($stock)->not->toContain('gia_mgmt');
});

it('hints enrolment to an approved device without a token', function () {
    $d = mgmtDevice();
    mgmtBeat($d)->assertOk()->assertJsonPath('gia_mgmt', ['v' => 1, 'jobs' => [], 'enroll' => 1]);

    config(['mgmt.heartbeat.enroll_hint' => false]);
    mgmtBeat($d)->assertOk()->assertJsonMissingPath('gia_mgmt');
});

it('delivers signed jobs oldest first, at most 10, re-delivering until a report arrives', function () {
    $d = mgmtDevice();
    mgmtToken($d);
    $svc = app(JobService::class);
    $jobs = collect(range(1, 12))->map(fn () => $svc->create($d, 'agent.ping', [], $this->admin));

    $out = mgmtBeat($d)->assertOk()->json('gia_mgmt');
    expect($out['v'])->toBe(1)->and($out['jobs'])->toHaveCount(10)->and($out)->not->toHaveKey('enroll');

    foreach ($out['jobs'] as $i => $env) {
        $payload = mgmtDecode($env);
        expect($payload['job_id'])->toBe($jobs[$i]->ulid)
            ->and($payload['device_id'])->toBe($d->rustdesk_id)
            ->and($payload['device_uuid'])->toBe($d->uuid)
            ->and(sodium_crypto_sign_verify_detached(base64_decode($env['sig']), base64_decode($env['payload']), $this->pub))->toBeTrue();
    }
    expect(MgmtJob::where('state', 'sent')->count())->toBe(10)
        ->and(MgmtJob::where('state', 'queued')->count())->toBe(2);

    // No report yet: the same ten come again.
    $again = mgmtBeat($d)->json('gia_mgmt.jobs');
    expect(array_column($again, 'payload'))->toBe(array_column($out['jobs'], 'payload'))
        ->and($jobs[0]->fresh()->deliveries)->toBe(2);
});

it('re-signs for the uuid the client actually sends', function () {
    $d = mgmtDevice();
    mgmtToken($d);
    $job = app(JobService::class)->create($d, 'agent.ping', [], $this->admin);
    $d->update(['uuid' => 'bGF0ZS11dWlk']);

    $env = mgmtBeat($d->fresh())->json('gia_mgmt.jobs.0');
    expect(mgmtDecode($env)['device_uuid'])->toBe('bGF0ZS11dWlk')
        ->and(mgmtDecode($env)['job_id'])->toBe($job->ulid);
});

it('injects nothing for a pending, recycled or uuid-mismatched device', function () {
    $svc = app(JobService::class);

    $pending = mgmtDevice();
    $svc->create($pending, 'agent.ping', [], $this->admin);
    $pending->update(['status' => Device::STATUS_PENDING]);
    mgmtBeat($pending)->assertJsonMissingPath('gia_mgmt');

    $trashed = mgmtDevice();
    $svc->create($trashed, 'agent.ping', [], $this->admin);
    $trashed->delete();
    test()->postJson('/api/heartbeat', ['id' => $trashed->rustdesk_id, 'uuid' => $trashed->uuid])->assertJsonMissingPath('gia_mgmt');

    $other = mgmtDevice();
    $svc->create($other, 'agent.ping', [], $this->admin);
    mgmtBeat($other, ['uuid' => base64_encode('impostor')])->assertJsonMissingPath('gia_mgmt');
    test()->postJson('/api/heartbeat', ['id' => $other->rustdesk_id])->assertJsonMissingPath('gia_mgmt');

    expect(MgmtJob::where('state', 'sent')->count())->toBe(0);
});

it('holds jobs while paused, before not_before, and when no key is configured', function () {
    $d = mgmtDevice();
    mgmtToken($d);
    $svc = app(JobService::class);
    $held = $svc->create($d, 'agent.ping', [], $this->admin, ['hold' => true]);
    expect($held->state)->toBe('queued');

    // Held jobs are never sent.
    mgmtBeat($d)->assertJsonMissingPath('gia_mgmt');

    $svc->create($d, 'agent.ping', [], $this->admin);
    MgmtSetting::put('paused_all', '1');
    mgmtBeat($d)->assertJsonMissingPath('gia_mgmt');
    expect(fn () => $svc->create($d, 'agent.ping', [], $this->admin))->toThrow(\App\Services\Mgmt\InvalidParams::class);
    MgmtSetting::put('paused_all', '0');
    expect(mgmtBeat($d)->json('gia_mgmt.jobs'))->toHaveCount(1);
    MgmtJob::query()->update(['state' => 'queued']);

    Signer::useSecretKeyForTesting(null);
    config(['mgmt.signing_key_path' => '/nonexistent/signing.key']);
    app()->forgetInstance(Signer::class);
    app()->forgetInstance(JobService::class);
    mgmtBeat($d)->assertJsonMissingPath('gia_mgmt');
    mgmtBeat(mgmtDevice())->assertJsonMissingPath('gia_mgmt'); // no enrol hint without a key either
});
