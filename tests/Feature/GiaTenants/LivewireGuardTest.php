<?php

// Modified by GIA Consulting: GIA RD multi-tenancy, Livewire component/method allowlist, property tampering, escalation.

use App\Livewire;
use App\Models\AddressBookRule;
use App\Models\Device;
use App\Models\MgmtJob;
use App\Models\User;
use App\Services\Mgmt\Signer;
use App\Services\Tenants\TenantManager;
use Livewire\Livewire as LW;

require_once __DIR__.'/../../GiaTenants/helpers.php';
require_once __DIR__.'/../../Mgmt/helpers.php';

beforeEach(fn () => mgmtUseTestKey());
afterEach(fn () => Signer::useSecretKeyForTesting(null));

// ------------------------------------------------------------- real HTTP --

it('refuses over HTTP a replayed snapshot of a component that is not allowlisted, without leaking settings', function () {
    $w = giaWorld();
    $page = $this->actingAs($w->admin)->get(route('settings'))->assertOk();
    $snap = giaSnapshot((string) $page->getContent(), Livewire\SettingsPage::class);
    expect($snap)->not->toBeNull();

    $r = $this->actingAs($w->caA)->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
    $resp = giaLivewire($snap, [['$refresh']]);
    $resp->assertForbidden();
    giaAssertNoSecrets($resp);
    giaAssertNoSecrets(giaLivewire($snap, [], ['smtp_host' => 'evil.example']));
    expect(\App\Models\Setting::get('smtp_host'))->toBe(GIA_SECRETS['smtp_host']);

    // The admin themselves still can.
    $this->actingAs($w->admin);
    giaLivewire($snap, [['$refresh']])->assertOk();
});

it('refuses over HTTP moving a device to another tenant\'s group and tampering with identity properties', function () {
    $w = giaWorld();
    $this->actingAs($w->caA);
    $devices = giaSnapshot((string) $this->get(route('devices'))->getContent(), Livewire\DeviceList::class);
    expect($devices)->not->toBeNull();

    giaLivewire($devices, [['moveSelectedToGroup']], ['selected' => [(string) $w->dA->id], 'moveGroupId' => $w->dgB->id])->assertForbidden();
    giaLivewire($devices, [['moveSelectedToGroup']], ['selected' => [(string) $w->dA->id], 'moveGroupId' => 0])->assertForbidden();
    expect($w->dA->fresh()->device_group_id)->toBe($w->ta->root_device_group_id);
    giaLivewire($devices, [['moveSelectedToGroup']], ['selected' => [(string) $w->dA->id], 'moveGroupId' => $w->dgA2->id])->assertOk();
    expect($w->dA->fresh()->device_group_id)->toBe($w->dgA2->id);

    giaLivewire($devices, [['deleteDevice', [$w->dB->id]]])->assertNotFound();
    giaLivewire($devices, [['forceDeleteDevice', [$w->dX->id]]])->assertNotFound();
    expect(giaRoot(fn () => Device::withTrashed()->whereIn('id', [$w->dB->id, $w->dX->id])->whereNull('deleted_at')->count()))->toBe(2);
    giaLivewire($devices, [['someUnknownMethod']])->assertForbidden();

    $detail = giaSnapshot((string) $this->get(route('devices.show', $w->dA->id))->getContent(), Livewire\DeviceDetail::class);
    giaLivewire($detail, [['$refresh']], ['deviceId' => $w->dB->id])->assertForbidden();

    $manage = giaSnapshot((string) $this->get(route('devices.show', $w->dA->id))->getContent(), Livewire\Mgmt\DeviceManage::class);
    expect($manage)->not->toBeNull();
    giaLivewire($manage, [['quick', ['status.refresh']]], ['deviceId' => $w->dB->id])->assertStatus(403);
    expect(MgmtJob::where('device_id', $w->dB->id)->count())->toBe(0);
    giaLivewire($manage, [['quick', ['status.refresh']]])->assertOk();
    expect(MgmtJob::where('device_id', $w->dA->id)->count())->toBe(1);
});

