<?php

// Modified by GIA Consulting: GIA RD multi-tenancy phase 2, nested sub-groups: boundaries, tree rules, tampering, pickers.

use App\Livewire;
use App\Models\ApiToken;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Tenants\TenantContext;
use App\Services\Tenants\TenantGroups;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire as LW;
use Symfony\Component\HttpKernel\Exception\HttpException;

require_once __DIR__.'/../../GiaTenants/helpers.php';

/** Expect an HTTP refusal with this status. */
function giaStatus(int $status, callable $fn): void
{
    try {
        $fn();
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe($status, $e->getMessage());

        return;
    }
    test()->fail("expected HTTP {$status}");
}

/** Expect a business-rule refusal (InvalidArgumentException). */
function giaRule(callable $fn): void
{
    expect($fn)->toThrow(InvalidArgumentException::class);
}

function giaOwner(string $kind, int $id): ?object
{
    return giaRoot(fn () => DB::table($kind === 'user' ? 'gia_tenant_user_groups' : 'gia_tenant_device_groups')
        ->where($kind === 'user' ? 'user_group_id' : 'device_group_id', $id)->first());
}

it('creates nested sub-groups with their ownership row, caps the depth and refuses foreign parents', function () {
    $w = giaWorld();
    giaActAs($w->caA);
    $rootD = (int) $w->ta->root_device_group_id;

    $north = TenantGroups::create('device', $rootD, 'Site North', 'first floor');
    $own = giaOwner('device', $north);
    expect((int) $own->tenant_id)->toBe($w->ta->id)->and((int) $own->parent_id)->toBe($rootD)
        ->and(DeviceGroup::find($north)->note)->toBe('first floor');

    // Depth: root is level 0; levels 1..5 allowed, 6 refused.
    $parent = $north;
    foreach (range(2, TenantContext::MAX_DEPTH) as $level) {
        $parent = TenantGroups::create('device', $parent, 'Level '.$level);
    }
    giaRule(fn () => TenantGroups::create('device', $parent, 'Too deep'));

    // Parents of another tenant, untenanted, or of the wrong kind: refused, nothing written.
    $before = giaRoot(fn () => DB::table('device_groups')->count());
    giaStatus(403, fn () => TenantGroups::create('device', $w->dgB->id, 'In B'));
    giaStatus(403, fn () => TenantGroups::create('device', $w->dgX->id, 'In global'));
    giaStatus(403, fn () => TenantGroups::create('user', (int) $w->ugB->id, 'In B users'));
    giaStatus(403, fn () => TenantGroups::create('user', 999999, 'unknown parent'));
    expect(giaRoot(fn () => DB::table('device_groups')->count()))->toBe($before);

    // A group row with no ownership row is refused by the write guard, whatever the path,
    // and the create permit is one-shot.
    giaStatus(403, fn () => DeviceGroup::create(['name' => 'orphan']));
    giaStatus(403, fn () => UserGroup::create(['name' => 'orphan']));
    giaStatus(403, fn () => DB::table('device_groups')->insert(['name' => 'raw orphan']));
    giaStatus(403, fn () => DB::table('gia_tenant_device_groups')->where('device_group_id', $north)->update(['tenant_id' => $w->tb->id]));
    giaStatus(403, fn () => DB::table('gia_tenant_device_groups')->where('device_group_id', $north)->update(['parent_id' => $w->dgB->id]));
    expect(giaRoot(fn () => DB::table('device_groups')->count()))->toBe($before)
        ->and(giaRoot(fn () => DB::table('device_groups')->whereNotIn('id', DB::table('gia_tenant_device_groups')->select('device_group_id'))
            ->where('name', 'like', '%orphan%')->count()))->toBe(0);

    // User sub-groups likewise.
    $team = TenantGroups::create('user', (int) $w->ta->root_user_group_id, 'Site North staff');
    expect((int) giaOwner('user', $team)->tenant_id)->toBe($w->ta->id);
});

