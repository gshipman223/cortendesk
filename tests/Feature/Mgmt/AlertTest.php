<?php

// Modified by GIA Consulting: alert rule evaluation, dedupe, recovery, digest and mail.

use App\Models\MgmtAlertEvent;
use App\Models\MgmtAlertRule;
use App\Models\MgmtJob;
use App\Models\MgmtTelemetryLatest;
use App\Models\User;
use App\Services\Mgmt\AlertService;
use App\Services\Mgmt\JobService;
use App\Services\Mgmt\Mail\AlertDigestMail;
use App\Services\Mgmt\Mail\AlertMail;
use App\Services\Mgmt\Signer;
use Illuminate\Support\Facades\Mail;

require_once __DIR__.'/../../Mgmt/helpers.php';

beforeEach(function () {
    mgmtUseTestKey();
    Mail::fake();
    $this->admin = User::factory()->admin()->create(['email' => 'boss@example.test']);
});
afterEach(fn () => Signer::useSecretKeyForTesting(null));

function mgmtRule(string $type, array $attrs = []): MgmtAlertRule
{
    return MgmtAlertRule::create(array_merge(['name' => ucfirst($type), 'type' => $type, 'scope' => 'global', 'enabled' => true], $attrs));
}

function mgmtTelemetry($device, array $attrs): MgmtTelemetryLatest
{
    return MgmtTelemetryLatest::updateOrCreate(['device_id' => $device->id], array_merge([
        'ts' => time(), 'received_at' => now(), 'cpu_pct' => 5, 'mem_total' => 100, 'mem_used' => 10,
        'disk_min_free_pct' => 50, 'data' => ['disks' => [['mount' => 'C:', 'total' => 100, 'free' => 50]]],
    ], $attrs));
}

it('opens an offline alert once, mails it once, and mails the recovery', function () {
    $d = mgmtDevice(['hostname' => 'RECEPTION-PC', 'last_online_at' => now()->subMinutes(30)]);
    mgmtRule('offline', ['params' => ['minutes' => 10], 'recipients' => 'it@example.test']);
    $svc = app(AlertService::class);

    expect($svc->evaluate()['opened'])->toBe(1);
    $svc->evaluate();
    expect(MgmtAlertEvent::count())->toBe(1)->and(MgmtAlertEvent::sole()->state)->toBe('open');
    Mail::assertSent(AlertMail::class, 1);
    Mail::assertSent(AlertMail::class, function (AlertMail $m) {
        return $m->hasTo('it@example.test') && ! $m->recovery
            && str_starts_with($m->envelope()->subject, '[GIA RD] ')
            && $m->hasFrom('rd@giaconsulting.com.au', 'GIA RD');
    });

    $d->update(['last_online_at' => now()]);
    expect($svc->evaluate()['resolved'])->toBe(1);
    expect(MgmtAlertEvent::sole())->state->toBe('resolved')->open_key->toBeNull();
    Mail::assertSent(AlertMail::class, fn (AlertMail $m) => $m->recovery);
});

it('falls back to active super-admins when a rule names no recipients', function () {
    mgmtDevice(['last_online_at' => now()->subHour()]);
    User::factory()->admin()->create(['email' => 'off@example.test', 'is_active' => false]);
    mgmtRule('offline');

    app(AlertService::class)->evaluate();
    Mail::assertSent(AlertMail::class, fn (AlertMail $m) => $m->hasTo('boss@example.test'));
    Mail::assertNotSent(AlertMail::class, fn (AlertMail $m) => $m->hasTo('off@example.test'));
});