it('refuses over HTTP editing a user of another tenant and clamps a new user into the tenant', function () {
    $w = giaWorld();
    $this->actingAs($w->caA);
    $users = giaSnapshot((string) $this->get(route('users'))->getContent(), Livewire\UserList::class);

    giaLivewire($users, [['edit', [$w->uB->id]]])->assertForbidden();
    giaLivewire($users, [['deleteUser', [$w->admin->id]]])->assertForbidden();
    giaLivewire($users, [['save']], ['username' => 'sneaky', 'password' => 'password123', 'is_admin' => true])->assertForbidden();
    giaLivewire($users, [['save']], ['username' => 'sneaky', 'password' => 'password123', 'role_id' => 1])->assertForbidden();
    expect(User::where('username', 'sneaky')->exists())->toBeFalse();

    giaLivewire($users, [['save']], ['username' => 'acme-new', 'password' => 'password123', 'user_group_ids' => [(string) $w->ugB->id]])->assertOk();
    $new = User::where('username', 'acme-new')->firstOrFail();
    expect($new->is_admin)->toBeFalse()->and($new->role_id)->toBeNull()
        ->and($new->userGroupIds())->toBe([$w->ta->root_user_group_id]);
});

// --------------------------------------------------- component allowlist --

it('refuses to mount any component that is not allowlisted', function () {
    $w = giaWorld();
    giaActAs($w->caA);

    foreach ([Livewire\SettingsPage::class, Livewire\RoleList::class, Livewire\StrategyList::class, Livewire\ClientDownloadManager::class,
        Livewire\ApiTokenManager::class, Livewire\BackupManager::class, Livewire\Mgmt\Settings::class, Livewire\Mgmt\Alerts::class,
        Livewire\GiaTenants::class] as $class) {
        LW::test($class)->assertForbidden();
    }
    // Embedded in the (allowed) Users page, but global: renders as nothing.
    expect(LW::test(Livewire\InvitationManager::class)->html())->not->toContain('invit');

    // Every Livewire component in app/ is classified (allowlisted, silent) or refused by default.
    foreach (glob(app_path('Livewire/{,*/}*.php'), GLOB_BRACE) as $file) {
        $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], substr($file, strlen(app_path()) + 1));
        if (! class_exists($class) || ! is_subclass_of($class, \Livewire\Component::class)) {
            continue;
        }
        if (! \App\Services\Tenants\LivewireGuard::classified($class)) {
            LW::test($class)->assertForbidden();
        }
    }
});

it('refuses global-library writes but allows read-only library use', function () {
    $w = giaWorld();
    giaActAs($w->caA);

    foreach (['openUpload', 'savePackage', 'addCatalog'] as $m) {
        LW::test(Livewire\Mgmt\Packages::class)->call($m)->assertForbidden();
    }
    LW::test(Livewire\Mgmt\Packages::class)->call('deletePackage', 1)->assertForbidden();
    LW::test(Livewire\Mgmt\Packages::class)->call('deleteCatalog', 1)->assertForbidden();
    foreach (['create', 'save'] as $m) {
        LW::test(Livewire\Mgmt\Scripts::class)->call($m)->assertForbidden();
    }
    LW::test(Livewire\Mgmt\Scripts::class)->call('delete', 1)->assertForbidden();
    LW::test(Livewire\Mgmt\Jobs::class)->assertOk()->call('openSchedule')->assertForbidden();
    LW::test(Livewire\Mgmt\Jobs::class)->call('saveSchedule')->assertForbidden();
    // Phase 2 made tenant groups writable (see SubGroupTest); foreign and untenanted groups stay out of reach.
    LW::test(Livewire\GroupList::class)->call('deleteGroup', 'devices', $w->dgB->id)->assertNotFound();
    LW::test(Livewire\GroupList::class)->call('deleteGroup', 'devices', $w->dgX->id)->assertNotFound();
    LW::test(Livewire\GroupList::class)->call('edit', 'devices', $w->dgB->id)->assertNotFound();
    expect(\App\Models\DeviceGroup::withoutGlobalScopes()->whereKey([$w->dgB->id, $w->dgX->id])->count())->toBe(2);

    // Package upload over HTTP: file pushes only.
    $this->actingAs($w->caA)->postJson(route('mgmt.uploads.start'), ['purpose' => 'package', 'filename' => 'x.msi', 'size' => 10])->assertForbidden();
    $this->actingAs($w->caA)->postJson(route('mgmt.uploads.start'), ['purpose' => 'file', 'filename' => 'x.txt', 'size' => 10])->assertOk();
});

