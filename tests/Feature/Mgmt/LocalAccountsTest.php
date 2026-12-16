<?php

// Modified by GIA Consulting: local OS accounts — auth, redaction, payload, parser, last admin.

use App\Livewire\Mgmt\DeviceManage;
use App\Livewire\Mgmt\LocalAccounts;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\MgmtJob;
use App\Models\MgmtLocalAccountOp;
use App\Models\MgmtLocalAccountSnapshot;
use App\Models\User;
use App\Services\Mgmt\InvalidParams;
use App\Services\Mgmt\JobService;
use App\Services\Mgmt\LocalAccounts\ListingParser;
use App\Services\Mgmt\LocalAccounts\LocalAccountService;
use App\Services\Mgmt\LocalAccounts\LocalAccountVault;
use App\Services\Mgmt\Signer;
use App\Services\Tenants\TenantRoles;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../../Mgmt/helpers.php';
require_once __DIR__.'/../../GiaTenants/helpers.php';

beforeEach(function () {
    $this->pub = mgmtUseTestKey();
    Cache::flush();
});
afterEach(fn () => Signer::useSecretKeyForTesting(null));

function laAccounts(array $rows = []): array
{
    return $rows ?: [[
        'name' => 'Alice', 'full_name' => 'Alice Admin', 'enabled' => true, 'is_admin' => true,
        'password_required' => true, 'password_last_set' => '2026-01-02T03:04:05+00:00',
        'password_expires' => null, 'password_never_expires' => true, 'last_logon' => '2026-06-01T00:00:00+00:00',
        'locked_out' => false, 'source' => 'Local',
    ], [
        'name' => 'Bob', 'full_name' => 'Bob Admin', 'enabled' => true, 'is_admin' => true,
        'password_required' => true, 'password_last_set' => null, 'password_expires' => null,
        'password_never_expires' => false, 'last_logon' => null, 'locked_out' => false, 'source' => 'Local',
    ], [
        'name' => 'msuser', 'full_name' => 'MS User', 'enabled' => true, 'is_admin' => false,
        'password_required' => true, 'password_last_set' => null, 'password_expires' => null,
        'password_never_expires' => false, 'last_logon' => null, 'locked_out' => false, 'source' => 'MicrosoftAccount',
    ]];
}

function laSeed(Device $device, ?array $rows = null): void
{
    MgmtLocalAccountSnapshot::updateOrCreate(['device_id' => $device->id], [
        'accounts' => $rows ?? laAccounts(),
        'fetched_at' => now(),
        'error' => null,
    ]);
}

function laSecret(): string
{
    return 'PwSentinel-XYZZY-'.bin2hex(random_bytes(4));
}

/** The literal secret, its base64, and the decoded job script must be absent. */
function laAssertSecretAbsent(string $secret): void
{
    expect($secret)->not->toBe('');
    $needles = array_values(array_unique([$secret, base64_encode($secret), rawurlencode($secret)]));
    $tables = collect(DB::select('SHOW TABLES'))->map(fn ($row) => array_values((array) $row)[0]);
    foreach ($tables as $table) {
        foreach (DB::table($table)->get() as $row) {
            foreach ((array) $row as $col => $value) {
                if ($value === null) {
                    continue;
                }
                $text = is_scalar($value) ? (string) $value : (string) json_encode($value);
                foreach ($needles as $needle) {
                    expect(str_contains($text, $needle))->toBeFalse("{$table}.{$col} contains the secret");
                }
            }
        }
    }
    foreach (MgmtJob::all() as $job) {
        $blob = (string) $job->payload.(string) json_encode($job->params).(string) $job->output.(string) json_encode($job->result).(string) $job->reason.(string) $job->sig;
        $raw = base64_decode((string) $job->payload, true);
        if (is_string($raw)) {
            $blob .= $raw;
            $decoded = json_decode($raw, true);
            $script = is_array($decoded) ? base64_decode((string) ($decoded['params']['content_b64'] ?? ''), true) : false;
            if (is_string($script)) {
                $blob .= $script;
            }
        }
        $stored = base64_decode((string) ($job->params['content_b64'] ?? ''), true);
        if (is_string($stored)) {
            $blob .= $stored;
        }
        foreach ($needles as $needle) {
            expect(str_contains($blob, $needle))->toBeFalse('decoded job '.$job->ulid.' contains the secret');
        }
    }
    $logged = '';
    foreach (glob(storage_path('logs/*.log')) ?: [] as $file) {
        $logged .= (string) file_get_contents($file);
    }
    foreach (DB::getQueryLog() as $query) {
        $logged .= $query['query'].json_encode($query['bindings']);
    }
    foreach ($needles as $needle) {
        expect(str_contains($logged, $needle))->toBeFalse('a log or query contains the secret');
    }
}

