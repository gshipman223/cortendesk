<?php

// Modified by GIA Consulting: regressions for the staging real-click E2E findings (client repo
// docs/gia/UI-ISSUES.md): mail-off visibility, network routes, pause state, job timestamps.

use App\Livewire\Mgmt\Alerts;
use App\Livewire\Mgmt\DeviceManage;
use App\Models\MgmtAlertEvent;
use App\Models\MgmtJob;
use App\Models\MgmtTelemetryLatest;
use App\Models\User;
use App\Services\Mgmt\AlertService;
use App\Services\Mgmt\JobService;
use App\Services\Mgmt\Mail\AlertMail;
use App\Services\Mgmt\Signer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

require_once __DIR__.'/../../Mgmt/helpers.php';

beforeEach(function () {
    mgmtUseTestKey();
    Mail::fake();
    Cache::forget('mgmt:alerts:mail_off_warned');
    $this->admin = User::factory()->admin()->create(['email' => 'boss@example.test']);
    $this->device = mgmtDevice(['hostname' => 'E2E-PC']);
    $this->token = mgmtToken($this->device);
});
afterEach(fn () => Signer::useSecretKeyForTesting(null));

function uiReport(string $token, $device, MgmtJob $job, string $state, array $extra = [])
{
    return test()->withToken($token)->postJson('/api/mgmt/report', mgmtBody($device, array_merge([
        'job_id' => $job->ulid, 'state' => $state,
    ], $extra)));
}

it('does not mail with SMTP off and no opt-in fallback, and logs that only once', function () {
    config(['mgmt.mail.use_env_mailer_when_smtp_off' => false]);
    Log::spy();
    $svc = app(AlertService::class);
    $rule = \App\Models\MgmtAlertRule::create(['name' => 'Off', 'type' => 'offline', 'scope' => 'global', 'enabled' => true, 'recipients' => 'it@example.test']);
    $event = MgmtAlertEvent::create(['rule_id' => $rule->id, 'device_id' => $this->device->id, 'type' => 'offline',
        'state' => 'open', 'message' => 'x', 'opened_at' => now()]);

    expect($svc->mailDeliveryOn())->toBeFalse()
        ->and($svc->mail($rule, new AlertMail($event, $rule, false)))->toBeFalse()
        ->and($svc->mail($rule, new AlertMail($event, $rule, false)))->toBeFalse();
    Mail::assertNothingSent();
    Log::shouldHaveReceived('warning')->once()->withArgs(fn ($m) => str_contains($m, 'email delivery is off'));

    config(['mgmt.mail.use_env_mailer_when_smtp_off' => true]);
    expect($svc->mailDeliveryOn())->toBeTrue();
});

it('shows the mail-off banner and "not sent (mail off)" in the alert history', function () {
    config(['mgmt.mail.use_env_mailer_when_smtp_off' => false]);
    $rule = \App\Models\MgmtAlertRule::create(['name' => 'Off', 'type' => 'offline', 'scope' => 'global', 'enabled' => true]);
    MgmtAlertEvent::create(['rule_id' => $rule->id, 'device_id' => $this->device->id, 'type' => 'offline',
        'state' => 'open', 'message' => 'E2E-PC offline', 'opened_at' => now()]);

    Livewire::actingAs($this->admin)->test(Alerts::class)
        ->assertSee(__('mgmt.mail_off_title'))
        ->assertSee(__('mgmt.not_sent_mail_off'))
        ->call('testMail', $rule->id)
        ->assertSet('flashOk', false)
        ->assertSee(__('mgmt.test_failed_mail_off'));

    config(['mgmt.mail.use_env_mailer_when_smtp_off' => true]);
    Livewire::actingAs($this->admin)->test(Alerts::class)
        ->assertDontSee(__('mgmt.mail_off_title'))
        ->assertDontSee(__('mgmt.not_sent_mail_off'));
});

it('renders the raw routing table from net.info in a scrollable pre', function () {
    MgmtTelemetryLatest::create(['device_id' => $this->device->id, 'ts' => time(), 'received_at' => now(), 'data' => []]);
    $job = app(JobService::class)->create($this->device, 'net.info', [], $this->admin);
    $routes = "default via 192.168.0.1 dev eth0 proto dhcp metric 100\n192.168.0.0/24 dev eth0 proto kernel scope link";
    uiReport($this->token, $this->device, $job, 'succeeded', ['exit_code' => 0,
        'result' => ['interfaces' => [], 'dns' => ['192.168.0.1'], 'gateway' => '192.168.0.1', 'routes' => $routes]])->assertOk();

    Livewire::actingAs($this->admin)->test(DeviceManage::class, ['deviceId' => $this->device->id])
        ->call('setPanel', 'network')
        ->assertSee(__('mgmt.routes'))
        ->assertSee(__('mgmt.dns_gateway'))
        ->assertSeeHtml('default via 192.168.0.1 dev eth0 proto dhcp metric 100')
        ->assertDontSee('mgmt.routes')
        ->assertDontSee('mgmt.dns_gateway');
});