it('refuses cycles and root changes, and moves members to the parent on delete', function () {
    $w = giaWorld();
    giaActAs($w->caA);
    $rootD = (int) $w->ta->root_device_group_id;
    $rootU = (int) $w->ta->root_user_group_id;

    $a = TenantGroups::create('device', $rootD, 'A');
    $b = TenantGroups::create('device', $a, 'B');
    $c = TenantGroups::create('device', $b, 'C');

    // Cycles.
    giaRule(fn () => TenantGroups::move('device', $a, $c));
    giaRule(fn () => TenantGroups::move('device', $a, $a));
    giaRule(fn () => TenantGroups::move('device', $a, $b));

    // Root groups: not renamed, moved or deleted (409), by any path.
    giaStatus(409, fn () => TenantGroups::rename('device', $rootD, 'Renamed away'));
    giaStatus(409, fn () => TenantGroups::move('device', $rootD, $a));
    giaStatus(409, fn () => TenantGroups::delete('device', $rootD));
    giaStatus(409, fn () => TenantGroups::delete('user', $rootU));
    giaStatus(403, fn () => DB::table('device_groups')->where('id', $rootD)->update(['name' => 'raw rename']));
    giaStatus(403, fn () => DB::table('device_groups')->where('id', $rootD)->delete());
    DB::table('device_groups')->where('id', $rootD)->update(['note' => 'notes are fine']);
    expect(giaRoot(fn () => DeviceGroup::find($rootD)->name))->toBe('Acme Pty devices');

    // Depth on move counts the whole subtree: A/B/C is 3 deep; under a level-3 group it would reach 6.
    $x1 = TenantGroups::create('device', $rootD, 'X1');
    $x2 = TenantGroups::create('device', $x1, 'X2');
    $x3 = TenantGroups::create('device', $x2, 'X3');
    giaRule(fn () => TenantGroups::move('device', $a, $x3));
    TenantGroups::move('device', $a, $x1); // 1 + 3 = 4: fine
    expect((int) giaOwner('device', $a)->parent_id)->toBe($x1);

    // Delete: with sub-groups refused; a leaf's devices move to its parent, never out of the tenant.
    giaStatus(409, fn () => TenantGroups::delete('device', $b));
    TenantGroups::moveDevice($w->dA2->id, $c);
    expect($w->dA2->fresh()->device_group_id)->toBe($c);
    TenantGroups::delete('device', $c);
    expect($w->dA2->fresh()->device_group_id)->toBe($b)
        ->and(giaRoot(fn () => DeviceGroup::find($c)))->toBeNull()
        ->and(giaOwner('device', $c))->toBeNull();

    // A user sub-group: members move to the parent, and stay unambiguous tenant members.
    $team = TenantGroups::create('user', $rootU, 'Team');
    TenantGroups::moveUser($w->uA->id, $team);
    expect($w->uA->fresh()->userGroupIds())->toBe([$team]);
    TenantGroups::delete('user', $team);
    expect($w->uA->fresh()->userGroupIds())->toBe([$rootU]);
    TenantContext::get()->flush();
    expect(in_array($w->uA->id, TenantContext::get()->editableUserIds(), true))->toBeTrue();

    // Rename and move within the tenant work.
    TenantGroups::rename('device', $b, 'B renamed', 'n');
    TenantGroups::move('device', $b, $rootD);
    expect(giaRoot(fn () => DeviceGroup::find($b)->name))->toBe('B renamed')->and((int) giaOwner('device', $b)->parent_id)->toBe($rootD);
});

