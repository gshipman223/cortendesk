<?php

// Modified by GIA Consulting: GIA RD multi-tenancy, SQL write guard (escalation backstop), Tenants page, unchanged super-admin/ordinary behaviour.

use App\Livewire;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\GiaTenant;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Tenants\TenantContext;
use App\Services\Tenants\TenantManager;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire as LW;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../../GiaTenants/helpers.php';

function giaDenied(callable $fn): void
{
    try {
        DB::transaction(fn () => $fn());
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(403);

        return;
    }
    test()->fail('write was not refused');
}

it('refuses every out-of-tenant or privileged write at the SQL level, whatever the code path', function () {
    $w = giaWorld();
    giaActAs($w->caA);

    // Escalation and tenant fields.
    giaDenied(fn () => User::create(['username' => 'x1', 'password' => 'password123', 'is_admin' => true]));
    giaDenied(fn () => User::create(['username' => 'x2', 'password' => 'password123', 'role_id' => 1]));
    giaDenied(fn () => $w->caA->forceFill(['is_admin' => true])->save());
    giaDenied(fn () => DB::table('users')->where('id', $w->uA->id)->update(['role_id' => null]));
    giaDenied(fn () => DB::table('users')->where('id', $w->admin->id)->update(['password' => 'x']));
    giaDenied(fn () => DB::table('users')->where('id', $w->caB->id)->update(['is_active' => false]));
    giaDenied(fn () => DB::table('users')->whereIn('id', [$w->uA->id, $w->uB->id])->update(['note' => 'x'])); // one foreign row is enough
    giaDenied(fn () => DB::table('users')->where('id', $w->uX->id)->delete());
    giaDenied(fn () => DB::table('gia_tenant_admins')->where('user_id', $w->caA->id)->delete());
    giaDenied(fn () => DB::table('gia_tenant_admins')->insert(['user_id' => $w->uA->id, 'tenant_id' => $w->ta->id]));
    giaDenied(fn () => DB::table('gia_tenant_device_groups')->insert(['device_group_id' => $w->dgX->id, 'tenant_id' => $w->ta->id]));
    giaDenied(fn () => DB::table('gia_tenants')->where('id', $w->ta->id)->update(['name' => 'x']));

    // Groups and grants.
    giaDenied(fn () => DB::table('user_group_user')->insert(['user_id' => $w->uA->id, 'user_group_id' => $w->ugB->id]));
    giaDenied(fn () => DB::table('user_group_user')->insert(['user_id' => $w->uB->id, 'user_group_id' => $w->ta->root_user_group_id]));
    giaDenied(fn () => DB::table('user_group_user')->where('user_id', $w->uB->id)->delete());
    giaDenied(fn () => DB::table('device_group_user')->insert(['user_id' => $w->uA->id, 'device_group_id' => $w->dgB->id]));
    giaDenied(fn () => DB::table('device_group_user_group')->insert(['user_group_id' => $w->ta->root_user_group_id, 'device_group_id' => $w->dgB->id]));
    giaDenied(fn () => DB::table('group_accesses')->insert(['accessor_type' => 'user', 'accessor_id' => $w->caA->id, 'target_type' => 'device_group', 'target_id' => $w->dgB->id]));
    giaDenied(fn () => DeviceGroup::create(['name' => 'new folder']));
    giaDenied(fn () => UserGroup::create(['name' => 'new group']));

    // Devices.
    giaDenied(fn () => $w->dA->update(['device_group_id' => $w->dgB->id]));
    giaDenied(fn () => $w->dA->update(['device_group_id' => null]));
    giaDenied(fn () => $w->dA->update(['user_id' => $w->uB->id]));
    giaDenied(fn () => DB::table('devices')->where('id', $w->dB->id)->update(['alias' => 'x']));
    giaDenied(fn () => DB::table('devices')->where('id', $w->dX->id)->delete());
    giaDenied(fn () => DB::table('devices')->insert(['rustdesk_id' => '1', 'uuid' => '', 'device_group_id' => null]));

    // Global configuration.
    giaDenied(fn () => Setting::put('smtp_host', 'evil.example'));
    giaDenied(fn () => DB::table('roles')->insert(['name' => 'evil', 'permissions' => '{}']));
    giaDenied(fn () => DB::table('api_tokens')->delete());
    giaDenied(fn () => DB::table('strategies')->delete());
    giaDenied(fn () => DB::table('mgmt_settings')->insert(['key' => 'paused_all', 'value' => '1']));
    giaDenied(fn () => DB::table('mgmt_scripts')->delete());
    giaDenied(fn () => DB::table('mgmt_packages')->delete());
    giaDenied(fn () => DB::table('client_downloads')->delete());
    giaDenied(fn () => DB::table('mgmt_jobs')->insert(['ulid' => str_repeat('B', 26), 'device_id' => $w->dB->id, 'action' => 'agent.ping', 'params' => '{}', 'state' => 'queued']));
    giaDenied(fn () => DB::table('console_audits')->insert(['user_id' => $w->admin->id, 'username' => 'root-admin', 'action' => 'x', 'summary' => 'forged']));
    giaDenied(fn () => DB::table('console_audits')->delete());
    giaDenied(fn () => DB::table('address_book_rules')->insert(['address_book_id' => $w->abA->id, 'subject_type' => 'everyone', 'subject_id' => null, 'permission' => 1]));
    giaDenied(fn () => DB::table('address_book_entries')->where('address_book_id', $w->abB->id)->delete());
    giaDenied(fn () => DB::statement('truncate table settings'));

    // ...while in-tenant writes still work.
    $w->dA->update(['alias' => 'renamed', 'device_group_id' => $w->dgA2->id, 'user_id' => $w->uA2->id]);
    DB::table('users')->where('id', $w->uA->id)->update(['note' => 'fine']);
    $w->caA->fresh()->forceFill(['theme' => 'light'])->save();

    TenantContext::get()->deactivate();
    expect(Setting::get('smtp_host'))->toBe(GIA_SECRETS['smtp_host'])
        ->and($w->dA->fresh()->alias)->toBe('renamed')
        ->and($w->dB->fresh()->alias)->toBeNull()
        ->and(DB::table('gia_tenant_admins')->where('user_id', $w->caA->id)->exists())->toBeTrue();
});

