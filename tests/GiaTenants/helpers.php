<?php

// Modified by GIA Consulting: shared fixture for the GIA RD multi-tenancy isolation tests.

use App\Models\AddressBook;
use App\Models\AddressBookEntry;
use App\Models\AlarmLog;
use App\Models\AuditConnection;
use App\Models\AuditFileTransfer;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\GiaTenant;
use App\Models\LoginLog;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Mgmt\Access;
use App\Services\Tenants\TenantContext;
use App\Services\Tenants\TenantManager;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Secret values seeded into settings; no client-admin response may ever contain one. */
const GIA_SECRETS = [
    'smtp_password' => 'S3cret-SMTP-pw-7f1c',
    'smtp_username' => 'smtp-user-6b2e@secret.example',
    'smtp_host' => 'smtp-host-91aa.secret.example',
    'oidc_client_secret' => 'oidc-secret-44d0e',
    'backup_ftp_password' => 'ftp-secret-0c9a',
    'apprise_urls' => 'mailto://apprise-secret-5e7d',
];

/**
 * Two tenants A and B, each with a client admin, two members, devices and
 * an extra device group; plus untenanted devices/users, a super-admin, an
 * ordinary user, logs and address books for all of them, and secrets.
 *
 * @return object{admin: User, plain: User, ta: GiaTenant, tb: GiaTenant, caA: User, caB: User, uA: User, uA2: User, uB: User, uX: User,
 *                dA: Device, dA2: Device, dB: Device, dX: Device, dgA2: DeviceGroup, dgB: DeviceGroup, ugB: UserGroup, abA: AddressBook, abB: AddressBook}
 */
function giaWorld(): object
{
    $w = new stdClass;
    $w->admin = User::factory()->admin()->create(['username' => 'root-admin']);
    $w->plain = User::factory()->create(['username' => 'plain-user']);

    $w->ta = TenantManager::create($w->admin, 'Acme Pty', 'acme');
    $w->tb = TenantManager::create($w->admin, 'Bravo Ltd', 'bravo');

    $w->caA = TenantManager::appointNew($w->admin, $w->ta, ['username' => 'ca-acme', 'password' => 'password-acme-1']);
    $w->caB = TenantManager::appointNew($w->admin, $w->tb, ['username' => 'ca-bravo', 'password' => 'password-bravo-1']);

    $w->uA = User::factory()->create(['username' => 'acme-alice']);
    $w->uA->groups()->attach($w->ta->root_user_group_id);
    $w->uA2 = User::factory()->create(['username' => 'acme-andy']);
    $w->uA2->groups()->attach($w->ta->root_user_group_id);
    $w->uB = User::factory()->create(['username' => 'bravo-bob']);
    $w->uB->groups()->attach($w->tb->root_user_group_id);
    $w->uX = User::factory()->create(['username' => 'global-xavier']);

    // A second device group per tenant (ownership row only; phase 2 will create these from the UI).
    $w->dgA2 = DeviceGroup::create(['name' => 'Acme site 2']);
    DB::table('gia_tenant_device_groups')->insert(['device_group_id' => $w->dgA2->id, 'tenant_id' => $w->ta->id, 'created_at' => now(), 'updated_at' => now()]);
    $w->dgB = DeviceGroup::find($w->tb->root_device_group_id);
    $w->ugB = UserGroup::find($w->tb->root_user_group_id);
    $w->dgX = DeviceGroup::create(['name' => 'Global folder']);

    $dev = function (string $rid, ?int $group, string $host, ?int $owner = null) {
        return Device::create([
            'rustdesk_id' => $rid, 'uuid' => base64_encode('uuid-'.$rid), 'hostname' => $host, 'os' => 'windows / Windows 11 Pro',
            'status' => Device::STATUS_ACTIVE, 'last_online_at' => now(), 'device_group_id' => $group, 'user_id' => $owner,
        ]);
    };
    $w->dA = $dev('111000001', $w->ta->root_device_group_id, 'ACME-PC-1', $w->uA->id);
    $w->dA2 = $dev('111000002', $w->dgA2->id, 'ACME-PC-2');
    $w->dB = $dev('222000001', $w->tb->root_device_group_id, 'BRAVO-PC-1', $w->uB->id);
    $w->dX = $dev('333000001', null, 'GLOBAL-PC-1', $w->plain->id);
    $w->dX2 = $dev('333000002', $w->dgX->id, 'GLOBAL-PC-2');

    foreach ([[$w->dA, 'acme-peer'], [$w->dB, 'bravo-peer'], [$w->dX, 'global-peer']] as [$d, $tag]) {
        AuditConnection::create(['action' => 'new', 'conn_id' => random_int(1, 1_000_000), 'rustdesk_id' => $d->rustdesk_id,
            'from_peer' => '999'.random_int(100000, 999999), 'from_name' => 'conn-from-'.$tag, 'ip' => '10.0.0.1', 'conn_type' => 0]);
        AuditFileTransfer::create(['rustdesk_id' => $d->rustdesk_id, 'from_peer' => '1', 'from_name' => 'ft-from-'.$tag, 'path' => '/tmp/ft-'.$tag, 'info' => '{}', 'is_file' => true, 'direction' => 0, 'file_count' => 1]);
        AlarmLog::create(['rustdesk_id' => $d->rustdesk_id, 'typ' => 1, 'info' => 'alarm-'.$tag]);
    }
    foreach ([$w->uA, $w->uB, $w->uX, $w->admin, $w->caA, $w->caB] as $u) {
        LoginLog::create(['user_id' => $u->id, 'username' => $u->username, 'client' => 'console', 'ip' => '10.1.1.1', 'successful' => true]);
        ConsoleAudit::create(['user_id' => $u->id, 'username' => $u->username, 'action' => 'user.update', 'summary' => 'audit-by-'.$u->username]);
    }

    $w->abA = AddressBook::create(['guid' => (string) Str::uuid(), 'name' => 'acme-shared-book', 'owner_user_id' => $w->uA->id, 'is_personal' => false]);
    $w->abB = AddressBook::create(['guid' => (string) Str::uuid(), 'name' => 'bravo-shared-book', 'owner_user_id' => $w->uB->id, 'is_personal' => false]);
    AddressBookEntry::create(['address_book_id' => $w->abB->id, 'rustdesk_id' => $w->dB->rustdesk_id, 'alias' => 'bravo-entry']);

    foreach (GIA_SECRETS as $k => $v) {
        Setting::put($k, $k === 'smtp_password' || $k === 'backup_ftp_password' || $k === 'oidc_client_secret' ? Crypt::encryptString($v) : $v);
    }

    Access::flush();
    TenantContext::get()->deactivate();

    return $w;
}

