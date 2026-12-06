<?php

// Modified by GIA Consulting: management permission levels, fail-closed roles, device visibility.

use App\Livewire\Mgmt\DeviceManage;
use App\Livewire\Mgmt\FleetActions;
use App\Livewire\Mgmt\Settings;
use App\Models\MgmtJob;
use App\Models\MgmtRolePermission;
use App\Models\Role;
use App\Models\User;
use App\Services\Mgmt\Access;
use App\Services\Mgmt\Signer;
use Livewire\Livewire;

require_once __DIR__.'/../../Mgmt/helpers.php';

beforeEach(fn () => mgmtUseTestKey());
afterEach(fn () => Signer::useSecretKeyForTesting(null));

function mgmtRoleUser(array $levels): User
{
    $role = Role::create(['name' => 'R'.bin2hex(random_bytes(3)), 'permissions' => []]);
    foreach ($levels as $resource => $level) {
        MgmtRolePermission::create(['role_id' => $role->id, 'resource' => $resource, 'level' => $level]);
    }
    Access::flush();

    return User::factory()->create(['role_id' => $role->id]);
}

it('makes super-admins admin everywhere and fails closed for everyone else', function () {
    $admin = User::factory()->admin()->create();
    $plain = User::factory()->create();
    $emptyRole = mgmtRoleUser([]);

    foreach (Access::RESOURCES as $r) {
        expect(Access::level($admin, $r))->toBe('admin')
            ->and(Access::level($plain, $r))->toBe('none')
            ->and(Access::level($emptyRole, $r))->toBe('none');
    }
    expect(Access::any($plain))->toBeFalse()->and(Access::any(null))->toBeFalse();

    $admin->update(['is_active' => false]);
    Access::flush();
    expect(Access::level($admin->fresh(), 'manage'))->toBe('none');
});

it('maps actions to resource levels', function () {
    $viewer = mgmtRoleUser(['manage' => 'viewer']);
    $operator = mgmtRoleUser(['manage' => 'operator', 'scripts' => 'operator', 'software' => 'operator']);

    expect(Access::canRun($viewer, 'status.refresh'))->toBeFalse()
        ->and(Access::canRun($operator, 'status.refresh'))->toBeTrue()
        ->and(Access::canRun($operator, 'power.restart'))->toBeTrue()
        ->and(Access::canRun($operator, 'file.push'))->toBeFalse()
        ->and(Access::canRun($operator, 'software.install'))->toBeTrue()
        ->and(Access::canRun($operator, 'software.uninstall'))->toBeFalse();
});

it('creates jobs from the Manage tab only with the right level and device visibility', function () {
    $operator = mgmtRoleUser(['manage' => 'operator']);
    $viewer = mgmtRoleUser(['manage' => 'viewer']);
    $mine = mgmtDevice(['user_id' => $operator->id]);
    $viewersDevice = mgmtDevice(['user_id' => $viewer->id]);
    $notMine = mgmtDevice();

    Livewire::actingAs($operator)->test(DeviceManage::class, ['deviceId' => $mine->id])->call('quick', 'status.refresh');
    expect(MgmtJob::where('device_id', $mine->id)->count())->toBe(1);

    Livewire::actingAs($viewer)->test(DeviceManage::class, ['deviceId' => $viewersDevice->id])
        ->call('quick', 'status.refresh')->assertSet('flashOk', false);
    expect(MgmtJob::where('device_id', $viewersDevice->id)->count())->toBe(0);

    Livewire::actingAs($operator)->test(DeviceManage::class, ['deviceId' => $notMine->id])->assertStatus(404);
    Livewire::actingAs(User::factory()->create())->test(DeviceManage::class, ['deviceId' => $mine->id])->assertStatus(403);
    expect(MgmtJob::where('device_id', $notMine->id)->count())->toBe(0);
});

it('filters bulk targets through device visibility', function () {
    $operator = mgmtRoleUser(['manage' => 'operator']);
    $mine = mgmtDevice(['user_id' => $operator->id]);
    $notMine = mgmtDevice();

    Livewire::actingAs($operator)->test(FleetActions::class)
        ->dispatch('mgmt-bulk-action', ids: [$mine->id, $notMine->id], action: 'status.refresh')
        ->assertSet('ids', [$mine->id])
        ->call('submit');

    expect(MgmtJob::pluck('device_id')->all())->toBe([$mine->id]);
});

it('requires step-up for uninstall and keeps the Settings matrix for super-admins', function () {
    $softAdmin = mgmtRoleUser(['manage' => 'viewer', 'software' => 'admin']);
    $d = mgmtDevice(['user_id' => $softAdmin->id]);

    Livewire::actingAs($softAdmin)->test(DeviceManage::class, ['deviceId' => $d->id])
        ->set('uninstallKind', 'msi')->set('uninstallRef', '{12345678-1234-1234-1234-1234567890AB}')
        ->call('uninstallManual')
        ->assertSet('stepUpFor', fn ($v) => is_array($v) && $v !== []);
    expect(MgmtJob::count())->toBe(0);

    $manageAdmin = mgmtRoleUser(['manage' => 'admin']);
    Livewire::actingAs($manageAdmin)->test(Settings::class)->call('saveMatrix')->assertStatus(403);
});

it('keeps the console pages away from users without management rights', function () {
    $plain = User::factory()->create();
    foreach (['jobs', 'packages', 'scripts', 'alerts', 'settings'] as $page) {
        $this->actingAs($plain)->get('/mgmt/'.$page)->assertForbidden();
    }
    $this->actingAs(User::factory()->admin()->create())->get('/mgmt/jobs')->assertOk();
});