it('does nothing at all for super-admins, ordinary users and the CLI', function () {
    $w = giaWorld();
    foreach ([$w->admin, $w->plain, null] as $actor) {
        TenantContext::get()->deactivate();
        $actor ? giaActAs($actor) : null;
        expect(TenantContext::get()->active())->toBeFalse();
    }
    giaActAs($w->admin);
    expect(Device::count())->toBe(5)->and(User::count())->toBe(User::query()->withoutGlobalScopes()->count());
    $w->dB->update(['device_group_id' => $w->dgX->id]);
    Setting::put('smtp_from_name', 'still fine');
    expect(Setting::get('smtp_from_name'))->toBe('still fine');

    // Super-admin screens list every tenant's rows, as before.
    LW::test(Livewire\DeviceList::class)->assertSee('ACME-PC-1')->assertSee('BRAVO-PC-1')->assertSee('GLOBAL-PC-1');
    LW::test(Livewire\UserList::class)->assertSee('acme-alice')->assertSee('bravo-bob')->assertSee('ca-acme');
    LW::test(Livewire\SettingsPage::class)->assertOk();

    // Ordinary user: device visibility from upstream grants only; one in tenant A's group sees nothing extra.
    giaActAs($w->uA);
    expect(TenantContext::get()->active())->toBeFalse()
        ->and(Device::query()->visibleTo($w->uA)->pluck('rustdesk_id')->all())->toBe(['111000001'])
        ->and($w->uA->consoleAllows('user'))->toBeFalse();
});

