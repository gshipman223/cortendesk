<?php

// Modified by GIA Consulting: GIA RD multi-tenancy phase 3, tenant custom roles: privilege caps, tampering, cross-tenant use, scoped mgmt.

use App\Http\Middleware\GiaTenantGate;
use App\Livewire;
use App\Models\ApiToken;
use App\Models\MgmtJob;
use App\Models\User;
use App\Services\Mgmt\Access;
use App\Services\Mgmt\Signer;
use App\Services\Tenants\TenantContext;
use App\Services\Tenants\TenantGroups;
use App\Services\Tenants\TenantManager;
use App\Services\Tenants\TenantRoles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire as LW;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../../GiaTenants/helpers.php';
require_once __DIR__.'/../../Mgmt/helpers.php';

beforeEach(fn () => mgmtUseTestKey());
afterEach(fn () => Signer::useSecretKeyForTesting(null));

const GIA_ALL_RW = ['device' => 'rw', 'user' => 'rw', 'group' => 'rw', 'address_book' => 'rw', 'audit' => 'rw'];

function giaHttp(int $status, callable $fn): void
{
    try {
        $fn();
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe($status, $e->getMessage());

        return;
    }
    test()->fail("expected HTTP {$status}");
}

/** Fresh request state for a user (what GiaTenantGate does at the start of each request). */
function giaFresh(User $u): User
{
    TenantContext::get()->deactivate();
    Access::flush();

    return $u->fresh();
}

it('refuses at save time any role with more rights than the client admin, and stores roles per tenant', function () {
    $w = giaWorld();
    giaActAs($w->caA);

    foreach ([['setting' => 'r'], ['token' => 'rw'], ['strategy' => 'r'], ['is_admin' => 'rw'], ['roles' => 'rw'], ['device' => 'admin']] as $excess) {
        expect(fn () => TenantRoles::save(null, 'evil', null, $excess, []))->toThrow(InvalidArgumentException::class, __('gia_tenants.err_role_excess'));
    }
    foreach ([['manage' => 'superadmin'], ['settings' => 'admin']] as $excess) {
        expect(fn () => TenantRoles::save(null, 'evil', null, [], $excess))->toThrow(InvalidArgumentException::class);
    }
    expect(giaRoot(fn () => DB::table('gia_tenant_roles')->count()))->toBe(0);

    $id = TenantRoles::save(null, 'Site tech', 'on-site', ['device' => 'rw', 'audit' => 'r'], ['manage' => 'operator', 'scripts' => 'admin']);
    $row = giaRoot(fn () => DB::table('gia_tenant_roles')->find($id));
    expect((int) $row->tenant_id)->toBe($w->ta->id)
        ->and(json_decode($row->console_levels, true))->toMatchArray(['device' => 'rw', 'audit' => 'r', 'setting' => 'none', 'token' => 'none', 'strategy' => 'none', 'user' => 'none'])
        ->and(json_decode($row->mgmt_levels, true))->toBe(['manage' => 'operator', 'scripts' => 'admin', 'software' => 'none']);

    // Names are unique per tenant, not across tenants.
    expect(fn () => TenantRoles::save(null, 'Site tech', null, [], []))->toThrow(InvalidArgumentException::class, __('gia_tenants.err_role_dupe'));
    giaActAs($w->caB);
    TenantRoles::save(null, 'Site tech', null, ['device' => 'r'], []);
    expect(TenantRoles::list()->pluck('name')->all())->toBe(['Site tech'])->and(TenantRoles::list()->first()->id)->not->toBe($id);

    // The role screen over Livewire: an excess posted into the form is refused, nothing stored.
    giaActAs($w->caA);
    LW::test(Livewire\GiaTenantRoles::class)->call('startCreate')->set('name', 'Sneaky')->set('console.setting', 'rw')->call('saveRole')
        ->assertSet('error', __('gia_tenants.err_role_excess'));
    expect(giaRoot(fn () => DB::table('gia_tenant_roles')->where('name', 'Sneaky')->exists()))->toBeFalse();

    // Direct writes to the role tables from a tenant session are refused by the guard.
    giaHttp(403, fn () => DB::table('gia_tenant_roles')->insert(['tenant_id' => $w->ta->id, 'name' => 'raw', 'console_levels' => '{}', 'mgmt_levels' => '{}']));
    giaHttp(403, fn () => DB::table('gia_tenant_roles')->where('id', $id)->update(['console_levels' => '{"setting":"rw"}']));
    giaHttp(403, fn () => DB::table('roles')->insert(['name' => 'evil', 'permissions' => '{}']));
});