it('moves devices and users only inside the tenant', function () {
    $w = giaWorld();
    giaActAs($w->caA);
    $site = TenantGroups::create('device', (int) $w->ta->root_device_group_id, 'Site');
    $team = TenantGroups::create('user', (int) $w->ta->root_user_group_id, 'Team');

    TenantGroups::moveDevice($w->dA->id, $site);
    expect($w->dA->fresh()->device_group_id)->toBe($site);
    giaStatus(404, fn () => TenantGroups::moveDevice($w->dB->id, $site));     // B's device
    giaStatus(404, fn () => TenantGroups::moveDevice($w->dX->id, $site));     // untenanted device
    giaStatus(403, fn () => TenantGroups::moveDevice($w->dA->id, $w->dgB->id)); // out to B
    giaStatus(403, fn () => TenantGroups::moveDevice($w->dA->id, $w->dgX->id)); // out to a global folder

    TenantGroups::moveUser($w->uA2->id, $team);
    expect($w->uA2->fresh()->userGroupIds())->toBe([$team]);
    giaStatus(403, fn () => TenantGroups::moveUser($w->uA->id, (int) $w->ugB->id));
    foreach ([$w->uB, $w->uX, $w->admin, $w->caA, $w->caB, $w->plain] as $u) {
        giaStatus(403, fn () => TenantGroups::moveUser($u->id, $team));
    }

    // Direct writes on groups and grants of another tenant: refused by the guard.
    giaStatus(403, fn () => DB::table('device_groups')->where('id', $w->dgB->id)->update(['name' => 'x']));
    giaStatus(403, fn () => DB::table('device_groups')->where('id', $w->dgX->id)->delete());
    giaStatus(403, fn () => DB::table('user_groups')->where('id', $w->ugB->id)->update(['note' => 'x']));
    giaStatus(403, fn () => DB::table('device_groups')->where('id', $site)->update(['id' => $w->dgB->id + 1000]));
    giaStatus(403, fn () => DB::table('device_group_user_group')->insert(['device_group_id' => $site, 'user_group_id' => $w->ugB->id]));
    giaStatus(403, fn () => DB::table('group_accesses')->insert(['accessor_type' => 'user_group', 'accessor_id' => $w->ugB->id, 'target_type' => 'device_group', 'target_id' => $site]));
    giaStatus(403, fn () => DB::table('group_accesses')->insert(['accessor_type' => 'user_group', 'accessor_id' => $team, 'target_type' => 'device_group', 'target_id' => $w->dgX->id]));
    // ...in-tenant grants are fine.
    DB::table('device_group_user_group')->insert(['device_group_id' => $site, 'user_group_id' => $team]);
    DB::table('group_accesses')->insert(['accessor_type' => 'user_group', 'accessor_id' => $team, 'target_type' => 'device_group', 'target_id' => $site]);

    // A user in a site group inherits that site's devices exactly as upstream does (ordinary member: no context).
    TenantContext::get()->deactivate();
    expect(Device::query()->visibleTo($w->uA2->fresh())->pluck('id')->all())->toContain($w->dA->id)
        ->and(TenantContext::get()->activateFor($w->uA2))->toBeFalse();
});

it('drives GroupList over real HTTP: create writes ownership, foreign ids and tampering are refused', function () {
    $w = giaWorld();
    $page = $this->actingAs($w->caA)->get(route('groups'))->assertOk();
    $snap = giaSnapshot((string) $page->getContent(), Livewire\GroupList::class);
    expect($snap)->not->toBeNull();

    // Create (devices): a sub-group of the tenant root, ownership in the same request.
    $open = giaNext(giaLivewire($snap, [['create', ['devices']]])->assertOk());
    giaLivewire($open, [['save']], ['name' => 'HTTP site'])->assertOk();
    $g = giaRoot(fn () => DeviceGroup::where('name', 'HTTP site')->firstOrFail());
    expect((int) giaOwner('device', $g->id)->tenant_id)->toBe($w->ta->id)
        ->and((int) giaOwner('device', $g->id)->parent_id)->toBe((int) $w->ta->root_device_group_id);

    // Create (users) with grants to a foreign and an own folder: clamped to the tenant.
    $openU = giaNext(giaLivewire($snap, [['create', ['users']]])->assertOk());
    giaLivewire($openU, [['save']], ['name' => 'HTTP team', 'device_group_ids' => [(string) $w->dgB->id, (string) $g->id, (string) $w->dgX->id],
        'accessor_group_ids' => [(string) $w->ugB->id]])->assertOk();
    $ug = giaRoot(fn () => UserGroup::where('name', 'HTTP team')->firstOrFail());
    expect(giaRoot(fn () => $ug->deviceGroups()->pluck('device_groups.id')->all()))->toBe([$g->id])
        ->and((int) giaOwner('user', $ug->id)->tenant_id)->toBe($w->ta->id);

    // Locked identity properties.
    giaLivewire($snap, [['save']], ['editing' => $w->dgB->id, 'name' => 'pwn'])->assertForbidden();
    giaLivewire($snap, [['save']], ['modalType' => 'users'])->assertForbidden();
    // Foreign or untenanted ids: not found; root: locked.
    giaLivewire($snap, [['edit', ['devices', $w->dgB->id]]])->assertNotFound();
    giaLivewire($snap, [['deleteGroup', ['devices', $w->dgX->id]]])->assertNotFound();
    giaLivewire($snap, [['deleteGroup', ['users', $w->ugB->id]]])->assertNotFound();
    giaLivewire($snap, [['deleteGroup', ['devices', $w->ta->root_device_group_id]]])->assertStatus(409);
    // Renaming the root away: 409; its note: fine.
    $edit = giaNext(giaLivewire($snap, [['edit', ['devices', $w->ta->root_device_group_id]]])->assertOk());
    giaLivewire($edit, [['save']], ['name' => 'Renamed away'])->assertStatus(409);
    giaLivewire($edit, [['save']], ['note' => 'root note'])->assertOk();
    expect(giaRoot(fn () => DeviceGroup::find($w->ta->root_device_group_id)))->name->toBe('Acme Pty devices')->note->toBe('root note');

    // Delete own sub-group: fine, and its devices land in the parent.
    giaRoot(fn () => $w->dA2->update(['device_group_id' => $g->id]));
    giaLivewire($snap, [['deleteGroup', ['devices', $g->id]]])->assertOk();
    expect($w->dA2->fresh()->device_group_id)->toBe($w->ta->root_device_group_id);

    expect(giaRoot(fn () => [DeviceGroup::find($w->dgB->id)?->name, DeviceGroup::find($w->dgX->id)?->name]))->toBe(['Bravo Ltd devices', 'Global folder']);
});