it('shows the pause state from the agent.pause result at once and refuses a second toggle while pending', function () {
    $t = MgmtTelemetryLatest::create(['device_id' => $this->device->id, 'ts' => time(), 'data' => [], 'received_at' => now()->subMinute(), 'mgmt_paused' => false]);
    $lw = Livewire::actingAs($this->admin)->test(DeviceManage::class, ['deviceId' => $this->device->id]);

    $lw->call('openModal', 'pause')->call('submitModal');
    $job = MgmtJob::where('action', 'agent.pause')->sole();
    expect($job->params['paused'])->toBeTrue()
        ->and(DeviceManage::pauseState($this->device, $t->fresh())['pending'])->toBeTrue();
    $lw->assertSee(__('mgmt.banner_pause_pending'))->assertSee(__('mgmt.pausing'));

    // Double click while the first request is in flight: no second job.
    $lw->call('openModal', 'pause')->call('submitModal')->assertSet('flashOk', false);
    expect(MgmtJob::where('action', 'agent.pause')->count())->toBe(1);

    uiReport($this->token, $this->device, $job, 'succeeded', ['exit_code' => 0, 'result' => ['paused' => true, 'local_pause' => false]])->assertOk();
    expect(MgmtTelemetryLatest::where('device_id', $this->device->id)->value('mgmt_paused'))->toBeTruthy();
    $state = DeviceManage::pauseState($this->device, $t->fresh());
    expect($state)->paused->toBeTrue()->source->toBe('console')->pending->toBeNull()->local->toBeFalse();

    // Resume is now the offered action and is issued with paused = false.
    $lw->call('openModal', 'pause')->call('submitModal');
    expect(MgmtJob::where('action', 'agent.pause')->latest('id')->first()->params['paused'])->toBeFalse();
});

it('reports a local kill switch as a local pause even after a console resume', function () {
    $t = MgmtTelemetryLatest::create(['device_id' => $this->device->id, 'ts' => time(), 'data' => [], 'received_at' => now()->subMinute(), 'mgmt_paused' => true]);
    $job = app(JobService::class)->create($this->device, 'agent.pause', ['paused' => false], $this->admin);
    uiReport($this->token, $this->device, $job, 'succeeded', ['exit_code' => 0, 'result' => ['paused' => false, 'local_pause' => true]])->assertOk();

    expect(DeviceManage::pauseState($this->device, $t->fresh()))
        ->paused->toBeTrue()->source->toBe('local')->local->toBeTrue();
});

it('never shows a job finishing before it was created (agent clock behind)', function () {
    $job = app(JobService::class)->create($this->device, 'agent.ping', [], $this->admin);
    $created = $job->fresh()->created_at;
    $early = $created->copy()->subSeconds(5)->getTimestamp();

    uiReport($this->token, $this->device, $job, 'succeeded', ['exit_code' => 0, 'started_at' => $early - 1, 'finished_at' => $early])->assertOk();

    $job->refresh();
    expect($job->started_at->gte($created))->toBeTrue()
        ->and($job->finished_at->gte($job->started_at))->toBeTrue()
        ->and($job->finished_at->gte($created))->toBeTrue();
});

it('pluralises the chart subtitle and capitalises the service confirmation', function () {
    expect(trans_choice('mgmt.chart_sub', 1, ['n' => 1]))->toBe('1 sample, every 5 minutes')
        ->and(trans_choice('mgmt.chart_sub', 288, ['n' => 288]))->toBe('288 samples, every 5 minutes')
        ->and(__('mgmt.svc_confirm', ['op' => 'restart', 'name' => 'Spooler']))->toBe('Restart the service Spooler?');
});

it('warns in the log-off and message dialogs when nobody is logged in', function () {
    MgmtTelemetryLatest::create(['device_id' => $this->device->id, 'ts' => time(), 'received_at' => now(), 'data' => ['users' => []]]);
    $lw = Livewire::actingAs($this->admin)->test(DeviceManage::class, ['deviceId' => $this->device->id]);
    $lw->call('openModal', 'user.message')->assertSee(__('mgmt.nobody_logged_in_hint'));
    $lw->call('closeModal')->call('openModal', 'power.restart')->assertDontSee(__('mgmt.nobody_logged_in_hint'));

    MgmtTelemetryLatest::where('device_id', $this->device->id)->update(['data' => json_encode(['users' => [['name' => 'alice', 'session' => 'console', 'since' => null]]])]);
    $lw->call('closeModal')->call('openModal', 'session.logoff')->assertDontSee(__('mgmt.nobody_logged_in_hint'));
});