// ----------------------------------------------------- users: escalation --

it('enforces the user escalation rules', function () {
    $w = giaWorld();
    $caA2 = User::factory()->create(['username' => 'ca-acme-2']);
    TenantManager::appoint($w->admin, $w->ta, $caA2);
    giaActAs($w->caA);

    foreach ([$w->uB, $w->uX, $w->admin, $w->caB, $caA2, $w->caA, $w->plain] as $target) {
        foreach (['edit', 'toggleActive', 'resetTwoFactor', 'forceLogout', 'deleteUser', 'openAssign', 'approveSso'] as $m) {
            LW::test(Livewire\UserList::class)->call($m, $target->id)->assertForbidden();
        }
    }
    expect(giaRoot(fn () => User::whereKey([$w->uB->id, $w->admin->id, $caA2->id, $w->caA->id])->count()))->toBe(4)
        ->and($w->caA->fresh()->is_active)->toBeTrue();

    // Locked fields cannot even be posted.
    LW::test(Livewire\UserList::class)->set('is_admin', true)->assertForbidden();
    LW::test(Livewire\UserList::class)->set('role_id', 1)->assertForbidden();
    LW::test(Livewire\UserList::class)->set('editing', $w->uB->id)->assertForbidden();

    // Edit a member: groups clamped to the tenant, grants to tenant folders only, never emptied out of the tenant.
    LW::test(Livewire\UserList::class)->call('edit', $w->uA->id)
        ->set('user_group_ids', [$w->ugB->id])->set('device_group_ids', [$w->dgB->id, $w->dgA2->id, $w->dgX->id])
        ->call('save')->assertHasNoErrors();
    $uA = $w->uA->fresh();
    expect($uA->userGroupIds())->toBe([$w->ta->root_user_group_id])
        ->and($uA->deviceGroups()->pluck('device_groups.id')->all())->toBe([$w->dgA2->id])
        ->and($uA->is_admin)->toBeFalse();

    // Disable, re-enable, reset 2FA, delete: fine for a member.
    LW::test(Livewire\UserList::class)->call('toggleActive', $w->uA2->id);
    expect($w->uA2->fresh()->is_active)->toBeFalse();
    LW::test(Livewire\UserList::class)->call('resetTwoFactor', $w->uA2->id)->assertOk();
    LW::test(Livewire\UserList::class)->call('deleteUser', $w->uA2->id)->assertOk();
    expect(giaRoot(fn () => User::find($w->uA2->id)))->toBeNull();

    // Assign devices: only tenant devices end up owned.
    LW::test(Livewire\UserList::class)->call('openAssign', $w->uA->id)->set('assignDeviceIds', [$w->dA2->id, $w->dB->id, $w->dX->id])->call('saveAssign');
    giaRoot(fn () => expect($w->dA2->fresh()->user_id)->toBe($w->uA->id)->and($w->dB->fresh()->user_id)->toBe($w->uB->id)->and($w->dX->fresh()->user_id)->toBe($w->plain->id));
});

// --------------------------------------------------- devices: escalation --

