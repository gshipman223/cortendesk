<?php

// Modified by GIA Consulting: post-deploy smoke test for GIA RD multi-tenancy phases 2 (sub-groups) and 3 (tenant roles).
//
//   docker cp gia/deploy/tenant-smoke-p23.php <container>:/tmp/ && docker exec -u www-data -w /app <container> php /tmp/tenant-smoke-p23.php
//
// Creates THROWAWAY tenants, client admin, members, a role holder, devices, sub-groups and roles (names prefixed
// "zz-smoke23-"), drives real GET requests through the HTTP kernel as each of them, exercises the sub-group and
// role services inside a tenant session, checks isolation and the role caps, then deletes everything it created.
// Prints only PASS/FAIL lines and counts: never settings, secrets or other rows.

use App\Models\Device;
use App\Models\GiaTenant;
use App\Models\User;
use App\Services\Mgmt\Access;
use App\Services\Tenants\TenantContext;
use App\Services\Tenants\TenantGroups;
use App\Services\Tenants\TenantManager;
use App\Services\Tenants\TenantRoles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$http = $app->make(Illuminate\Contracts\Http\Kernel::class);

$fail = 0;
$check = function (string $label, bool $ok) use (&$fail) {
    echo ($ok ? 'PASS ' : 'FAIL ').$label.PHP_EOL;
    $fail += $ok ? 0 : 1;
};
$get = function (User $as, string $uri) use ($http) {
    Auth::guard('web')->setUser($as->fresh());
    $req = Request::create($uri, 'GET');
    $res = $http->handle($req);
    $http->terminate($req, $res);
    Auth::guard('web')->forgetUser();
    TenantContext::get()->deactivate();
    Access::flush();

    return [$res->getStatusCode(), (string) $res->getContent()];
};
/** Run $fn inside $user's tenant session (what GiaTenantGate sets up); returns 'ok', the HTTP status, or 'rule'. */
$as = function (User $user, callable $fn): string {
    $ctx = TenantContext::get();
    $ctx->deactivate();
    Access::flush();
    Auth::guard('web')->setUser($user->fresh());
    try {
        if (! $ctx->activateFor($user->fresh())) {
            return 'inactive';
        }
        DB::transaction(fn () => $fn($ctx));

        return 'ok';
    } catch (HttpException $e) {
        return (string) $e->getStatusCode();
    } catch (InvalidArgumentException) {
        return 'rule';
    } finally {
        $ctx->deactivate();
        Auth::guard('web')->forgetUser();
        Access::flush();
    }
};