it('parses a Windows listing, including a single object and surrounding noise', function () {
    $json = json_encode(laAccounts());
    $rows = ListingParser::parse("noise\nGIA_LA_LIST_BEGIN\n{$json}\nGIA_LA_LIST_END\nOK");
    expect($rows)->toHaveCount(3)
        ->and($rows[0]['name'])->toBe('Alice')
        ->and($rows[0]['is_admin'])->toBeTrue()
        ->and($rows[0]['password_never_expires'])->toBeTrue()
        ->and($rows[0]['password_last_set'])->toBe('2026-01-02T03:04:05+00:00')
        ->and($rows[0]['source'])->toBe('Local')
        ->and($rows[2]['source'])->toBe('MicrosoftAccount')
        ->and($rows[1]['password_never_expires'])->toBeFalse();

    $one = ListingParser::parse(json_encode(laAccounts()[0]));
    expect($one)->toHaveCount(1)->and($one[0]['name'])->toBe('Alice');
    expect(ListingParser::parse(''))->toBe([])
        ->and(ListingParser::source('Azure AD'))->toBe('AzureAD')
        ->and(ListingParser::source('nope'))->toBe('Unknown');
});

it('refuses client admins, tenant-role users and ordinary users on the route, Livewire and the panel', function () {
    $w = giaWorld();
    giaRoleFor($w, $w->uA, 'Desk tech', ['device' => 'rw'], ['manage' => 'admin', 'scripts' => 'admin', 'software' => 'admin']);
    $holder = $w->uA->fresh();
    expect(TenantRoles::class)->toBe(TenantRoles::class);

    foreach ([$w->caA, $holder, $w->plain] as $user) {
        $this->actingAs($user)->postJson(route('mgmt.local-accounts.refresh', $w->dA))->assertForbidden();
        $this->actingAs($user)->postJson(route('mgmt.local-accounts.action', $w->dA), [
            'action' => 'reset_password', 'account' => 'Alice', 'password' => 'nope', 'password_confirmation' => 'nope',
        ])->assertForbidden();
    }

    giaActAs($w->caA);
    Livewire::test(LocalAccounts::class, ['deviceId' => $w->dA->id])->assertForbidden();
    Livewire::test(DeviceManage::class, ['deviceId' => $w->dA->id])->call('setPanel', 'accounts')->assertForbidden();

    giaActAs($holder);
    Livewire::test(LocalAccounts::class, ['deviceId' => $w->dA->id])->assertForbidden();
    Livewire::test(DeviceManage::class, ['deviceId' => $w->dA->id])->call('setPanel', 'accounts')->assertForbidden();

    $web = app('router')->getMiddlewareGroups()['web'];
    expect($web)->toContain(PreventRequestForgery::class)
        ->and(collect(app('router')->getRoutes()->getRoutes())->first(fn ($r) => $r->getName() === 'mgmt.local-accounts.action')->gatherMiddleware())->toContain('web');
});

it('blocks disabling the last enabled administrator and password changes for a Microsoft account', function () {
    $admin = User::factory()->admin()->create();
    $device = mgmtDevice();
    $svc = app(LocalAccountService::class);
    $this->actingAs($admin);

    laSeed($device, [laAccounts()[0]]);
    expect(fn () => $svc->act($admin, $device, 'disable', 'Alice'))
        ->toThrow(InvalidParams::class, __('mgmt.la_last_admin'));
    expect(MgmtJob::count())->toBe(0);

    laSeed($device);
    $svc->act($admin, $device, 'disable', 'Bob');
    expect(MgmtLocalAccountOp::where('kind', 'disable')->where('account_name', 'Bob')->exists())->toBeTrue();

    expect(fn () => $svc->act($admin, $device, 'reset_password', 'msuser', [
        'password' => 'whatever-1', 'password_confirmation' => 'whatever-1',
    ]))->toThrow(InvalidParams::class, __('mgmt.la_microsoft_online'));
    expect(MgmtLocalAccountOp::where('kind', 'reset_password')->exists())->toBeFalse();

    $linux = mgmtDevice(['os' => 'linux / Ubuntu']);
    expect(fn () => $svc->refresh($admin, $linux))->toThrow(InvalidParams::class, __('mgmt.la_windows_only'));
});

