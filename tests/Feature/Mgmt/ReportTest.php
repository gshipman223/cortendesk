<?php

// Modified by GIA Consulting: agent reports: auth (401), idempotency, precedence (spec §3, §9).

use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\MgmtDeviceToken;
use App\Models\MgmtJob;
use App\Models\MgmtJobReport;
use App\Models\User;
use App\Services\Mgmt\JobService;
use App\Services\Mgmt\Signer;

require_once __DIR__.'/../../Mgmt/helpers.php';

beforeEach(function () {
    mgmtUseTestKey();
    $this->admin = User::factory()->admin()->create();
    $this->device = mgmtDevice();
    $this->token = mgmtToken($this->device);
    $this->job = app(JobService::class)->create($this->device, 'agent.ping', [], $this->admin);
});
afterEach(fn () => Signer::useSecretKeyForTesting(null));

function mgmtReport(string $token, Device $d, MgmtJob|string $job, string $state, array $extra = [])
{
    return test()->withToken($token)->postJson('/api/mgmt/report', mgmtBody($d, array_merge([
        'job_id' => $job instanceof MgmtJob ? $job->ulid : $job, 'state' => $state,
    ], $extra)));
}

it('answers 401 without a valid bearer for this device', function () {
    $body = mgmtBody($this->device, ['job_id' => $this->job->ulid, 'state' => 'succeeded']);

    test()->postJson('/api/mgmt/report', $body)->assertStatus(401)->assertJson(['error' => 'unauthorized']);
    test()->withToken('not-a-token')->postJson('/api/mgmt/report', $body)->assertStatus(401);

    // Another device's valid token, or this token with someone else's id/uuid.
    $other = mgmtDevice();
    $otherToken = mgmtToken($other);
    test()->withToken($otherToken)->postJson('/api/mgmt/report', $body)->assertStatus(401);
    test()->withToken($this->token)->postJson('/api/mgmt/report', mgmtBody($other, ['job_id' => $this->job->ulid, 'state' => 'succeeded']))->assertStatus(401);
    test()->withToken($this->token)->postJson('/api/mgmt/report', array_merge($body, ['uuid' => base64_encode('x')]))->assertStatus(401);

    MgmtDeviceToken::query()->update(['revoked_at' => now()]);
    test()->withToken($this->token)->postJson('/api/mgmt/report', $body)->assertStatus(401);

    expect($this->job->fresh()->state)->toBe('queued')->and(MgmtJobReport::count())->toBe(0);
});

it('refuses unknown states and jobs, and never lets a device report on another device\'s job', function () {
    mgmtReport($this->token, $this->device, $this->job, 'exploded')->assertStatus(422);
    mgmtReport($this->token, $this->device, '01JF8000000000000000000000', 'succeeded')->assertStatus(404);

    $other = mgmtDevice();
    $foreign = app(JobService::class)->create($other, 'agent.ping', [], $this->admin);
    mgmtReport($this->token, $this->device, $foreign, 'succeeded')->assertStatus(404);
    expect($foreign->fresh()->state)->toBe('queued');
});

it('accepts and logs a rejection of a job the console never issued', function () {
    mgmtReport($this->token, $this->device, '01JF8999999999999999999999', 'rejected', ['reason' => 'bad_signature'])
        ->assertOk()->assertJson(['ok' => true]);

    expect(ConsoleAudit::where('action', 'mgmt.security')->value('summary'))->toContain('bad_signature');
});

it('is idempotent per (job, state) and terminal states are final', function () {
    mgmtReport($this->token, $this->device, $this->job, 'received')->assertOk();
    mgmtReport($this->token, $this->device, $this->job, 'running')->assertOk();
    mgmtReport($this->token, $this->device, $this->job, 'succeeded', ['exit_code' => 0, 'output' => 'pong'])->assertOk();
    // Replays and late stragglers.
    mgmtReport($this->token, $this->device, $this->job, 'succeeded', ['exit_code' => 0, 'output' => 'REPLAYED'])->assertOk();
    mgmtReport($this->token, $this->device, $this->job, 'failed', ['exit_code' => 1])->assertOk();
    mgmtReport($this->token, $this->device, $this->job, 'running')->assertOk();

    $job = $this->job->fresh();
    expect($job->state)->toBe('succeeded')
        ->and($job->output)->toBe('pong')
        ->and($job->exit_code)->toBe(0)
        ->and($job->finished_at)->not->toBeNull()
        ->and(MgmtJobReport::where('job_id', $job->id)->pluck('state')->sort()->values()->all())->toBe(['received', 'running', 'succeeded']);
});

it('keeps updating progress on a repeated non-terminal state', function () {
    mgmtReport($this->token, $this->device, $this->job, 'downloading', ['progress' => ['done' => 10, 'total' => 100]]);
    mgmtReport($this->token, $this->device, $this->job, 'downloading', ['progress' => ['done' => 60, 'total' => 100, 'evil' => 1]]);

    expect($this->job->fresh()->progress)->toBe(['done' => 60, 'total' => 100])
        ->and(MgmtJobReport::count())->toBe(1);
});

it('maps installer exit codes 3010 and 1641 to reboot_required', function (int $code) {
    mgmtReport($this->token, $this->device, $this->job, 'succeeded', ['exit_code' => $code]);
    expect($this->job->fresh())->state->toBe('reboot_required')->exit_code->toBe($code);
})->with([3010, 1641]);

it('lets a real agent outcome replace a console-inferred timeout, but not the reverse', function () {
    $this->job->update(['state' => 'timed_out', 'reason' => 'no_report', 'finished_at' => now()]);
    mgmtReport($this->token, $this->device, $this->job, 'running')->assertOk();
    expect($this->job->fresh()->state)->toBe('timed_out');

    mgmtReport($this->token, $this->device, $this->job, 'failed', ['exit_code' => 2, 'reason' => 'boom'])->assertOk();
    expect($this->job->fresh())->state->toBe('failed')->reason->toBe('boom');

    mgmtReport($this->token, $this->device, $this->job, 'succeeded')->assertOk();
    expect($this->job->fresh()->state)->toBe('failed');
});

it('caps stored output at 64 KiB', function () {
    mgmtReport($this->token, $this->device, $this->job, 'succeeded', ['output' => str_repeat('a', 200 * 1024)]);
    expect(strlen($this->job->fresh()->output))->toBeLessThanOrEqual(64 * 1024 + 64);
});

it('raises a security event when the agent rejects a console-signed job as tampered or misaddressed', function (string $reason) {
    mgmtReport($this->token, $this->device, $this->job, 'rejected', ['reason' => $reason])->assertOk();
    // A replay of the same report does not raise a second one.
    mgmtReport($this->token, $this->device, $this->job, 'rejected', ['reason' => $reason])->assertOk();

    expect($this->job->fresh())->state->toBe('rejected')->reason->toBe($reason);
    $audit = ConsoleAudit::where('action', 'mgmt.security')->get();
    expect($audit)->toHaveCount(1)
        ->and($audit->first()->summary)->toContain($this->job->ulid)->toContain($reason);
})->with(['bad_signature', 'wrong_device']);

it('raises no security event for ordinary rejections such as expiry or replay', function (string $reason) {
    mgmtReport($this->token, $this->device, $this->job, 'rejected', ['reason' => $reason])->assertOk();
    expect(ConsoleAudit::where('action', 'mgmt.security')->count())->toBe(0);
})->with(['expired', 'replay', 'not_yet_valid']);