$tag = 'zz-smoke23-'.bin2hex(random_bytes(3));
$created = ['users' => [], 'devices' => [], 'tenants' => []];
try {
    $check('phase 3 tables present', Schema::hasTable('gia_tenant_roles') && Schema::hasTable('gia_tenant_role_users'));
    $admin = User::where('is_admin', true)->where('is_active', true)->orderBy('id')->first();
    $check('a super-admin exists', $admin !== null);
    if ($admin === null || ! Schema::hasTable('gia_tenant_roles')) {
        exit(1);
    }

    $ta = TenantManager::create($admin, $tag.'-a');
    $tb = TenantManager::create($admin, $tag.'-b');
    $created['tenants'] = [$ta->id, $tb->id];
    $ca = TenantManager::appointNew($admin, $ta, ['username' => $tag.'-ca', 'password' => bin2hex(random_bytes(12))]);
    $caB = TenantManager::appointNew($admin, $tb, ['username' => $tag.'-cab', 'password' => bin2hex(random_bytes(12))]);
    $mk = function (string $name, int $group) {
        $u = User::create(['username' => $name, 'password' => bin2hex(random_bytes(12))]);
        $u->groups()->attach($group);

        return $u;
    };
    $tech = $mk($tag.'-tech', $ta->root_user_group_id);
    $member = $mk($tag.'-member', $ta->root_user_group_id);
    $ub = $mk($tag.'-ub', $tb->root_user_group_id);
    $created['users'] = [$ca->id, $caB->id, $tech->id, $member->id, $ub->id];
    $dev = fn (int $g) => Device::create(['rustdesk_id' => '9'.random_int(10000000, 99999999), 'uuid' => '', 'hostname' => $tag.'-'.bin2hex(random_bytes(2)), 'status' => 'active', 'device_group_id' => $g]);
    $daRoot = $dev($ta->root_device_group_id);
    $daSite = $dev($ta->root_device_group_id);
    $db = $dev($tb->root_device_group_id);
    $created['devices'] = [$daRoot->id, $daSite->id, $db->id];

    // ------------------------------------------------------------ phase 2: sub-groups
    $ids = [];
    $r = $as($ca, function () use ($ta, $tag, &$ids, $daSite) {
        $ids['north'] = TenantGroups::create('device', (int) $ta->root_device_group_id, $tag.'-north');
        $ids['floor'] = TenantGroups::create('device', $ids['north'], $tag.'-floor');
        $ids['team'] = TenantGroups::create('user', (int) $ta->root_user_group_id, $tag.'-team');
        TenantGroups::moveDevice($daSite->id, $ids['floor']);
    });
    $check('client admin: nested sub-groups created, device moved within tenant', $r === 'ok');
    $own = DB::table('gia_tenant_device_groups')->where('device_group_id', $ids['floor'] ?? 0)->first();
    $check('sub-group ownership row: same tenant, parent set', $own !== null && (int) $own->tenant_id === $ta->id && (int) $own->parent_id === ($ids['north'] ?? -1));
    $r = $as($caB, function () use ($tb, $tag, &$ids) {
        $ids['bsite'] = TenantGroups::create('device', (int) $tb->root_device_group_id, $tag.'-bsite');
    });
    $check('other tenant: its own sub-group created', $r === 'ok');

    $check('cross-tenant parent refused (403)', $as($ca, fn () => TenantGroups::create('device', $ids['bsite'], 'x')) === '403');
    $check('untenanted parent refused (403)', $as($ca, fn () => TenantGroups::create('device', (int) (DB::table('device_groups')->whereNotIn('id', DB::table('gia_tenant_device_groups')->select('device_group_id'))->value('id') ?? 0), 'x')) === '403');
    $check('cycle refused', $as($ca, fn () => TenantGroups::move('device', $ids['north'], $ids['floor'])) === 'rule');
    $check('depth cap enforced', $as($ca, function () use ($ids) {
        $p = $ids['floor'];
        for ($i = 0; $i < 10; $i++) {
            $p = TenantGroups::create('device', $p, 'deep');
        }
    }) === 'rule');
    $check('root group delete refused (409)', $as($ca, fn () => TenantGroups::delete('device', (int) $ta->root_device_group_id)) === '409');
    $check('root group rename refused (409)', $as($ca, fn () => TenantGroups::rename('device', (int) $ta->root_device_group_id, 'x')) === '409');
    $check('group row without ownership refused by the write guard', $as($ca, fn () => DB::table('device_groups')->insert(['name' => $tag.'-orphan'])) === '403');
    $check('moving another tenant\'s device refused (404)', $as($ca, fn () => TenantGroups::moveDevice($db->id, $ids['north'])) === '404');
    $check('moving a device out to another tenant refused (403)', $as($ca, fn () => TenantGroups::moveDevice($daSite->id, $ids['bsite'])) === '403');
    $check('moving another tenant\'s user refused (403)', $as($ca, fn () => TenantGroups::moveUser($ub->id, $ids['team'])) === '403');
    $check('moving a member within the tenant works', $as($ca, fn () => TenantGroups::moveUser($member->id, $ids['team'])) === 'ok');

    [$s, $body] = $get($ca, '/my-tenant/groups');
    $check('client admin: tree page 200, own sub-groups shown, other tenant\'s hidden', $s === 200 && str_contains($body, $tag.'-floor') && ! str_contains($body, $tag.'-bsite'));
    [$s, $body] = $get($ca, '/groups');
    $check('client admin: /groups shows own sub-groups only', $s === 200 && str_contains($body, $tag.'-north') && ! str_contains($body, $tag.'-bsite') && ! str_contains($body, $tag.'-b devices'));
    [$s, $body] = $get($caB, '/my-tenant/groups');
    $check('other client admin: tree page shows nothing of tenant A', $s === 200 && ! str_contains($body, $tag.'-north'));

    // ------------------------------------------------------------ phase 3: tenant roles
    $check('role with settings rights refused at save', $as($ca, fn () => TenantRoles::save(null, $tag.'-evil', null, ['setting' => 'rw'], [])) === 'rule');
    $check('role with API-token rights refused at save', $as($ca, fn () => TenantRoles::save(null, $tag.'-evil', null, ['token' => 'r'], [])) === 'rule');
    $roleId = 0;
    $r = $as($ca, function () use (&$roleId, $tag, $tech, $ids) {
        $roleId = TenantRoles::save(null, $tag.'-site-tech', null, ['device' => 'r', 'group' => 'r'], ['manage' => 'operator']);
        TenantRoles::assign($tech->id, $roleId, $ids['north']);
    });
    $check('client admin: role created and assigned with a sub-group scope', $r === 'ok' && $roleId > 0);
    $check('assigning to another tenant\'s user refused (403)', $as($ca, fn () => TenantRoles::assign($ub->id, $roleId)) === '403');
    $check('assigning to itself refused (403)', $as($ca, fn () => TenantRoles::assign($ca->id, $roleId)) === '403');
    $check('assigning to the super-admin refused (403)', $as($ca, fn () => TenantRoles::assign($admin->id, $roleId)) === '403');
    $check('other tenant cannot use the role (404)', $as($caB, fn () => TenantRoles::assign($ub->id, $roleId)) === '404');
    $check('deleting a role in use refused', $as($ca, fn () => TenantRoles::delete($roleId)) === 'rule');
    $check('role holder cannot manage roles (403)', $as($tech, fn () => TenantRoles::save(null, 'x', null, [], [])) === '403');
    $check('role holder cannot rewrite its role row (403)', $as($tech, fn () => DB::table('gia_tenant_role_users')->where('user_id', $tech->id)->update(['scope_device_group_id' => null])) === '403');

    // Tamper with the stored role: evaluation still clamps.
    DB::table('gia_tenant_roles')->where('id', $roleId)->update(['console_levels' => json_encode(['setting' => 'rw', 'token' => 'rw', 'strategy' => 'rw', 'device' => 'r', 'group' => 'r']), 'mgmt_levels' => json_encode(['manage' => 'operator', 'scripts' => 'superadmin'])]);
    TenantContext::get()->deactivate();
    $t = $tech->fresh();
    $check('tampered role: settings/tokens/strategies still none', ! $t->consoleAllows('setting') && ! $t->consoleAllows('token') && ! $t->consoleAllows('strategy'));
    $check('role mgmt levels capped (manage operator, bogus scripts none)', Access::level($t, 'manage') === 'operator' && Access::level($t, 'scripts') === 'none');
    TenantContext::get()->deactivate();
    Access::flush();

    [$s, $body] = $get($tech, '/devices');
    $check('role holder: /devices 200, only its scope subtree', $s === 200 && str_contains($body, $daSite->hostname) && ! str_contains($body, $daRoot->hostname) && ! str_contains($body, $db->hostname));
    [$s] = $get($tech, '/devices/'.$daRoot->id);
    $check('role holder: tenant device outside its scope 404', $s === 404);
    [$s] = $get($tech, '/devices/'.$db->id);
    $check('role holder: other tenant device 404', $s === 404);
    [$s] = $get($tech, '/webclient?id='.$daSite->rustdesk_id);
    $check('role holder: web client for a scoped device 200', $s === 200);
    foreach ([$daRoot->rustdesk_id, $db->rustdesk_id] as $peer) {
        [$s] = $get($tech, '/webclient?id='.$peer);
        $check('role holder: web client outside scope/tenant 403', $s === 403);
    }
    foreach (['/settings', '/roles', '/strategies', '/client-downloads', '/diagnostics', '/mgmt/settings', '/mgmt/alerts', '/tenants', '/my-tenant/roles', '/users', '/logs/console'] as $uri) {
        [$s] = $get($tech, $uri);
        $check("role holder: {$uri} 403", $s === 403);
    }
    $secrets = array_filter(DB::table('settings')->whereIn('key', ['smtp_password', 'smtp_username', 'smtp_host', 'oidc_client_secret', 'backup_ftp_password', 'apprise_urls'])
        ->pluck('value')->map(fn ($v) => (string) $v)->all(), fn ($v) => strlen($v) >= 6);
    $leak = false;
    foreach (['/', '/devices', '/groups', '/my-tenant', '/my-tenant/groups', '/account', '/mgmt/jobs'] as $uri) {
        [$s, $body] = $get($tech, $uri);
        $check("role holder: {$uri} 200", $s === 200);
        $leak = $leak || str_contains($body, $tag.'-bsite') || str_contains($body, $db->hostname);
        foreach ($secrets as $v) {
            $leak = $leak || str_contains($body, $v);
        }
    }
    $check('no secret or other-tenant row in any role-holder page ('.count($secrets).' secrets checked)', ! $leak);
    [$s, $body] = $get($ca, '/my-tenant/roles');
    $check('client admin: roles page 200 with its role', $s === 200 && str_contains($body, $tag.'-site-tech'));
    [$s, $body] = $get($caB, '/my-tenant/roles');
    $check('other client admin: roles page does not show tenant A\'s role', $s === 200 && ! str_contains($body, $tag.'-site-tech'));

    // Super-admin and ordinary users: unchanged.
    [$s, $body] = $get($admin, '/devices');
    $check('super-admin: /devices lists both tenants', $s === 200 && str_contains($body, $daRoot->hostname) && str_contains($body, $db->hostname));
    [$s] = $get($admin, '/tenants');
    $check('super-admin: /tenants 200', $s === 200);
    [$s] = $get($admin, '/settings');
    $check('super-admin: /settings 200', $s === 200);
    [$s] = $get($member, '/my-tenant/groups');
    $check('ordinary member (no role): tree page 404, upstream rights only', $s === 404 && ! TenantContext::get()->activateFor($member->fresh()));
    TenantContext::get()->deactivate();
} finally {
    TenantContext::get()->deactivate();
    Auth::guard('web')->forgetUser();
    $tids = $created['tenants'];
    DB::table('gia_tenant_role_users')->whereIn('tenant_id', $tids ?: [0])->delete();
    DB::table('gia_tenant_roles')->whereIn('tenant_id', $tids ?: [0])->delete();
    DB::table('devices')->whereIn('id', $created['devices'] ?: [0])->delete();
    DB::table('users')->whereIn('id', $created['users'] ?: [0])->delete();
    $dgs = DB::table('gia_tenant_device_groups')->whereIn('tenant_id', $tids ?: [0])->pluck('device_group_id')->all();
    $ugs = DB::table('gia_tenant_user_groups')->whereIn('tenant_id', $tids ?: [0])->pluck('user_group_id')->all();
    foreach (GiaTenant::whereIn('id', $tids ?: [0])->get() as $t) {
        $t->delete(); // ownership + admin rows cascade
    }
    DB::table('device_groups')->whereIn('id', $dgs ?: [0])->delete();
    DB::table('user_groups')->whereIn('id', $ugs ?: [0])->delete();
    DB::table('console_audits')->where(fn ($q) => $q->where('summary', 'like', '%'.$tag.'%')->orWhere('username', 'like', $tag.'%'))->delete();
    $left = DB::table('users')->where('username', 'like', $tag.'%')->count() + DB::table('devices')->where('hostname', 'like', $tag.'%')->count()
        + DB::table('gia_tenants')->where('slug', 'like', $tag.'%')->count()
        + DB::table('device_groups')->where('name', 'like', $tag.'%')->orWhere('note', 'like', '%'.$tag.'%')->count()
        + DB::table('user_groups')->where('name', 'like', $tag.'%')->orWhere('note', 'like', '%'.$tag.'%')->count()
        + DB::table('gia_tenant_roles')->where('name', 'like', $tag.'%')->count()
        + DB::table('console_audits')->where('username', 'like', $tag.'%')->count();
    $check('cleanup left nothing behind', $left === 0);
}
echo $fail === 0 ? "SMOKE OK\n" : "SMOKE FAILED ({$fail})\n";
exit($fail === 0 ? 0 : 1);