/** For Livewire::test(): simulate what GiaTenantGate does for a client-admin request. */
function giaActAs(User $user): void
{
    test()->actingAs($user);
    $ctx = TenantContext::get();
    $ctx->deactivate();
    \App\Services\Mgmt\Access::flush();
    $ctx->activateFor($user); // client admin, or (phase 3) tenant-role holder
}

/**
 * Phase 3: as tenant A's client admin, create a role and assign it to $holder
 * (optionally scoped). Leaves no context active.
 *
 * @param  array<string,string>  $console
 * @param  array<string,string>  $mgmt
 */
function giaRoleFor(object $w, User $holder, string $name, array $console, array $mgmt = [], ?int $scope = null): int
{
    giaActAs($w->caA);
    $id = \App\Services\Tenants\TenantRoles::save(null, $name, null, $console, $mgmt);
    \App\Services\Tenants\TenantRoles::assign((int) $holder->id, $id, $scope);
    TenantContext::get()->deactivate();
    \App\Services\Mgmt\Access::flush();

    return $id;
}

/** The component snapshot returned by a /livewire/update round-trip. */
function giaNext(TestResponse $response): array
{
    return json_decode((string) $response->json('components.0.snapshot'), true);
}

/** Run test bookkeeping/assertions outside any client-admin context. */
function giaRoot(callable $fn): mixed
{
    return TenantContext::get()->withoutTenant($fn);
}

/** Assert no seeded secret (plain or as stored) appears in a response body. */
function giaAssertNoSecrets(TestResponse|string $response): void
{
    $body = is_string($response) ? $response : (string) $response->getContent();
    foreach (GIA_SECRETS as $key => $secret) {
        expect(str_contains($body, $secret))->toBeFalse("secret {$key} leaked");
        $stored = (string) Setting::get($key);
        if ($stored !== '' && $stored !== $secret) {
            expect(str_contains($body, $stored))->toBeFalse("stored {$key} leaked");
        }
    }
}

/**
 * The first Livewire snapshot for a component class in an HTML page, or null.
 *
 * @return array<string,mixed>|null
 */
function giaSnapshot(string $html, string $class): ?array
{
    preg_match_all('/wire:snapshot="([^"]+)"/', $html, $m);
    foreach ($m[1] as $raw) {
        $snap = json_decode(html_entity_decode($raw, ENT_QUOTES), true);
        $name = (string) ($snap['memo']['name'] ?? '');
        if ($name === $class || (class_exists($class) && rescue(fn () => app('livewire')->new($name)::class, null, false) === $class)) {
            return $snap;
        }
    }

    return null;
}

/** A real /livewire/update round-trip (all HTTP middleware runs, incl. GiaTenantGate). */
function giaLivewire(array $snapshot, array $calls = [], array $updates = []): TestResponse
{
    return test()->postJson(route('default-livewire.update'), [
        'components' => [[
            'snapshot' => json_encode($snapshot),
            'updates' => (object) $updates,
            'calls' => array_map(fn ($c) => ['method' => $c[0], 'params' => $c[1] ?? [], 'metadata' => (object) []], $calls),
        ]],
    ], ['X-Livewire' => 'true']);
}