it('clamps a tampered stored role at evaluation time', function () {
    $w = giaWorld();
    $id = giaRoleFor($w, $w->uA, 'Tech', ['device' => 'r']);
    giaRoot(fn () => DB::table('gia_tenant_roles')->where('id', $id)->update([
        'console_levels' => json_encode(['setting' => 'rw', 'token' => 'rw', 'strategy' => 'rw', 'device' => 'rw', 'user' => 'rw', 'group' => 'rw', 'audit' => 'rw', 'address_book' => 'rw', 'roles' => 'rw', 'is_admin' => 'rw', 'mgmt' => 'rw']),
        'mgmt_levels' => json_encode(['manage' => 'superadmin', 'scripts' => 'admin', 'software' => 'operator', 'settings' => 'admin']),
    ]));
    $uA = giaFresh($w->uA);

    expect($uA->consoleAllows('setting'))->toBeFalse()
        ->and($uA->consoleAllows('token'))->toBeFalse()
        ->and($uA->consoleAllows('strategy'))->toBeFalse()
        ->and($uA->consoleLevel('setting'))->toBe('none')
        ->and($uA->consoleAllows('device', 'rw'))->toBeTrue() // within the client admin's own rights: kept
        ->and(Access::level($uA, 'manage'))->toBe('none')      // not a level at all: none
        ->and(Access::level($uA, 'scripts'))->toBe('admin')
        ->and(Access::level($uA, 'software'))->toBe('operator');

    // ...and whatever is stored, nothing outside the tenant or admin-only is reachable.
    $this->actingAs($uA);
    foreach (['settings', 'roles', 'strategies', 'client-downloads', 'diagnostics', 'mgmt.settings', 'mgmt.alerts', 'gia.tenants', 'gia.tenant-roles'] as $name) {
        $r = $this->get(route($name));
        expect($r->getStatusCode())->toBe(403, "{$name} gave {$r->getStatusCode()}");
        giaAssertNoSecrets($r);
    }
    // A broken or foreign role row fails closed (nothing at all), never back to upstream rights.
    giaRoot(fn () => DB::table('gia_tenant_role_users')->where('user_id', $w->uA->id)->update(['tenant_id' => $w->tb->id]));
    $uA = giaFresh($w->uA);
    expect($uA->consoleAllows('device'))->toBeFalse()->and($uA->accessibleDeviceGroupIds())->toBe([])->and(Access::level($uA, 'scripts'))->toBe('none');
    $this->actingAs($uA)->get(route('devices'))->assertForbidden();
});

it('never lets a role cross tenants or reach admins, client admins or outsiders', function () {
    $w = giaWorld();
    giaActAs($w->caA);
    $roleA = TenantRoles::save(null, 'Acme-only role', null, ['device' => 'r'], []);

    foreach ([$w->uB, $w->uX, $w->admin, $w->caA, $w->caB, $w->plain] as $target) {
        giaHttp(403, fn () => TenantRoles::assign($target->id, $roleA));
    }
    giaHttp(403, fn () => TenantRoles::assign($w->uA->id, $roleA, $w->dgB->id));  // scope in B
    giaHttp(403, fn () => TenantRoles::assign($w->uA->id, $roleA, $w->dgX->id));  // untenanted scope
    TenantRoles::assign($w->uA->id, $roleA, $w->dgA2->id);

    // Tenant B cannot see, use, edit or delete A's role.
    giaActAs($w->caB);
    expect(TenantRoles::list()->pluck('id')->all())->not->toContain($roleA);
    giaHttp(404, fn () => TenantRoles::assign($w->uB->id, $roleA));
    giaHttp(404, fn () => TenantRoles::save($roleA, 'hijack', null, [], []));
    giaHttp(404, fn () => TenantRoles::delete($roleA));
    giaHttp(403, fn () => TenantRoles::unassign($w->uA->id));
    LW::test(Livewire\GiaTenantRoles::class)->assertDontSee('Acme-only role')->assertDontSee('acme-alice');
    LW::test(Livewire\GiaTenantRoles::class)->call('startEdit', $roleA)->assertNotFound();
    expect(giaRoot(fn () => DB::table('gia_tenant_roles')->find($roleA)->name))->toBe('Acme-only role');

    // A row naming A's role for a B member (tampered) gives that user nothing.
    giaRoot(fn () => DB::table('gia_tenant_role_users')->insert(['user_id' => $w->uB->id, 'tenant_id' => $w->tb->id, 'role_id' => $roleA]));
    $uB = giaFresh($w->uB);
    expect($uB->consoleAllows('device'))->toBeFalse()->and($uB->accessibleDeviceGroupIds())->toBe([]);
    // ...and with tenant A on the row: B's member is not A's, so still nothing.
    giaRoot(fn () => DB::table('gia_tenant_role_users')->where('user_id', $w->uB->id)->update(['tenant_id' => $w->ta->id]));
    $uB = giaFresh($w->uB);
    expect($uB->consoleAllows('device'))->toBeFalse()->and($uB->accessibleDeviceGroupIds())->toBe([]);

    // Appointing a role holder as client admin drops the role.
    TenantContext::get()->deactivate();
    TenantManager::appoint($w->admin, $w->ta, $w->uA->fresh());
    expect(DB::table('gia_tenant_role_users')->where('user_id', $w->uA->id)->exists())->toBeFalse();
});