it('builds a verifiable delivery envelope without storing the secret, and keeps that signature stable while the job is in flight', function () {
    DB::flushQueryLog();
    DB::enableQueryLog();
    $logged = '';
    Log::listen(function ($message) use (&$logged) {
        $logged .= $message->message.json_encode($message->context);
    });

    $admin = User::factory()->admin()->create();
    $device = mgmtDevice();
    $this->actingAs($admin);
    laSeed($device);
    $secret = laSecret();
    $svc = app(LocalAccountService::class);
    $jobs = app(JobService::class);

    expect(fn () => $svc->act($admin, $device, 'reset_password', 'Alice', [
        'password' => $secret, 'password_confirmation' => 'different-value',
    ]))->toThrow(InvalidParams::class);
    expect(MgmtLocalAccountOp::count())->toBe(0);

    $job = $svc->act($admin, $device, 'reset_password', 'Alice', [
        'password' => $secret, 'password_confirmation' => $secret, 'must_change' => true,
    ]);

    $storedScript = base64_decode($job->params['content_b64'], true);
    expect($storedScript)->toContain('GIA_LA_SLOT_')
        ->and($storedScript)->toContain('Set-LocalUser -Name $name -Password $sec')
        ->and($storedScript)->toContain('Remove-Item -LiteralPath $tmp')
        ->and($storedScript)->not->toContain('net user')
        ->and($storedScript)->not->toContain($secret);

    $first = $jobs->deliverFor($device, $device->uuid);
    expect($first)->toHaveCount(1);
    $script = base64_decode(mgmtDecode($first[0])['params']['content_b64'], true);
    expect($script)->toContain(base64_encode($secret))
        ->and($script)->toContain('Remove-Item Env:\GIA_LA_SECRET')
        ->and($script)->not->toContain($secret)
        ->and(sodium_crypto_sign_verify_detached(base64_decode($first[0]['sig']), base64_decode($first[0]['payload']), $this->pub))->toBeTrue();

    $again = $jobs->deliverFor($device->fresh(), $device->uuid);
    expect($again[0]['sig'])->toBe($first[0]['sig'])->and($again[0]['payload'])->toBe($first[0]['payload']);

    app(LocalAccountVault::class)->sweep();
    expect(MgmtLocalAccountOp::where('job_id', $job->id)->first()->ciphertext)->not->toBeNull();
    $still = $jobs->deliverFor($device->fresh(), $device->uuid);
    expect($still[0]['sig'])->toBe($first[0]['sig'])
        ->and(sodium_crypto_sign_verify_detached(base64_decode($still[0]['sig']), base64_decode($still[0]['payload']), $this->pub))->toBeTrue();

    $device->update(['uuid' => base64_encode('rotated-uuid')]);
    $resigned = $jobs->deliverFor($device->fresh(), $device->fresh()->uuid);
    $resignedPayload = mgmtDecode($resigned[0]);
    expect($resignedPayload['device_uuid'])->toBe($device->fresh()->uuid)
        ->and(sodium_crypto_sign_verify_detached(base64_decode($resigned[0]['sig']), base64_decode($resigned[0]['payload']), $this->pub))->toBeTrue();
    $kept = base64_decode($job->fresh()->params['content_b64'], true);
    expect($kept)->toContain('GIA_LA_SLOT_')->and($kept)->not->toContain(base64_encode($secret));
    expect(str_contains($logged, $secret))->toBeFalse();
    laAssertSecretAbsent($secret);
});