it('lets super-admins create tenants, appoint and remove client admins, and nobody else', function () {
    $admin = User::factory()->admin()->create();
    $this->actingAs($admin)->get(route('gia.tenants'))->assertOk()->assertSee(__('gia_tenants.page_title'));

    LW::actingAs($admin)->test(Livewire\GiaTenants::class)->set('newName', 'Charlie & Co')->call('createTenant')->assertHasNoErrors();
    $t = GiaTenant::where('slug', 'charlie-co')->firstOrFail();
    expect(DB::table('gia_tenant_device_groups')->where('tenant_id', $t->id)->pluck('device_group_id')->all())->toBe([$t->root_device_group_id])
        ->and(DB::table('gia_tenant_user_groups')->where('tenant_id', $t->id)->pluck('user_group_id')->all())->toBe([$t->root_user_group_id])
        ->and(DeviceGroup::find($t->root_device_group_id)->name)->toBe('Charlie & Co devices');

    // Duplicate slug refused; rename works.
    LW::actingAs($admin)->test(Livewire\GiaTenants::class)->set('newName', 'Charlie Co')->call('createTenant')->assertSet('error', __('gia_tenants.err_slug'));
    LW::actingAs($admin)->test(Livewire\GiaTenants::class)->call('startRename', $t->id)->set('renameName', 'Charlie Group')->call('saveRename');
    expect($t->fresh()->name)->toBe('Charlie Group');

    // Appoint: a new user lands in the root user group; a super-admin is refused; one per tenant per user.
    LW::actingAs($admin)->test(Livewire\GiaTenants::class)->call('startAppoint', $t->id)->set('appointMode', 'new')
        ->set('nuUsername', 'ca-charlie')->set('nuPassword', 'password123')->call('appoint')->assertSet('error', '');
    $ca = User::where('username', 'ca-charlie')->firstOrFail();
    expect(TenantContext::isClientAdmin($ca))->toBeTrue()->and($ca->userGroupIds())->toBe([$t->root_user_group_id]);

    $other = User::factory()->admin()->create();
    LW::actingAs($admin)->test(Livewire\GiaTenants::class)->call('startAppoint', $t->id)->set('appointUserId', $other->id)->call('appoint')
        ->assertSet('error', __('gia_tenants.err_appoint_admin'));
    $t2 = TenantManager::create($admin, 'Delta');
    LW::actingAs($admin)->test(Livewire\GiaTenants::class)->call('startAppoint', $t2->id)->set('appointUserId', $ca->id)->call('appoint')
        ->assertSet('error', __('gia_tenants.err_already_admin'));

    // Remove: the account stays, the right goes, its sessions end.
    LW::actingAs($admin)->test(Livewire\GiaTenants::class)->call('removeAdmin', $t->id, $ca->id);
    TenantContext::get()->deactivate();
    expect(TenantContext::isClientAdmin($ca->fresh()))->toBeFalse()->and(User::find($ca->id))->not->toBeNull();

    // Nobody but a super-admin.
    $plain = User::factory()->create();
    $this->actingAs($plain)->get(route('gia.tenants'))->assertRedirect(route('overview'));
    LW::actingAs($plain)->test(Livewire\GiaTenants::class)->assertForbidden();
    expect(fn () => TenantManager::create($plain, 'Nope'))->toThrow(HttpException::class);
});

it('never lets anyone delete a tenant root group', function () {
    $w = giaWorld();
    LW::actingAs($w->admin)->test(Livewire\GroupList::class)->call('deleteGroup', 'devices', $w->ta->root_device_group_id)->assertStatus(409);
    LW::actingAs($w->admin)->test(Livewire\GroupList::class)->call('deleteGroup', 'users', $w->ta->root_user_group_id)->assertStatus(409);
    expect($w->dA->fresh()->device_group_id)->toBe($w->ta->root_device_group_id)
        ->and($w->uA->fresh()->userGroupIds())->toBe([$w->ta->root_user_group_id]);
    // Other groups: unchanged upstream behaviour.
    LW::actingAs($w->admin)->test(Livewire\GroupList::class)->call('deleteGroup', 'devices', $w->dgX->id)->assertOk();
    expect(DeviceGroup::find($w->dgX->id))->toBeNull();
});

it('makes a removed or disabled client admin an ordinary account at once', function () {
    $w = giaWorld();
    $this->actingAs($w->caA)->get(route('users'))->assertOk();
    TenantManager::remove($w->admin, $w->ta, $w->caA);
    TenantContext::get()->deactivate();
    $this->actingAs($w->caA->fresh())->get(route('users'))->assertRedirect(route('overview'));
    $this->actingAs($w->caA->fresh())->get(route('devices'))->assertOk()->assertDontSee('ACME-PC-2');
});