it('refuses escalation by a role holder through its own role, assignment or other accounts', function () {
    $w = giaWorld();
    $uA3 = User::factory()->create(['username' => 'acme-amy']);
    $uA3->groups()->attach($w->ta->root_user_group_id);
    $lead = giaRoleFor($w, $w->uA, 'Lead', GIA_ALL_RW, ['manage' => 'admin']);
    giaRoleFor($w, $uA3, 'Viewer', ['device' => 'r']);

    giaActAs(giaFresh($w->uA));
    expect(TenantContext::get()->isRoleHolder())->toBeTrue();
    giaHttp(403, fn () => TenantRoles::save(null, 'Mine', null, GIA_ALL_RW, []));
    giaHttp(403, fn () => TenantRoles::save($lead, 'Lead', null, ['setting' => 'rw'], []));
    giaHttp(403, fn () => TenantRoles::assign($w->uA2->id, $lead));
    giaHttp(403, fn () => TenantRoles::unassign($uA3->id));
    giaHttp(403, fn () => DB::table('gia_tenant_role_users')->where('user_id', $w->uA->id)->update(['scope_device_group_id' => null]));
    giaHttp(403, fn () => DB::table('gia_tenant_role_users')->where('user_id', $w->uA->id)->delete());
    giaHttp(403, fn () => DB::table('gia_tenant_roles')->where('id', $lead)->update(['console_levels' => '{}']));
    giaHttp(403, fn () => DB::table('gia_tenant_admins')->insert(['user_id' => $w->uA->id, 'tenant_id' => $w->ta->id]));
    giaHttp(403, fn () => DB::table('users')->where('id', $w->uA->id)->update(['is_admin' => true]));
    giaHttp(403, fn () => DB::table('users')->where('id', $w->uA->id)->update(['role_id' => 1]));
    LW::test(Livewire\GiaTenantRoles::class)->assertForbidden();
    $this->actingAs($w->uA)->get(route('gia.tenant-roles'))->assertForbidden();

    // Other accounts: another role holder, the client admin, itself are not editable; a plain member is.
    giaActAs(giaFresh($w->uA));
    foreach ([$uA3, $w->caA, $w->uA, $w->uB, $w->admin] as $target) {
        LW::test(Livewire\UserList::class)->call('edit', $target->id)->assertForbidden();
    }
    LW::test(Livewire\UserList::class)->call('edit', $w->uA2->id)->assertOk();
    // A new user is still clamped into the tenant, never an admin.
    LW::test(Livewire\UserList::class)->call('create')->set('is_admin', true)->assertForbidden(); // locked property
    LW::test(Livewire\UserList::class)->call('create')->set('username', 'acme-made-by-lead')->set('password', 'password123')
        ->set('user_group_ids', [$w->ugB->id])->call('save')->assertOk();
    $new = giaRoot(fn () => User::where('username', 'acme-made-by-lead')->first());
    expect($new)->not->toBeNull()->and($new->is_admin)->toBeFalse()->and($new->role_id)->toBeNull()
        ->and($new->userGroupIds())->toBe([$w->ta->root_user_group_id]);
});

