<?php

// Modified by GIA Consulting: TOFU enrolment (spec §4) and the §9 nonce recovery.

use App\Models\Device;
use App\Models\MgmtDeviceToken;
use App\Models\User;
use App\Services\Mgmt\Signer;
use App\Services\Mgmt\TokenService;

require_once __DIR__.'/../../Mgmt/helpers.php';

beforeEach(fn () => mgmtUseTestKey());
afterEach(fn () => Signer::useSecretKeyForTesting(null));

function mgmtEnroll(Device $d, array $extra = [])
{
    return test()->postJson('/api/mgmt/enroll', array_merge(mgmtBody($d), ['agent_version' => '0.1.0', 'os' => 'windows', 'arch' => 'x86_64'], $extra));
}

it('issues one token on first use and stores only its hash', function () {
    $d = mgmtDevice();
    $token = mgmtEnroll($d, ['nonce' => 'n-1'])->assertOk()->json('token');

    expect($token)->toMatch('/^[A-Za-z0-9_-]{43}$/');
    $row = MgmtDeviceToken::sole();
    expect($row->token_hash)->toBe(hash('sha256', $token))
        ->and($row->device_id)->toBe($d->id)
        ->and($row->agent_version)->toBe('0.1.0')
        ->and(json_encode($row->getAttributes()))->not->toContain($token);

    // The token authenticates; a second enrolment is refused.
    test()->withToken($token)->postJson('/api/mgmt/telemetry', mgmtBody($d, ['cpu_pct' => 1]))->assertOk();
    mgmtEnroll($d)->assertStatus(409)->assertJson(['error' => 'already_enrolled']);
    expect(MgmtDeviceToken::count())->toBe(1);
});

it('refuses unknown, pending, recycled and uuid-mismatched devices', function () {
    test()->postJson('/api/mgmt/enroll', ['id' => '999999999', 'uuid' => 'eA=='])->assertStatus(403);

    $pending = mgmtDevice(['status' => Device::STATUS_PENDING]);
    mgmtEnroll($pending)->assertStatus(403)->assertJson(['error' => 'not_allowed']);

    $trashed = mgmtDevice();
    $trashed->delete();
    mgmtEnroll($trashed)->assertStatus(403);

    $d = mgmtDevice();
    mgmtEnroll($d, ['uuid' => base64_encode('someone-else')])->assertStatus(403);
    mgmtEnroll($d, ['uuid' => ''])->assertStatus(403);

    expect(MgmtDeviceToken::count())->toBe(0);
});

it('re-issues for a lost response with the same unused nonce within 15 minutes', function () {
    $d = mgmtDevice();
    $first = mgmtEnroll($d, ['nonce' => 'abc'])->json('token');

    mgmtEnroll($d, ['nonce' => 'other'])->assertStatus(409);
    mgmtEnroll($d)->assertStatus(409);

    $second = mgmtEnroll($d, ['nonce' => 'abc'])->assertOk()->json('token');
    expect($second)->not->toBe($first)
        ->and(MgmtDeviceToken::active()->count())->toBe(1)
        ->and(MgmtDeviceToken::active()->value('token_hash'))->toBe(hash('sha256', $second));

    test()->withToken($first)->postJson('/api/mgmt/telemetry', mgmtBody($d))->assertStatus(401);
});

it('does not re-issue once the token has been used or the window has passed', function () {
    $d = mgmtDevice();
    $token = mgmtEnroll($d, ['nonce' => 'abc'])->json('token');
    test()->withToken($token)->postJson('/api/mgmt/telemetry', mgmtBody($d))->assertOk();
    mgmtEnroll($d, ['nonce' => 'abc'])->assertStatus(409);

    $d2 = mgmtDevice();
    mgmtEnroll($d2, ['nonce' => 'xyz'])->assertOk();
    $this->travel(16)->minutes();
    mgmtEnroll($d2, ['nonce' => 'xyz'])->assertStatus(409);
});

it('lets an admin reset the token so the next heartbeat asks for enrolment again', function () {
    $d = mgmtDevice();
    $token = mgmtEnroll($d)->json('token');
    $admin = User::factory()->admin()->create();

    expect(app(TokenService::class)->reset($d, $admin))->toBe(1);
    test()->withToken($token)->postJson('/api/mgmt/telemetry', mgmtBody($d))->assertStatus(401);
    test()->postJson('/api/heartbeat', ['id' => $d->rustdesk_id, 'uuid' => $d->uuid])->assertJsonPath('gia_mgmt.enroll', 1);
    mgmtEnroll($d)->assertOk();
});
