<?php

// Modified by GIA Consulting: GIA RD multi-tenancy, direct URLs, web client by peer id, automation API.

use App\Models\ApiToken;
use App\Models\MgmtFile;
use App\Services\ServerLink;

require_once __DIR__.'/../../GiaTenants/helpers.php';

it('404s direct URLs to another tenant\'s or untenanted devices and users', function () {
    $w = giaWorld();
    $this->actingAs($w->caA);

    foreach ([$w->dB, $w->dX, $w->dX2] as $d) {
        $this->get(route('devices.show', $d->id))->assertNotFound();
        $this->get(route('mgmt.jobs.csv', $d->id))->assertNotFound();
    }
    foreach ([$w->uB, $w->uX, $w->admin, $w->caB, $w->plain] as $u) {
        $this->get(route('users.show', $u->id))->assertNotFound();
    }
    $this->get(route('devices.show', $w->dA2->id))->assertOk();
    $this->get(route('users.show', $w->caA->id))->assertOk();
    $this->get(route('mgmt.jobs.csv', $w->dA->id))->assertOk();

    // Address books: a deep link to B's book falls back to the client admin's own books.
    $this->get(route('address-books').'?selectedBookId='.$w->abB->id)->assertOk()->assertDontSee('bravo-shared-book')->assertDontSee('bravo-entry');

    // Groups (read-only list): only the tenant's groups.
    $this->get(route('groups'))->assertOk()->assertSee('Acme Pty devices')->assertSee('Acme site 2')
        ->assertDontSee('Bravo Ltd devices')->assertDontSee('Global folder');
});

it('refuses files pulled from another tenant\'s device', function () {
    $w = giaWorld();
    $f = MgmtFile::create(['direction' => 'pull', 'device_id' => $w->dB->id, 'filename' => 'b.txt', 'remote_path' => 'C:\\b.txt', 'size' => 1, 'sha256' => str_repeat('0', 64), 'storage_path' => '/tmp/none']);
    $this->actingAs($w->caA)->get(route('mgmt.files.download', $f->id))->assertNotFound();
});

it('opens the web client only for a tenant device, by peer id, on every web-client route', function () {
    config(['cortendesk.server_secret' => 'server-link-secret-for-tests', 'cortendesk.native_webclient' => true]);
    $w = giaWorld();
    $this->actingAs($w->caA);

    $ok = $this->get(route('webclient', ['id' => $w->dA->rustdesk_id]))->assertOk();
    // The signal ticket is bound to that one device (cdw2), not the any-device cdw1.
    preg_match('/signalToken: "([^"]*)"/', (string) $ok->getContent(), $m);
    expect($m[1] ?? '')->toStartWith('cdw2.')->toContain('.'.$w->dA->rustdesk_id.'.web-'.$w->caA->id.'.');
    $this->get(route('webclient', ['id' => ' 111 000 001 ']))->assertOk(); // spaces are ignored, as upstream does

    foreach ([$w->dB->rustdesk_id, $w->dX->rustdesk_id, $w->dX2->rustdesk_id, '', '999999999'] as $peer) {
        $this->get(route('webclient', ['id' => $peer]))->assertForbidden();
        $this->post(route('webclient.address-book-password'), ['id' => $peer, 'salt' => 'abc'])->assertForbidden();
    }
    $this->get(route('webclient'))->assertForbidden(); // no id = free-form "connect to any ID" box
    // A trashed tenant device is not reachable either.
    $w->dA2->delete();
    $this->get(route('webclient', ['id' => $w->dA2->rustdesk_id]))->assertForbidden();

    // The static web client's bootstrap script is allowlisted (it carries no device data).
    $this->get('/webclient-config/index.js')->assertOk();

    // Super-admins and ordinary users: unchanged, any-device ticket.
    $admin = $this->actingAs($w->admin)->get(route('webclient', ['id' => $w->dB->rustdesk_id]))->assertOk();
    expect((string) $admin->getContent())->toContain('"cdw1.');
    $this->actingAs($w->plain)->get(route('webclient'))->assertOk();
    expect(ServerLink::configured())->toBeTrue();
});

it('refuses the automation API to a client admin\'s token and leaves super-admin tokens alone', function () {
    $w = giaWorld();
    // Tokens created while the account was something else must not survive an appointment.
    [, $plainA] = ApiToken::issue($w->admin, 'a', ['device' => 'rw', 'user' => 'rw', 'group' => 'rw', 'audit' => 'r']);
    $tok = ApiToken::query()->latest('id')->first();
    $tok->forceFill(['user_id' => $w->caA->id])->save();

    foreach (['/api/v1/devices', '/api/v1/users', '/api/v1/device-groups', '/api/v1/audits/console', '/api/v1/devices/'.$w->dA->id] as $uri) {
        // Refused twice over: upstream's guard (a client admin's computed `token` level is none: 401)
        // and GiaTenantGate on the api group (403).
        $r = $this->getJson($uri, ['Authorization' => 'Bearer '.$plainA]);
        expect($r->getStatusCode())->toBeIn([401, 403]);
        $r->assertDontSee('111000001')->assertDontSee('acme-alice');
    }
    expect($this->postJson('/api/v1/devices/'.$w->dB->id.'/disable', [], ['Authorization' => 'Bearer '.$plainA])->getStatusCode())->toBeIn([401, 403]);
    expect($w->dB->fresh()->trashed())->toBeFalse();

    [, $plainAdmin] = ApiToken::issue($w->admin, 'b', ['device' => 'rw', 'group' => 'rw']);
    $this->getJson('/api/v1/devices', ['Authorization' => 'Bearer '.$plainAdmin])->assertOk()->assertSee('222000001');

    // Tenant root groups cannot be deleted through the API (members would be silently orphaned).
    $this->deleteJson('/api/v1/device-groups/'.$w->ta->root_device_group_id, [], ['Authorization' => 'Bearer '.$plainAdmin])->assertStatus(409);
    expect(\App\Models\DeviceGroup::find($w->ta->root_device_group_id))->not->toBeNull();
    $this->deleteJson('/api/v1/device-groups/'.$w->dgX->id, [], ['Authorization' => 'Bearer '.$plainAdmin])->assertOk();
});

it('keeps the client admin\'s RustDesk-client view to its tenant groups', function () {
    $w = giaWorld();
    expect($w->caA->accessibleDeviceGroupIds())->toEqualCanonicalizing([$w->ta->root_device_group_id, $w->dgA2->id])
        ->and($w->caA->consoleAllows('setting'))->toBeFalse()
        ->and($w->caA->consoleAllows('token'))->toBeFalse()
        ->and($w->caA->consoleAllows('strategy'))->toBeFalse()
        ->and($w->caA->consoleAllows('user', 'rw'))->toBeTrue()
        ->and($w->caA->consoleAllows('group', 'rw'))->toBeTrue() // phase 2: tenant-scoped group management
        ->and($w->caA->consoleLevel('device'))->toBe('rw');
    // A super-admin is never a client admin, even if a row says so.
    DB::table('gia_tenant_admins')->insert(['user_id' => $w->admin->id, 'tenant_id' => $w->ta->id, 'created_at' => now(), 'updated_at' => now()]);
    expect($w->admin->fresh()->consoleAllows('setting', 'rw'))->toBeTrue();
    $this->actingAs($w->admin->fresh())->get(route('settings'))->assertOk();
});