it('restricts screens, components and writes to the role\'s levels', function () {
    $w = giaWorld();
    giaRoleFor($w, $w->uA, 'Read-only', ['device' => 'r', 'audit' => 'r']);
    $uA = giaFresh($w->uA);
    $this->actingAs($uA);

    foreach (['devices' => 200, 'logs.connections' => 200, 'logs.alarms' => 200, 'gia.my-tenant' => 200, 'account' => 200,
        'users' => 403, 'groups' => 403, 'gia.tenant-groups' => 403, 'address-books' => 403, 'logs.logins' => 403, 'logs.console' => 403,
        'mgmt.jobs' => 403, 'mgmt.packages' => 403, 'gia.tenant-roles' => 403] as $name => $status) {
        $r = $this->get(route($name));
        expect($r->getStatusCode())->toBe($status, "{$name} gave {$r->getStatusCode()}");
    }
    $this->get(route('devices'))->assertSee('ACME-PC-1')->assertDontSee('BRAVO-PC-1')->assertDontSee('GLOBAL-PC-1');

    giaActAs($uA);
    LW::test(Livewire\DeviceList::class)->assertOk()->call('sortBy', 'hostname')->assertOk();
    foreach (['deleteDevice', 'approveDevice', 'edit'] as $m) {
        LW::test(Livewire\DeviceList::class)->call($m, $w->dA->id)->assertForbidden();
    }
    LW::test(Livewire\UserList::class)->assertForbidden();
    LW::test(Livewire\GroupList::class)->assertForbidden();
    LW::test(Livewire\GiaTenantGroups::class)->assertForbidden();
    giaHttp(403, fn () => DB::table('devices')->where('id', $w->dA->id)->update(['alias' => 'x']));
    giaHttp(403, fn () => DB::table('users')->where('id', $w->uA2->id)->update(['note' => 'x']));
    giaHttp(403, fn () => TenantGroups::create('device', (int) $w->ta->root_device_group_id, 'nope'));
    // Its own account still works.
    DB::table('users')->where('id', $w->uA->id)->update(['theme' => 'light']);
    expect(giaRoot(fn () => $w->uA->fresh()->theme))->toBe('light');

    // Mgmt none: no job of any kind.
    LW::test(Livewire\Mgmt\DeviceManage::class, ['deviceId' => $w->dA->id])->assertForbidden();
    expect(Access::any($w->uA->fresh()))->toBeFalse();
    expect(MgmtJob::count())->toBe(0);

    // The role holder's API tokens are refused like a client admin's.
    TenantContext::get()->deactivate();
    [, $plain] = ApiToken::issue($w->uA, 't', ['device' => 'r']);
    expect($this->getJson('/api/v1/devices', ['Authorization' => 'Bearer '.$plain])->getStatusCode())->toBeIn([401, 403]);
});