it('enforces the device escalation rules', function () {
    $w = giaWorld();
    giaActAs($w->caA);

    LW::test(Livewire\DeviceDetail::class, ['deviceId' => $w->dB->id])->assertNotFound();
    LW::test(Livewire\DeviceDetail::class, ['deviceId' => $w->dX->id])->assertNotFound();
    LW::test(Livewire\DeviceShares::class, ['deviceId' => $w->dB->id])->assertNotFound();
    LW::test(Livewire\Mgmt\DeviceManage::class, ['deviceId' => $w->dB->id])->assertNotFound();
    LW::test(Livewire\Mgmt\DeviceManage::class, ['deviceId' => $w->dX->id])->assertNotFound();
    LW::test(Livewire\DeviceDetail::class, ['deviceId' => $w->dA->id])->assertOk()->set('deviceId', $w->dB->id)->assertForbidden();

    $list = fn () => LW::test(Livewire\DeviceList::class);
    // Create: into another tenant's group refused; no group lands in the tenant root; owner must be in the tenant.
    $list()->call('create')->set('formRustdeskId', '111000099')->set('formGroupId', $w->dgB->id)->call('save')->assertForbidden();
    $list()->call('create')->set('formRustdeskId', '111000099')->set('formUserId', $w->uB->id)->call('save')->assertForbidden();
    $list()->call('create')->set('formRustdeskId', '111000099')->call('save')->assertHasNoErrors();
    expect(Device::where('rustdesk_id', '111000099')->value('device_group_id'))->toBe($w->ta->root_device_group_id);
    // Edit: cannot move out.
    $list()->call('edit', $w->dA->id)->set('formGroupId', $w->dgX->id)->call('save')->assertForbidden();
    $list()->call('edit', $w->dB->id)->assertNotFound();
    expect($w->dA->fresh()->device_group_id)->toBe($w->ta->root_device_group_id);

    // Delete / restore / approve another tenant's device: not found.
    foreach (['deleteDevice', 'forceDeleteDevice', 'restoreDevice', 'approveDevice', 'rejectDevice', 'confirmDelete'] as $m) {
        $list()->call($m, $w->dB->id)->assertNotFound();
    }
    $list()->call('deleteDevice', $w->dA2->id)->assertOk();
    expect($w->dA2->fresh()->trashed())->toBeTrue();
});

it('dispatches management jobs only for tenant devices', function () {
    $w = giaWorld();
    giaActAs($w->caA);

    LW::test(Livewire\Mgmt\DeviceManage::class, ['deviceId' => $w->dA->id])->call('quick', 'status.refresh');
    expect(MgmtJob::where('device_id', $w->dA->id)->count())->toBe(1);

    LW::test(Livewire\Mgmt\FleetActions::class)->call('bulkAction', [$w->dA->id, $w->dA2->id, $w->dB->id, $w->dX->id], 'status.refresh')->call('submit');
    expect(MgmtJob::whereIn('device_id', [$w->dB->id, $w->dX->id])->count())->toBe(0)
        ->and(MgmtJob::where('device_id', $w->dA2->id)->count())->toBe(1);

    // Packages page: deploy to another tenant's group / devices finds nothing.
    $pkg = giaRoot(fn () => \App\Models\MgmtPackage::create(['name' => 'Tool', 'version' => '1', 'platform' => 'windows', 'kind' => 'msi', 'filename' => 't.msi', 'size' => 1, 'sha256' => str_repeat('a', 64), 'storage_path' => '/tmp/t.msi']));
    LW::test(Livewire\Mgmt\Packages::class)->call('openDeploy', $pkg->id)->set('deployTarget', 'devices')->set('deployDevices', [$w->dB->id, $w->dX->id])->call('deploy');
    LW::test(Livewire\Mgmt\Packages::class)->call('openDeploy', $pkg->id)->set('deployTarget', 'group')->set('deployGroup', $w->dgB->id)->call('deploy');
    expect(MgmtJob::whereIn('device_id', [$w->dB->id, $w->dX->id])->count())->toBe(0);
});

