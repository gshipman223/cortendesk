<?php

// Modified by GIA Consulting: post-deploy smoke test for GIA RD multi-tenancy (docs/gia/TENANTS.md).
//
//   docker cp gia/deploy/tenant-smoke.php <container>:/tmp/ && docker exec -u www-data -w /app <container> php /tmp/tenant-smoke.php
//
// Creates a THROWAWAY pair of tenants, client admins and devices (names prefixed "zz-smoke-"), drives
// real requests through the HTTP kernel as the client admin, checks isolation, then deletes everything
// it created. Prints only PASS/FAIL lines and counts: never settings, secrets or other rows.
// Not for production use without a reason: it writes (and removes) rows.

use App\Models\Device;
use App\Models\GiaTenant;
use App\Models\User;
use App\Services\Tenants\TenantContext;
use App\Services\Tenants\TenantManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$http = $app->make(Illuminate\Contracts\Http\Kernel::class);

$fail = 0;
$check = function (string $label, bool $ok) use (&$fail) {
    echo ($ok ? 'PASS ' : 'FAIL ').$label.PHP_EOL;
    $fail += $ok ? 0 : 1;
};
$get = function (User $as, string $uri) use ($http, $app) {
    Auth::guard('web')->setUser($as);
    $req = Request::create($uri, 'GET');
    $res = $http->handle($req);
    $http->terminate($req, $res);
    Auth::guard('web')->forgetUser();

    return [$res->getStatusCode(), (string) $res->getContent()];
};