it('caps mgmt levels and scopes everything to the assigned subtree, web client included', function () {
    config(['cortendesk.server_secret' => 'server-link-secret-for-tests', 'cortendesk.native_webclient' => true]);
    $w = giaWorld();
    giaActAs($w->caA);
    $north = TenantGroups::create('device', (int) $w->ta->root_device_group_id, 'North');
    $floor = TenantGroups::create('device', $north, 'North floor 2');
    TenantGroups::moveDevice($w->dA2->id, $floor);
    TenantContext::get()->deactivate();
    giaRoleFor($w, $w->uA, 'Site tech', ['device' => 'rw', 'group' => 'rw', 'audit' => 'r'], ['manage' => 'operator'], $north);
    $uA = giaFresh($w->uA);

    expect($uA->accessibleDeviceGroupIds())->toEqualCanonicalizing([$north, $floor])
        ->and(Access::level($uA, 'manage'))->toBe('operator')->and(Access::level($uA, 'scripts'))->toBe('none');

    $this->actingAs($uA);
    $this->get(route('devices'))->assertOk()->assertSee('ACME-PC-2')->assertDontSee('ACME-PC-1')->assertDontSee('BRAVO-PC-1');
    $this->get(route('devices.show', $w->dA->id))->assertNotFound();      // tenant device outside the scope
    $this->get(route('devices.show', $w->dA2->id))->assertOk();
    $ok = $this->get(route('webclient', ['id' => $w->dA2->rustdesk_id]))->assertOk();
    preg_match('/signalToken: "([^"]*)"/', (string) $ok->getContent(), $m);
    expect($m[1] ?? '')->toStartWith('cdw2.')->toContain('.'.$w->dA2->rustdesk_id.'.web-'.$w->uA->id.'.');
    foreach ([$w->dA->rustdesk_id, $w->dB->rustdesk_id, $w->dX->rustdesk_id, ''] as $peer) {
        $this->get(route('webclient', ['id' => $peer]))->assertForbidden();
    }
    $this->get(route('groups'))->assertOk()->assertSee('North floor 2')->assertDontSee('Acme site 2')->assertDontSee('Bravo');

    giaActAs($uA);
    // Jobs: operator actions on scoped devices only; nothing above operator, nothing outside.
    LW::test(Livewire\Mgmt\DeviceManage::class, ['deviceId' => $w->dA2->id])->call('quick', 'status.refresh');
    expect(MgmtJob::where('device_id', $w->dA2->id)->count())->toBe(1);
    LW::test(Livewire\Mgmt\DeviceManage::class, ['deviceId' => $w->dA->id])->assertNotFound();
    LW::test(Livewire\Mgmt\FleetActions::class)->call('bulkAction', [$w->dA->id, $w->dA2->id, $w->dB->id], 'status.refresh')->call('submit');
    expect(MgmtJob::whereIn('device_id', [$w->dA->id, $w->dB->id])->count())->toBe(0);
    expect(Access::canRun($uA, 'script.run'))->toBeFalse()->and(Access::allows($uA, 'manage', 'admin'))->toBeFalse();

    // Groups: only strictly below the scope; the scope itself and the rest of the tenant are out of reach.
    $sub = TenantGroups::create('device', $north, 'North floor 3');
    giaHttp(403, fn () => TenantGroups::create('device', (int) $w->ta->root_device_group_id, 'outside'));
    giaHttp(403, fn () => TenantGroups::delete('device', $north));
    giaHttp(403, fn () => TenantGroups::rename('device', $north, 'renamed scope'));
    giaHttp(404, fn () => TenantGroups::rename('device', $w->dgA2->id, 'other site'));
    giaHttp(403, fn () => TenantGroups::moveDevice($w->dA2->id, $w->dgA2->id));
    giaHttp(403, fn () => DB::table('device_groups')->where('id', $north)->update(['name' => 'raw scope rename']));
    TenantGroups::delete('device', $sub);
    // "No group" on a device it creates lands in its scope, not the tenant root.
    LW::test(Livewire\DeviceList::class)->call('create')->set('formRustdeskId', '111000077')->set('formGroupId', 0)->call('save');
    expect(giaRoot(fn () => \App\Models\Device::where('rustdesk_id', '111000077')->value('device_group_id')))->toBe($north);

    // The scope group cannot be deleted from under the holder, even by a super-admin.
    TenantContext::get()->deactivate();
    LW::actingAs($w->admin)->test(Livewire\GroupList::class)->call('deleteGroup', 'devices', $north)->assertStatus(409);
    [, $adminToken] = ApiToken::issue($w->admin, 'adm', ['group' => 'rw']);
    $this->deleteJson('/api/v1/device-groups/'.$north, [], ['Authorization' => 'Bearer '.$adminToken])->assertStatus(409);
    giaActAs($w->caA);
    expect(fn () => TenantGroups::delete('device', $north))->toThrow(HttpException::class);
});

it('refuses to delete a role in use; unassign then delete works', function () {
    $w = giaWorld();
    $id = giaRoleFor($w, $w->uA, 'Temp', ['device' => 'r']);
    giaActAs($w->caA);
    expect(fn () => TenantRoles::delete($id))->toThrow(InvalidArgumentException::class, __('gia_tenants.err_role_in_use'));
    LW::test(Livewire\GiaTenantRoles::class)->call('deleteRole', $id)->assertSet('error', __('gia_tenants.err_role_in_use'));
    TenantRoles::unassign($w->uA->id);
    TenantRoles::delete($id);
    expect(giaRoot(fn () => DB::table('gia_tenant_roles')->count()))->toBe(0);
    // Back to an ordinary tenant member: no tenant context, upstream baseline.
    $uA = giaFresh($w->uA);
    expect(TenantContext::get()->activateFor($uA))->toBeFalse()->and($uA->consoleAllows('user'))->toBeFalse();

    // The role screen lists, assigns (with scope) and unassigns over Livewire.
    giaActAs($w->caA);
    $rid = TenantRoles::save(null, 'Screen', null, ['device' => 'r'], []);
    LW::test(Livewire\GiaTenantRoles::class)->assertSee('Screen')->assertSee('acme-andy')->assertDontSee('ca-acme')
        ->call('startAssign', $w->uA2->id)->set('assignRoleId', $rid)->set('assignScope', $w->dgA2->id)->call('saveAssign')->assertSet('error', '');
    expect((int) giaRoot(fn () => DB::table('gia_tenant_role_users')->where('user_id', $w->uA2->id)->value('scope_device_group_id')))->toBe($w->dgA2->id);
    LW::test(Livewire\GiaTenantRoles::class)->call('startAssign', $w->uA2->id)->set('assignRoleId', $rid)->set('assignScope', $w->dgB->id)->call('saveAssign')->assertForbidden();
    LW::test(Livewire\GiaTenantRoles::class)->call('startAssign', $w->caB->id)->set('assignRoleId', $rid)->call('saveAssign')->assertForbidden();
});