it('applies hysteresis to low disk and ignores stale telemetry', function () {
    $d = mgmtDevice();
    mgmtRule('disk_low', ['params' => ['free_pct' => 10]]);
    $svc = app(AlertService::class);

    mgmtTelemetry($d, ['disk_min_free_pct' => 8]);
    $svc->evaluate();
    expect(MgmtAlertEvent::where('state', 'open')->count())->toBe(1);

    mgmtTelemetry($d, ['disk_min_free_pct' => 11]); // above 10 but below 12
    $svc->evaluate();
    expect(MgmtAlertEvent::where('state', 'open')->count())->toBe(1);

    mgmtTelemetry($d, ['disk_min_free_pct' => 13, 'received_at' => now()->subHour()]); // stale: no verdict
    $svc->evaluate();
    expect(MgmtAlertEvent::where('state', 'open')->count())->toBe(1);

    mgmtTelemetry($d, ['disk_min_free_pct' => 13]);
    $svc->evaluate();
    expect(MgmtAlertEvent::where('state', 'open')->count())->toBe(0);
});

it('only alerts on CPU that stays high for the sustained window', function () {
    $d = mgmtDevice();
    mgmtRule('cpu_high', ['params' => ['pct' => 90, 'minutes' => 15]]);
    $svc = app(AlertService::class);

    mgmtTelemetry($d, ['cpu_pct' => 97]);
    $svc->evaluate();
    $this->travel(10)->minutes();
    mgmtTelemetry($d, ['cpu_pct' => 97]);
    $svc->evaluate();
    expect(MgmtAlertEvent::count())->toBe(0);

    $this->travel(6)->minutes();
    mgmtTelemetry($d, ['cpu_pct' => 95]);
    $svc->evaluate();
    expect(MgmtAlertEvent::where('state', 'open')->count())->toBe(1);
    Mail::assertSent(AlertMail::class, 1);

    // A dip resets the clock.
    mgmtTelemetry($d, ['cpu_pct' => 20]);
    $svc->evaluate();
    expect(MgmtAlertEvent::where('state', 'open')->count())->toBe(0);
});

it('mails a job failure for matching job rules', function () {
    $d = mgmtDevice();
    $token = mgmtToken($d);
    mgmtRule('job_failed');
    $job = app(JobService::class)->create($d, 'agent.ping', [], $this->admin);

    test()->withToken($token)->postJson('/api/mgmt/report', mgmtBody($d, ['job_id' => $job->ulid, 'state' => 'failed', 'exit_code' => 1]))->assertOk();
    expect(MgmtAlertEvent::where('type', 'job_failed')->count())->toBe(1);
    Mail::assertSent(AlertMail::class, 1);
});

it('alerts on a watched service from the latest svc.list result and queues the refresh itself', function () {
    $d = mgmtDevice();
    mgmtToken($d); // system refresh jobs only go to enrolled, online devices
    mgmtRule('service_stopped', ['params' => ['services' => ['Spooler']]]);
    $svc = app(AlertService::class);

    $svc->evaluate();
    expect(MgmtJob::where('action', 'svc.list')->where('issuer_name', 'system')->count())->toBe(1)
        ->and(MgmtAlertEvent::count())->toBe(0);

    MgmtJob::where('action', 'svc.list')->update(['state' => 'succeeded', 'finished_at' => now(),
        'result' => json_encode(['services' => [['name' => 'Spooler', 'state' => 'stopped']]])]);
    $svc->evaluate();
    expect(MgmtAlertEvent::sole())->state->toBe('open')->value->toBe('Spooler');
});

it('holds digest-rule alerts for one daily mail and defers mail in quiet hours', function () {
    mgmtDevice(['last_online_at' => now()->subHour()]);
    mgmtRule('offline', ['digest' => true]);
    $svc = app(AlertService::class);

    $svc->evaluate();
    Mail::assertNothingSent();
    expect($svc->sendDigests())->toBe(1);
    Mail::assertSent(AlertDigestMail::class, 1);
    expect($svc->sendDigests())->toBe(0);

    $rule = mgmtRule('reboot_required', ['quiet_start' => '22:00', 'quiet_end' => '07:00']);
    $mel = fn (string $t) => \Illuminate\Support\Carbon::parse('2026-12-08 '.$t, 'Australia/Melbourne');
    expect($svc->inQuietHours($rule, $mel('23:30')))->toBeTrue()
        ->and($svc->inQuietHours($rule, $mel('06:59')))->toBeTrue()
        ->and($svc->inQuietHours($rule, $mel('12:00')))->toBeFalse();
});