it('drives the tree page over real HTTP and refuses tampered ids', function () {
    $w = giaWorld();
    $page = $this->actingAs($w->caA)->get(route('gia.tenant-groups'))->assertOk()->assertSee('Acme Pty devices')->assertSee('Acme site 2');
    $snap = giaSnapshot((string) $page->getContent(), Livewire\GiaTenantGroups::class);

    $form = giaNext(giaLivewire($snap, [['startCreate', [$w->dgA2->id]]])->assertOk());
    giaLivewire($form, [['submit']], ['name' => 'Tree child'])->assertOk();
    $child = giaRoot(fn () => DeviceGroup::where('name', 'Tree child')->firstOrFail());
    expect((int) giaOwner('device', $child->id)->parent_id)->toBe($w->dgA2->id);

    // Posting a foreign parent / target straight into the form: refused, nothing written.
    giaLivewire($form, [['submit']], ['name' => 'Into B', 'parentId' => $w->dgB->id])->assertForbidden();
    $move = giaNext(giaLivewire($snap, [['startMove', [$child->id]]])->assertOk());
    giaLivewire($move, [['submit']], ['parentId' => $w->dgX->id])->assertForbidden();
    giaLivewire($snap, [['startRename', [$w->dgB->id]]])->assertNotFound();
    giaLivewire($snap, [['deleteGroup', [$w->dgB->id]]])->assertNotFound();
    $md = giaNext(giaLivewire($snap, [['startMoveDevice']])->assertOk());
    giaLivewire($md, [['submit']], ['memberId' => $w->dB->id, 'parentId' => $w->dgA2->id])->assertNotFound();
    giaLivewire($md, [['submit']], ['memberId' => $w->dA->id, 'parentId' => $w->dgB->id])->assertForbidden();
    giaLivewire($md, [['submit']], ['memberId' => $w->dA->id, 'parentId' => $child->id])->assertOk();
    expect($w->dA->fresh()->device_group_id)->toBe($child->id)
        ->and(giaRoot(fn () => DeviceGroup::where('name', 'Into B')->exists()))->toBeFalse();

    // A cycle or too-deep move is a message, not a change.
    $cyc = giaNext(giaLivewire($snap, [['startMove', [$w->dgA2->id]]])->assertOk());
    $r = giaLivewire($cyc, [['submit']], ['parentId' => $child->id])->assertOk();
    expect((int) giaOwner('device', $w->dgA2->id)->parent_id ?: (int) $w->ta->root_device_group_id)->toBe((int) $w->ta->root_device_group_id)
        ->and(giaNext($r)['data']['error'])->toBe(__('gia_tenants.err_cycle'));

    // Other tenants, super-admins and ordinary users never get the tree page.
    $this->actingAs($w->caB)->get(route('gia.tenant-groups'))->assertOk()->assertDontSee('Tree child')->assertDontSee('Acme');
    $this->actingAs($w->admin)->get(route('gia.tenant-groups'))->assertNotFound();
    $this->actingAs($w->plain)->get(route('gia.tenant-groups'))->assertNotFound();
});