it('never lets a role holder reach any non-allowlisted route, settings, secrets or builders', function () {
    $w = giaWorld();
    giaRoleFor($w, $w->uA, 'Everything', GIA_ALL_RW, ['manage' => 'admin', 'scripts' => 'admin', 'software' => 'admin']);
    $this->actingAs(giaFresh($w->uA));

    $checked = 0;
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! in_array('web', $route->gatherMiddleware(), true)) {
            continue;
        }
        $name = (string) $route->getName();
        $allowed = $name !== '' ? in_array($name, GiaTenantGate::ROUTES, true) && ! in_array($name, GiaTenantGate::CLIENT_ADMIN_ONLY, true)
            : in_array($route->uri(), GiaTenantGate::PATHS, true);
        if ($allowed) {
            continue;
        }
        foreach ($route->methods() as $method) {
            if ($method === 'HEAD') {
                continue;
            }
            $uri = '/'.ltrim(preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => match ($m[1]) {
                'device', 'user', 'file', 'download' => '999999', 'job' => str_repeat('A', 26), 'name' => 'x.zip', default => 'x',
            }, $route->uri()), '/');
            $response = $this->call($method, $uri);
            expect($response->getStatusCode())->toBe(403, "{$method} {$route->uri()} ({$name}) gave {$response->getStatusCode()}");
            giaAssertNoSecrets($response);
            $checked++;
        }
    }
    expect($checked)->toBeGreaterThan(25);

    // Allowed pages: no secrets, no foreign rows.
    foreach (['overview', 'account', 'devices', 'users', 'address-books', 'groups', 'gia.tenant-groups', 'logs.connections', 'logs.logins',
        'logs.console', 'downloads.index', 'mgmt.jobs', 'mgmt.packages', 'mgmt.scripts', 'gia.my-tenant'] as $name) {
        $r = $this->get(route($name));
        expect($r->getStatusCode())->toBe(200, "{$name} gave {$r->getStatusCode()}");
        giaAssertNoSecrets($r);
        foreach (['BRAVO-PC-1', 'GLOBAL-PC-1', 'bravo-bob', 'global-xavier', 'root-admin', 'Bravo Ltd', 'ca-bravo'] as $foreign) {
            expect(str_contains((string) $r->getContent(), $foreign))->toBeFalse("{$name} shows {$foreign}");
        }
    }

    // Replayed snapshots of admin-only components (settings, roles, installer builder, client downloads, Tenants): refused, no secrets.
    $this->actingAs($w->admin);
    $snaps = [];
    foreach ([['settings', Livewire\SettingsPage::class], ['gia.tenants', Livewire\GiaTenants::class]] as [$route, $class]) {
        $snaps[$class] = giaSnapshot((string) $this->get(route($route))->getContent(), $class);
        expect($snaps[$class])->not->toBeNull();
    }
    $this->actingAs(giaFresh($w->uA));
    foreach ($snaps as $class => $snap) {
        $resp = giaLivewire($snap, [['$refresh']]);
        $resp->assertForbidden();
        giaAssertNoSecrets($resp);
    }
    giaLivewire($snaps[Livewire\SettingsPage::class], [], ['smtp_host' => 'evil.example'])->assertForbidden();
    expect(\App\Models\Setting::get('smtp_host'))->toBe(GIA_SECRETS['smtp_host']);
    // Mgmt library writes stay refused even at mgmt admin.
    giaActAs(giaFresh($w->uA));
    LW::test(Livewire\Mgmt\Packages::class)->call('openUpload')->assertForbidden();
    LW::test(Livewire\Mgmt\Scripts::class)->call('create')->assertForbidden();
});
