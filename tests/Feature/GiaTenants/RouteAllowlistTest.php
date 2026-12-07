<?php

// Modified by GIA Consulting: GIA RD multi-tenancy, route allowlist (enumerated from the router, so new routes fail closed).

use App\Http\Middleware\GiaTenantGate;
use Illuminate\Routing\Route as RouteObject;
use Illuminate\Support\Facades\Route;

require_once __DIR__.'/../../GiaTenants/helpers.php';

/** Fill a route's parameters with harmless values. */
function giaUri(RouteObject $route): string
{
    return '/'.ltrim(preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => match ($m[1]) {
        'device', 'user', 'file', 'download' => '999999',
        'job' => str_repeat('A', 26),
        'name' => 'x.zip',
        default => 'x',
    }, $route->uri()), '/');
}

it('lists only routes that exist', function () {
    $names = collect(Route::getRoutes()->getRoutes())->map->getName()->filter()->all();
    foreach (GiaTenantGate::ROUTES as $name) {
        expect(in_array($name, $names, true))->toBeTrue("allowlisted route {$name} does not exist");
    }
});

it('refuses a client admin every web route that is not on the allowlist, by enumerating the router', function () {
    $w = giaWorld();
    $this->actingAs($w->caA);

    $checked = 0;
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! in_array('web', $route->gatherMiddleware(), true)) {
            continue;
        }
        $name = (string) $route->getName();
        $allowed = $name !== '' ? in_array($name, GiaTenantGate::ROUTES, true) : in_array($route->uri(), GiaTenantGate::PATHS, true);
        if ($allowed) {
            continue;
        }
        foreach ($route->methods() as $method) {
            if ($method === 'HEAD') {
                continue;
            }
            $response = $this->call($method, giaUri($route));
            expect($response->getStatusCode())->toBe(403, "{$method} {$route->uri()} ({$name}) gave {$response->getStatusCode()}");
            giaAssertNoSecrets($response);
            $checked++;
        }
    }
    expect($checked)->toBeGreaterThan(25);
});

it('fails closed for a route added later', function () {
    Route::middleware(['web', 'auth'])->get('/gia-test-new-admin-thing', fn () => 'new thing')->name('gia-test.new');
    Route::middleware(['web', 'auth'])->get('/gia-test-unnamed', fn () => 'unnamed');
    $w = giaWorld();

    $this->actingAs($w->caA)->get('/gia-test-new-admin-thing')->assertForbidden();
    $this->actingAs($w->caA)->get('/gia-test-unnamed')->assertForbidden();
    $this->actingAs($w->admin)->get('/gia-test-new-admin-thing')->assertOk()->assertSee('new thing');
    $this->actingAs($w->plain)->get('/gia-test-unnamed')->assertOk();
});

it('serves the allowlisted pages to a client admin without leaking secrets or other tenants', function () {
    $w = giaWorld();
    $this->actingAs($w->caA);

    foreach (['overview', 'account', 'account.two-factor', 'devices', 'users', 'address-books', 'groups', 'logs.connections',
        'logs.file-transfers', 'logs.alarms', 'logs.logins', 'logs.console', 'downloads.index', 'mgmt.jobs', 'mgmt.packages',
        'mgmt.scripts', 'gia.my-tenant'] as $name) {
        $r = $this->get(route($name));
        expect($r->getStatusCode())->toBe(200, "{$name} gave {$r->getStatusCode()}");
        giaAssertNoSecrets($r);
        foreach (['BRAVO-PC-1', 'GLOBAL-PC-1', 'bravo-bob', 'global-xavier', 'root-admin', 'Bravo Ltd', 'bravo-peer', 'global-peer', 'bravo-shared-book', 'ca-bravo'] as $foreign) {
            expect(str_contains((string) $r->getContent(), $foreign))->toBeFalse("{$name} shows {$foreign}");
        }
    }

    $this->get(route('devices.show', $w->dA->id))->assertOk()->assertSee('ACME-PC-1');
    $this->get(route('users.show', $w->uA->id))->assertOk()->assertSee('acme-alice');
    $this->get(route('devices'))->assertSee('ACME-PC-1')->assertSee('ACME-PC-2');
    $this->get(route('users'))->assertSee('acme-alice')->assertSee('acme-andy');
    $this->get(route('overview'))->assertSee('Acme Pty'); // the tenant badge
});

it('leaves super-admins and ordinary users on their usual routes', function () {
    $w = giaWorld();

    foreach (['settings', 'roles', 'strategies', 'client-downloads', 'diagnostics', 'mgmt.settings', 'mgmt.alerts', 'gia.tenants', 'users', 'groups'] as $name) {
        $this->actingAs($w->admin)->get(route($name))->assertOk();
    }
    $page = $this->actingAs($w->admin)->get(route('devices'));
    foreach (['ACME-PC-1', 'BRAVO-PC-1', 'GLOBAL-PC-1'] as $host) {
        $page->assertSee($host);
    }
    $this->actingAs($w->admin)->get(route('overview'))->assertSee('gia-nav-tenants', false)->assertDontSee('gia-tenant-badge', false);

    // An ordinary (no-role) user: the upstream baseline, nothing more.
    $this->actingAs($w->plain)->get(route('devices'))->assertOk()->assertSee('GLOBAL-PC-1')->assertDontSee('ACME-PC-1');
    $this->actingAs($w->plain)->get(route('users'))->assertRedirect(route('overview'));
    $this->actingAs($w->plain)->get(route('gia.tenants'))->assertRedirect(route('overview'));
    $this->actingAs($w->plain)->get(route('gia.my-tenant'))->assertNotFound();
    $this->actingAs($w->plain)->get(route('overview'))->assertDontSee('gia-nav-tenants', false)->assertDontSee('gia-tenant-badge', false);
    expect($w->plain->consoleAllows('user'))->toBeFalse()
        ->and($w->plain->consoleAllows('device', 'rw'))->toBeTrue()
        ->and($w->plain->accessibleDeviceGroupIds())->toBe([]);
});

it('never returns a secret or another tenant\'s rows from any Livewire round-trip on the allowed pages', function () {
    $w = giaWorld();
    $this->actingAs($w->caA);
    $n = 0;
    foreach ([route('overview'), route('account'), route('devices'), route('devices.show', $w->dA->id), route('users'), route('users.show', $w->uA->id),
        route('address-books'), route('groups'), route('logs.connections'), route('logs.file-transfers'), route('logs.alarms'), route('logs.logins'),
        route('logs.console'), route('mgmt.jobs'), route('mgmt.packages'), route('mgmt.scripts')] as $url) {
        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $this->get($url)->getContent(), $m);
        foreach ($m[1] as $raw) {
            $r = giaLivewire(json_decode(html_entity_decode($raw, ENT_QUOTES), true), [['$refresh']]);
            $r->assertOk();
            giaAssertNoSecrets($r);
            foreach (['BRAVO-PC-1', 'GLOBAL-PC-1', 'bravo-bob', 'root-admin', 'ca-bravo'] as $foreign) {
                expect(str_contains((string) $r->getContent(), $foreign))->toBeFalse("{$url} round-trip shows {$foreign}");
            }
            $n++;
        }
    }
    expect($n)->toBeGreaterThan(15);
});
