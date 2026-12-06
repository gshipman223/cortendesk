<?php

// Modified by GIA Consulting: telemetry ingest (spec §5) and job expiry.

use App\Models\MgmtJob;
use App\Models\MgmtSetting;
use App\Models\MgmtTelemetryHistory;
use App\Models\MgmtTelemetryLatest;
use App\Models\User;
use App\Services\Mgmt\JobService;
use App\Services\Mgmt\Signer;

require_once __DIR__.'/../../Mgmt/helpers.php';

beforeEach(function () {
    mgmtUseTestKey();
    $this->admin = User::factory()->admin()->create();
    $this->device = mgmtDevice();
    $this->token = mgmtToken($this->device);
});
afterEach(fn () => Signer::useSecretKeyForTesting(null));

function mgmtSample(array $over = []): array
{
    return array_merge([
        'ts' => time(), 'agent_version' => '0.1.0', 'os' => 'windows', 'os_version' => 'Windows 11 Pro 24H2',
        'arch' => 'x86_64', 'hostname' => '<b>PC</b>', 'uptime' => 3600, 'cpu_pct' => 37.5, 'cpu_count' => 8,
        'mem_total' => 16_000, 'mem_used' => 12_000,
        'disks' => [['mount' => 'C:', 'fs' => 'NTFS', 'total' => 1000, 'free' => 80], ['mount' => 'D:', 'fs' => 'NTFS', 'total' => 1000, 'free' => 500]],
        'users' => [['name' => 'alice', 'session' => 'console', 'since' => 1]],
        'nics' => [['name' => 'Ethernet', 'mac' => 'AA:BB:CC:DD:EE:FF', 'ipv4' => ['192.168.1.20/24']]],
        'elevated' => true, 'pending_reboot' => false, 'mgmt_paused' => false,
        'evil_extra' => 'dropped',
    ], $over);
}

it('stores a sanitised latest snapshot and a 5-minute history', function () {
    test()->withToken($this->token)->postJson('/api/mgmt/telemetry', mgmtBody($this->device, mgmtSample()))->assertOk();

    $t = MgmtTelemetryLatest::sole();
    expect($t->device_id)->toBe($this->device->id)
        ->and((float) $t->cpu_pct)->toBe(37.5)
        ->and((float) $t->disk_min_free_pct)->toBe(8.0)
        ->and($t->memPct())->toEqual(75.0)
        ->and($t->elevated)->toBeTrue()
        ->and($t->data)->not->toHaveKey('evil_extra')->not->toHaveKey('id')
        ->and($t->data['nics'][0]['mac'])->toBe('aa:bb:cc:dd:ee:ff')
        ->and(MgmtTelemetryHistory::count())->toBe(1);

    // Within 5 minutes: latest moves, history does not.
    test()->withToken($this->token)->postJson('/api/mgmt/telemetry', mgmtBody($this->device, mgmtSample(['cpu_pct' => 250])))->assertOk();
    expect((float) $t->fresh()->cpu_pct)->toBe(100.0)->and(MgmtTelemetryHistory::count())->toBe(1);

    $this->travel(6)->minutes();
    test()->withToken($this->token)->postJson('/api/mgmt/telemetry', mgmtBody($this->device, mgmtSample()))->assertOk();
    expect(MgmtTelemetryHistory::count())->toBe(2);

    $this->travel(25)->hours();
    $this->artisan('mgmt:prune')->assertSuccessful();
    expect(MgmtTelemetryHistory::count())->toBe(0);
});

it('needs the device token and keeps accepting while delivery is paused', function () {
    test()->postJson('/api/mgmt/telemetry', mgmtBody($this->device, mgmtSample()))->assertStatus(401);

    MgmtSetting::put('paused_all', '1');
    test()->withToken($this->token)->postJson('/api/mgmt/telemetry', mgmtBody($this->device, mgmtSample()))->assertOk();

    config(['mgmt.enabled' => false]);
    test()->withToken($this->token)->postJson('/api/mgmt/telemetry', mgmtBody($this->device, mgmtSample()))->assertStatus(503);
});

it('expires queued jobs, times out silent ones, and never delivers either', function () {
    $svc = app(JobService::class);
    $queued = $svc->create($this->device, 'agent.ping', [], $this->admin);     // info: 600 s
    $sent = $svc->create($this->device, 'agent.ping', [], $this->admin);
    $running = $svc->create($this->device, 'script.run', \App\Livewire\Mgmt\DeviceManage::scriptParams('powershell', 'Get-Date', 60, 'system'), $this->admin);
    $fresh = $svc->create($this->device, 'software.list', [], $this->admin, ['ttl' => 7200]);
    $sent->update(['state' => 'sent', 'sent_at' => now()]);
    $running->update(['state' => 'running']);

    $this->travel(601)->seconds();
    expect($svc->expireFor())->toBe(1);
    expect($queued->fresh())->state->toBe('expired')->reason->toBe('expired')
        ->and($sent->fresh()->state)->toBe('sent');

    $this->travel(300)->seconds();
    $svc->expireFor();
    expect($sent->fresh())->state->toBe('timed_out')->reason->toBe('no_report')
        ->and($running->fresh()->state)->toBe('running')
        ->and($fresh->fresh()->state)->toBe('queued');

    $this->travel(2)->days();
    $this->artisan('mgmt:tick')->assertSuccessful();
    expect($running->fresh()->state)->toBe('timed_out')
        ->and($fresh->fresh()->state)->toBe('expired');

    test()->postJson('/api/heartbeat', ['id' => $this->device->rustdesk_id, 'uuid' => $this->device->uuid])->assertJsonMissingPath('gia_mgmt');
});

it('only cancels jobs that are still queued', function () {
    $svc = app(JobService::class);
    $a = $svc->create($this->device, 'agent.ping', [], $this->admin);
    $b = $svc->create($this->device, 'agent.ping', [], $this->admin);
    $b->update(['state' => 'sent']);

    expect($svc->cancel($a))->toBeTrue()->and($svc->cancel($b))->toBeFalse()
        ->and($a->fresh()->state)->toBe('cancelled')->and($b->fresh()->state)->toBe('sent');
});

it('keeps an unknown login time as null rather than 1970', function () {
    test()->withToken($this->token)->postJson('/api/mgmt/telemetry', mgmtBody($this->device, mgmtSample([
        'users' => [['name' => 'alice', 'session' => 'console', 'since' => null], ['name' => 'bob', 'session' => 'rdp', 'since' => 1796500000], ['name' => 'eve', 'session' => 'x', 'since' => 'junk']],
    ])))->assertOk();

    expect(array_column(MgmtTelemetryLatest::sole()->data['users'], 'since'))->toBe([null, 1796500000, null]);
});