it('leaks no foreign or untenanted group in any group list or picker', function () {
    $w = giaWorld();
    giaActAs($w->caA);
    $site = TenantGroups::create('device', (int) $w->ta->root_device_group_id, 'Acme North');
    TenantContext::get()->deactivate();
    giaActAs($w->caB);
    TenantGroups::create('device', (int) $w->tb->root_device_group_id, 'Bravo secret site');
    TenantGroups::create('user', (int) $w->tb->root_user_group_id, 'Bravo secret team');
    TenantContext::get()->deactivate();

    $foreign = ['Bravo Ltd devices', 'Bravo Ltd users', 'Bravo secret site', 'Bravo secret team', 'Global folder'];
    $this->actingAs($w->caA);
    foreach ([route('groups'), route('gia.tenant-groups'), route('devices'), route('users'), route('mgmt.packages'), route('address-books'), route('gia.my-tenant')] as $url) {
        $body = (string) $this->get($url)->assertOk()->getContent();
        foreach ($foreign as $f) {
            expect(str_contains($body, $f))->toBeFalse("{$url} shows {$f}");
        }
    }
    // Pickers inside modals.
    giaActAs($w->caA);
    $html = [
        LW::test(Livewire\GroupList::class)->call('create', 'users')->html(),
        LW::test(Livewire\GroupList::class)->call('edit', 'users', $w->ta->root_user_group_id)->html(),
        LW::test(Livewire\GroupList::class)->call('edit', 'devices', $site)->html(),
        LW::test(Livewire\UserList::class)->call('create')->html(),
        LW::test(Livewire\DeviceList::class)->call('create')->html(),
        LW::test(Livewire\DeviceList::class)->call('openGroupPicker')->html(),
        LW::test(Livewire\GiaTenantGroups::class)->call('startMove', $site)->html(),
        LW::test(Livewire\GiaTenantGroups::class)->call('startMoveDevice')->html(),
        LW::test(Livewire\GiaTenantGroups::class)->call('setTab', 'user')->call('startMoveUser')->html(),
    ];
    foreach ($html as $i => $h) {
        foreach (array_merge($foreign, ['BRAVO-PC-1', 'GLOBAL-PC-1', 'bravo-bob', 'global-xavier', 'root-admin']) as $f) {
            expect(str_contains($h, $f))->toBeFalse("picker {$i} shows {$f}");
        }
    }
    expect($html[0])->toContain('Acme North');

    // The super-admin sees every tenant's tree on the Tenants page.
    TenantContext::get()->deactivate();
    LW::actingAs($w->admin)->test(Livewire\GiaTenants::class)->call('showTree', $w->tb->id)
        ->assertSee('Bravo secret site')->assertSee('Bravo secret team')->assertDontSee('Acme North');
    LW::actingAs($w->admin)->test(Livewire\GiaTenants::class)->call('showTree', $w->ta->id)->assertSee('Acme North');
});

it('keeps group writes out of the API for tenant tokens and lets the super-admin API work as before', function () {
    $w = giaWorld();
    [, $plainCa] = ApiToken::issue($w->caA, 'ca', ['group' => 'rw']);
    // Refused (401 by upstream's token guard, whose computed `token` level is none, or 403 by GiaTenantGate).
    expect($this->postJson('/api/v1/device-groups', ['name' => 'via api'], ['Authorization' => 'Bearer '.$plainCa])->getStatusCode())->toBeIn([401, 403])
        ->and($this->deleteJson('/api/v1/device-groups/'.$w->dgA2->id, [], ['Authorization' => 'Bearer '.$plainCa])->getStatusCode())->toBeIn([401, 403]);
    expect(DeviceGroup::where('name', 'via api')->exists())->toBeFalse()->and(DeviceGroup::find($w->dgA2->id))->not->toBeNull();

    giaActAs($w->caA);
    $site = TenantGroups::create('device', (int) $w->ta->root_device_group_id, 'API site');
    TenantContext::get()->deactivate();
    [, $plainAdmin] = ApiToken::issue($w->admin, 'adm', ['group' => 'rw']);
    $this->deleteJson('/api/v1/device-groups/'.$w->ta->root_device_group_id, [], ['Authorization' => 'Bearer '.$plainAdmin])->assertStatus(409);
    $this->deleteJson('/api/v1/device-groups/'.$site, [], ['Authorization' => 'Bearer '.$plainAdmin])->assertOk();
});