$tag = 'zz-smoke-'.bin2hex(random_bytes(3));
$created = ['users' => [], 'devices' => [], 'tenants' => []];
try {
    $admin = User::where('is_admin', true)->where('is_active', true)->orderBy('id')->first();
    $check('a super-admin exists', $admin !== null);
    if ($admin === null) {
        exit(1);
    }

    $ta = TenantManager::create($admin, $tag.'-a');
    $tb = TenantManager::create($admin, $tag.'-b');
    $created['tenants'] = [$ta->id, $tb->id];
    $ca = TenantManager::appointNew($admin, $ta, ['username' => $tag.'-ca', 'password' => bin2hex(random_bytes(12))]);
    $ub = User::create(['username' => $tag.'-ub', 'password' => bin2hex(random_bytes(12))]);
    $ub->groups()->attach($tb->root_user_group_id);
    $created['users'] = [$ca->id, $ub->id];
    $mk = fn (string $rid, ?int $g) => Device::create(['rustdesk_id' => $rid, 'uuid' => '', 'hostname' => $tag.'-'.$rid, 'status' => 'active', 'device_group_id' => $g]);
    $da = $mk('9'.random_int(10000000, 99999999), $ta->root_device_group_id);
    $db = $mk('9'.random_int(10000000, 99999999), $tb->root_device_group_id);
    $created['devices'] = [$da->id, $db->id];
    $foreignPeer = Device::query()->whereNotIn('id', [$da->id])->value('rustdesk_id');

    $check('client admin is recognised', TenantContext::isClientAdmin($ca));
    $check('super-admin is not a client admin', ! TenantContext::isClientAdmin($admin));

    [$s, $body] = $get($ca, '/devices');
    $check('client admin: /devices 200', $s === 200);
    $check('client admin: own tenant device listed', str_contains($body, $da->hostname));
    $check('client admin: other tenant device not listed', ! str_contains($body, $db->hostname));
    [$s] = $get($ca, '/devices/'.$da->id);
    $check('client admin: own device detail 200', $s === 200);
    [$s] = $get($ca, '/devices/'.$db->id);
    $check('client admin: other tenant device detail 404', $s === 404);
    [$s] = $get($ca, '/users/'.$ub->id);
    $check('client admin: other tenant user 404', $s === 404);
    [$s] = $get($ca, '/users/'.$admin->id);
    $check('client admin: super-admin user 404', $s === 404);
    foreach (['/settings', '/roles', '/strategies', '/client-downloads', '/diagnostics', '/mgmt/settings', '/mgmt/alerts', '/tenants', '/setup'] as $uri) {
        [$s, $body] = $get($ca, $uri);
        $check("client admin: {$uri} 403", $s === 403);
    }
    [$s] = $get($ca, '/webclient?id='.$da->rustdesk_id);
    $check('client admin: web client for own device 200', $s === 200);
    [$s] = $get($ca, '/webclient?id='.$db->rustdesk_id);
    $check('client admin: web client for other tenant device 403', $s === 403);
    if ($foreignPeer) {
        [$s] = $get($ca, '/webclient?id='.$foreignPeer);
        $check('client admin: web client for an existing production device 403', $s === 403);
    }
    [$s] = $get($ca, '/webclient');
    $check('client admin: web client without id 403', $s === 403);

    // Smtp/oidc/backup secrets: whatever the copy holds must not appear in any allowed page.
    $secrets = array_filter(DB::table('settings')->whereIn('key', ['smtp_password', 'smtp_username', 'smtp_host', 'oidc_client_secret', 'backup_ftp_password', 'apprise_urls'])
        ->pluck('value')->map(fn ($v) => (string) $v)->all(), fn ($v) => strlen($v) >= 6);
    $leak = false;
    foreach (['/', '/devices', '/users', '/address-books', '/groups', '/logs/connections', '/logs/logins', '/logs/console', '/mgmt/jobs', '/mgmt/packages', '/account', '/my-tenant'] as $uri) {
        [$s, $body] = $get($ca, $uri);
        $check("client admin: {$uri} 200", $s === 200);
        foreach ($secrets as $v) {
            $leak = $leak || str_contains($body, $v);
        }
    }
    $check('no stored secret value in any allowed page ('.count($secrets).' checked)', ! $leak);

    // Write guard: an out-of-tenant write in a client-admin context is refused before it runs.
    $ctx = TenantContext::get();
    $ctx->activate($ca, $ta->id);
    $refused = 0;
    foreach ([
        fn () => DB::table('devices')->where('id', $db->id)->update(['note' => 'x']),
        fn () => DB::table('settings')->where('key', 'smtp_host')->update(['value' => 'x']),
        fn () => DB::table('users')->where('id', $ca->id)->update(['is_admin' => true]),
        fn () => DB::table('gia_tenant_admins')->where('user_id', $ca->id)->delete(),
    ] as $write) {
        try {
            $write();
        } catch (Symfony\Component\HttpKernel\Exception\HttpException) {
            $refused++;
        }
    }
    $ctx->deactivate();
    $check('write guard refused 4/4 out-of-tenant writes', $refused === 4);

    [$s, $body] = $get($admin, '/devices');
    $check('super-admin: /devices lists both tenants', $s === 200 && str_contains($body, $da->hostname) && str_contains($body, $db->hostname));
    [$s] = $get($admin, '/tenants');
    $check('super-admin: /tenants 200', $s === 200);
    [$s] = $get($admin, '/settings');
    $check('super-admin: /settings 200', $s === 200);
} finally {
    TenantContext::get()->deactivate();
    DB::table('devices')->whereIn('id', $created['devices'])->delete();
    DB::table('users')->whereIn('id', $created['users'])->delete();
    foreach (GiaTenant::whereIn('id', $created['tenants'])->get() as $t) {
        $ug = $t->root_user_group_id;
        $dg = $t->root_device_group_id;
        $t->delete(); // ownership + admin rows cascade
        DB::table('user_groups')->where('id', $ug)->delete();
        DB::table('device_groups')->where('id', $dg)->delete();
    }
    DB::table('console_audits')->where('summary', 'like', '%'.$tag.'%')->delete();
    $left = DB::table('users')->where('username', 'like', $tag.'%')->count() + DB::table('devices')->where('hostname', 'like', $tag.'%')->count()
        + DB::table('gia_tenants')->where('slug', 'like', $tag.'%')->count();
    $check('cleanup left nothing behind', $left === 0);
}
echo $fail === 0 ? "SMOKE OK\n" : "SMOKE FAILED ({$fail})\n";
exit($fail === 0 ? 0 : 1);