it('redacts the secret after success, failure, timeout, cancel and a stuck-job sweep', function () {
    DB::flushQueryLog();
    DB::enableQueryLog();
    $logged = '';
    Log::listen(function ($message) use (&$logged) {
        $logged .= $message->message.json_encode($message->context);
    });

    $admin = User::factory()->admin()->create();
    $device = mgmtDevice();
    $this->actingAs($admin);
    laSeed($device);
    $svc = app(LocalAccountService::class);
    $jobs = app(JobService::class);

    $run = function (string $state, array $report) use ($svc, $jobs, $admin, $device) {
        $secret = laSecret();
        $job = $svc->act($admin, $device, 'reset_password', 'Alice', [
            'password' => $secret, 'password_confirmation' => $secret,
        ]);
        $jobs->deliverFor($device->fresh(), $device->fresh()->uuid);
        $jobs->applyReport($job->fresh(), ['state' => $state, 'output' => "see {$secret} ".base64_encode($secret), 'reason' => "because {$secret}", 'result' => ['echo' => $secret]] + $report);
        $fresh = $job->fresh();
        expect($fresh->output ?? '')->not->toContain($secret)
            ->and($fresh->reason ?? '')->not->toContain($secret)
            ->and(json_encode($fresh->result))->not->toContain($secret)
            ->and(MgmtLocalAccountOp::where('job_id', $job->id)->first()->ciphertext)->toBeNull()
            ->and(MgmtLocalAccountOp::where('job_id', $job->id)->first()->wiped_at)->not->toBeNull();
        laAssertSecretAbsent($secret);

        return $secret;
    };

    $run('succeeded', ['exit_code' => 0]);
    expect(ConsoleAudit::where('action', 'mgmt.local_account')->where('summary', 'like', '%succeeded%')->exists())->toBeTrue();
    expect(MgmtLocalAccountOp::where('kind', 'list')->exists())->toBeTrue();

    $run('failed', ['exit_code' => 1]);

    $secret = laSecret();
    $timed = $svc->act($admin, $device, 'reset_password', 'Alice', [
        'password' => $secret, 'password_confirmation' => $secret,
    ]);
    $jobs->deliverFor($device->fresh(), $device->fresh()->uuid);
    MgmtJob::whereKey($timed->id)->update(['expires_at' => now()->subMinutes(10), 'output' => "stuck {$secret}"]);
    DB::flushQueryLog();
    $jobs->expireFor($device->id);
    expect($timed->fresh()->state)->toBe('timed_out')
        ->and(MgmtLocalAccountOp::where('job_id', $timed->id)->first()->ciphertext)->toBeNull()
        ->and($timed->fresh()->output)->not->toContain($secret);
    laAssertSecretAbsent($secret);

    $secret = laSecret();
    $cancelled = $svc->act($admin, $device, 'reset_password', 'Alice', [
        'password' => $secret, 'password_confirmation' => $secret,
    ]);
    expect($jobs->cancel($cancelled->fresh()))->toBeTrue()
        ->and(MgmtLocalAccountOp::where('job_id', $cancelled->id)->first()->ciphertext)->toBeNull();
    laAssertSecretAbsent($secret);

    $secret = laSecret();
    $stuck = $svc->act($admin, $device, 'reset_password', 'Alice', [
        'password' => $secret, 'password_confirmation' => $secret,
    ]);
    MgmtJob::whereKey($stuck->id)->update(['state' => 'succeeded', 'finished_at' => now()]);
    $this->artisan('mgmt:redact-account-secrets')->assertSuccessful();
    expect(MgmtLocalAccountOp::where('job_id', $stuck->id)->first()->ciphertext)->toBeNull();
    laAssertSecretAbsent($secret);
    expect(str_contains($logged, 'PwSentinel'))->toBeFalse();
});

it('clears the password from the Livewire snapshot after submit and audits the request', function () {
    $admin = User::factory()->admin()->create();
    $device = mgmtDevice();
    laSeed($device);
    $secret = laSecret();

    Livewire::actingAs($admin)->test(LocalAccounts::class, ['deviceId' => $device->id])
        ->call('refreshAccounts')
        ->assertSet('password', '')
        ->call('open', 'reset_password', 'Alice')
        ->set('password', $secret)
        ->set('passwordConfirm', $secret)
        ->call('submit')
        ->assertSet('password', '')
        ->assertSet('passwordConfirm', '')
        ->assertSet('dialog', null)
        ->assertDontSee($secret);

    expect(ConsoleAudit::where('action', 'mgmt.local_account')->where('user_id', $admin->id)->exists())->toBeTrue();
    laAssertSecretAbsent($secret);

    $this->actingAs($admin)->postJson(route('mgmt.local-accounts.action', $device), [
        'action' => 'reset_password', 'account' => 'Alice',
        'password' => $secret, 'password_confirmation' => $secret,
    ])->assertOk()->assertJsonStructure(['job'])->assertDontSee($secret);
    laAssertSecretAbsent($secret);
});

it('rate limits local account actions per user', function () {
    config(['mgmt.local_accounts.per_user_per_minute' => 2]);
    $admin = User::factory()->admin()->create();
    $device = mgmtDevice();
    $this->actingAs($admin);
    laSeed($device);
    $svc = app(LocalAccountService::class);
    $svc->refresh($admin, $device);
    $svc->refresh($admin, $device);
    expect(fn () => $svc->refresh($admin, $device))->toThrow(HttpException::class);
});