// ------------------------------------------------------ address books --

it('keeps address-book sharing inside the tenant', function () {
    $w = giaWorld();
    giaActAs($w->caA);
    $book = giaRoot(fn () => \App\Models\AddressBook::create(['guid' => (string) Str::uuid(), 'name' => 'ca-book', 'owner_user_id' => $w->caA->id, 'is_personal' => false]));

    $mgr = fn () => LW::test(Livewire\AddressBookManager::class)->call('selectBook', $book->id)->call('openAddRule');
    $mgr()->set('ruleSubjectType', 'everyone')->call('addRule')->assertForbidden();
    $mgr()->set('ruleSubjectType', 'user')->set('ruleSubjectId', $w->uB->id)->call('addRule')->assertForbidden();
    $mgr()->set('ruleSubjectType', 'group')->set('ruleSubjectId', $w->ugB->id)->call('addRule')->assertForbidden();
    expect(AddressBookRule::where('address_book_id', $book->id)->count())->toBe(0);
    $mgr()->set('ruleSubjectType', 'user')->set('ruleSubjectId', $w->uA->id)->call('addRule')->assertOk();
    expect(AddressBookRule::where('address_book_id', $book->id)->count())->toBe(1);

    LW::test(Livewire\AddressBookManager::class)->call('selectBook', $w->abB->id)->assertDontSee('bravo-entry');
});

// --------------------------------------------------------------- logs --

it('shows only tenant rows in every log list and export', function () {
    $w = giaWorld();
    giaActAs($w->caA);

    $cases = [
        [Livewire\ConnectionLog::class, 'conn-from-acme-peer', ['conn-from-bravo-peer', 'conn-from-global-peer']],
        [Livewire\FileTransferLog::class, 'ft-from-acme-peer', ['ft-from-bravo-peer', 'ft-from-global-peer']],
        [Livewire\AlarmLogList::class, '111000001', ['222000001', '333000001']],
        [Livewire\LoginLogList::class, 'acme-alice', ['bravo-bob', 'root-admin', 'global-xavier', 'ca-bravo']],
        [Livewire\ConsoleAuditList::class, 'audit-by-acme-alice', ['audit-by-bravo-bob', 'audit-by-root-admin', 'audit-by-ca-bravo', 'audit-by-global-xavier']],
    ];
    foreach ($cases as [$class, $mine, $foreign]) {
        $c = LW::test($class)->assertSee($mine);
        foreach ($foreign as $f) {
            $c->assertDontSee($f);
        }
        $export = $c->call('export');
        $csv = (string) ($export->effects['download']['content'] ?? '');
        if ($csv !== '') {
            $csv = base64_decode($csv);
            expect($csv)->toContain(explode('-', $mine)[0] === 'audit' ? 'acme-alice' : (str_contains($mine, 'peer') ? 'acme' : $mine));
            foreach ($foreign as $f) {
                expect($csv)->not->toContain($f);
            }
        }
    }
});

it('still raises the super-admins\' admin-action alerts for a client admin\'s actions', function () {
    $w = giaWorld();
    \Illuminate\Support\Facades\Mail::fake();
    $rule = \App\Models\MgmtAlertRule::create(['name' => 'Admin actions', 'type' => 'admin_action', 'scope' => 'global', 'enabled' => true, 'recipients' => 'ops@example.com']);
    giaActAs($w->caA);

    LW::test(Livewire\Mgmt\DeviceManage::class, ['deviceId' => $w->dA->id])->call('openModal', 'power.restart')->call('submitModal');

    $jobs = giaRoot(fn () => MgmtJob::where('device_id', $w->dA->id)->where('action', 'power.restart')->count());
    $events = giaRoot(fn () => \App\Models\MgmtAlertEvent::where('rule_id', $rule->id)->where('device_id', $w->dA->id)->count());
    expect($jobs)->toBe(1)->and($events)->toBe(1);
});
