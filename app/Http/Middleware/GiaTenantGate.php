<?php

// Modified by GIA Consulting: GIA RD multi-tenancy (client admins), phase 1; sub-groups (phase 2), tenant roles (phase 3).

namespace App\Http\Middleware;

use App\Models\ApiToken;
use App\Services\Mgmt\Access;
use App\Services\Tenants\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * The client-admin route ALLOWLIST (docs/gia/TENANTS.md, "Enforcement").
 *
 * Pushed onto the `web` and `api` groups by GiaTenantServiceProvider, after
 * upstream's own group middleware (session, auth resolution, active-user and
 * 2FA checks). For every request it first resets the tenant context; then:
 *
 *  - web: if the signed-in user is a client admin, the context is activated
 *    (Eloquent scopes, Livewire guard, write guard) and the route must be on
 *    ROUTES. Anything else, including every route added in future, is 403.
 *  - api: the automation API (/api/v1, bearer api_tokens) refuses tokens owned
 *    by a client admin outright: those controllers have no tenant scoping.
 *
 * Phase 3: a tenant-role holder gets the SAME allowlist, further restricted
 * by its role (ROLE_ROUTES: the area each route needs; CLIENT_ADMIN_ONLY:
 * never). Its API tokens are refused like a client admin's.
 *
 * Super-admins and ordinary users pass straight through.
 */
class GiaTenantGate
{
    /**
     * Named web routes a client admin may reach. Each screen still checks its
     * own permission; the Livewire guard re-checks every component call.
     */
    public const ROUTES = [
        // shell, account
        'overview', 'account', 'account.theme', 'account.two-factor', 'logout', 'locale',
        // tenant devices, users, address books, groups (read-only)
        'devices', 'devices.show', 'users', 'users.show', 'address-books', 'groups',
        // logs, scoped to tenant devices/users
        'logs.connections', 'logs.file-transfers', 'logs.alarms', 'logs.logins', 'logs.console',
        // web client: only for a tenant device (checked below)
        'webclient', 'webclient.address-book-password',
        // already-published installers, share-link viewer (token-gated, public anyway)
        'downloads.index', 'downloads.show', 'share.show', 'share.start', 'share.ping', 'share.end',
        // Livewire round-trips (component allowlist in App\Services\Tenants\LivewireGuard)
        'default-livewire.update',
        // remote management: jobs, read-only libraries, file push/pull for tenant devices
        'mgmt.jobs', 'mgmt.packages', 'mgmt.scripts', 'mgmt.jobs.csv', 'mgmt.files.download',
        'mgmt.uploads.start', 'mgmt.uploads.chunk',
        // the client admin's own tenant summary, sub-group tree (phase 2), tenant roles (phase 3)
        'gia.my-tenant', 'gia.tenant-groups', 'gia.tenant-roles',
    ];

    /** Routes a tenant-role holder never reaches, whatever its role. */
    public const CLIENT_ADMIN_ONLY = ['gia.tenant-roles'];

    /**
     * Phase 3: the console area and level a role holder needs per route
     * (its clamped role). `mgmt` = any remote-management level (Mgmt\Access,
     * role-capped). Routes not listed: the holder's own account and shell.
     */
    public const ROLE_ROUTES = [
        'devices' => ['device', 'r'], 'devices.show' => ['device', 'r'],
        'users' => ['user', 'r'], 'users.show' => ['user', 'r'],
        'address-books' => ['address_book', 'r'],
        'groups' => ['group', 'r'], 'gia.tenant-groups' => ['group', 'r'],
        'logs.connections' => ['audit', 'r'], 'logs.file-transfers' => ['audit', 'r'], 'logs.alarms' => ['audit', 'r'],
        'logs.logins' => ['audit', 'rw'], 'logs.console' => ['audit', 'rw'],
        'webclient' => ['device', 'r'], 'webclient.address-book-password' => ['device', 'r'],
        'mgmt.jobs' => ['mgmt', ''], 'mgmt.packages' => ['mgmt', ''], 'mgmt.scripts' => ['mgmt', ''], 'mgmt.jobs.csv' => ['mgmt', ''],
        'mgmt.files.download' => ['mgmt', ''], 'mgmt.uploads.start' => ['mgmt', ''], 'mgmt.uploads.chunk' => ['mgmt', ''],
    ];

    /** Unnamed web routes on the allowlist, by URI. */
    public const PATHS = [
        'webclient-config/index.js',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $ctx = TenantContext::get();
        $ctx->deactivate();

        if ($request->is('api/v1', 'api/v1/*')) {
            $this->refuseClientAdminToken($request, $ctx);
            $this->protectRootGroups($request);

            return $next($request);
        }

        $route = $request->route();
        $middleware = $route?->gatherMiddleware() ?? [];
        if (! in_array('web', $middleware, true)) {
            return $next($request); // stateless api/server-link routes: no console session here
        }

        $user = $request->user();
        if ($user === null || ! $user->is_active || ! $ctx->activateFor($user)) {
            return $next($request);
        }

        $name = (string) $route?->getName();
        $allowed = $name !== ''
            ? in_array($name, self::ROUTES, true)
            : in_array(ltrim($route?->uri() ?? '', '/'), self::PATHS, true);
        abort_unless($allowed, 403, __('gia_tenants.denied'));

        if ($ctx->isRoleHolder()) {
            abort_if(in_array($name, self::CLIENT_ADMIN_ONLY, true), 403, __('gia_tenants.denied'));
            if (isset(self::ROLE_ROUTES[$name])) {
                [$area, $level] = self::ROLE_ROUTES[$name];
                $ok = $area === 'mgmt' ? Access::any($user) : $ctx->allows($area, $level);
                abort_unless($ok, 403, __('gia_tenants.denied'));
            }
        }

        $this->checkRouteArguments($name, $request, $ctx);

        return $next($request);
    }

    /**
     * The response has been sent (streamed downloads included): drop the
     * client-admin context so nothing after the request runs scoped as it.
     */
    public function terminate(Request $request, Response $response): void
    {
        TenantContext::get()->deactivate();
    }

    /** Per-route argument checks for allowlisted routes that name a device or an upload kind. */
    private function checkRouteArguments(string $name, Request $request, TenantContext $ctx): void
    {
        switch ($name) {
            case 'webclient':
                // The page always names its peer. Without an id the web client
                // offers a free-form "connect to any ID" box, so it is refused.
                $peer = (string) preg_replace('/\s+/', '', (string) $request->query('id', ''));
                abort_unless($ctx->ownsRustdeskId($peer), 403, __('gia_tenants.denied_device'));
                break;
            case 'webclient.address-book-password':
                $peer = (string) preg_replace('/\s+/', '', (string) $request->input('id', ''));
                abort_unless($ctx->ownsRustdeskId($peer), 403, __('gia_tenants.denied_device'));
                break;
            case 'mgmt.uploads.start':
                // File pushes only: package uploads write the global library.
                abort_unless($request->input('purpose') === 'file', 403, __('gia_tenants.denied'));
                break;
            case 'mgmt.jobs.csv':
                abort_unless($ctx->ownsDevice((int) $request->route('device')), 404);
                break;
        }
    }

    /** A tenant's root groups cannot be deleted through the automation API either. */
    private function protectRootGroups(Request $request): void
    {
        if ($request->isMethod('DELETE')
            && preg_match('#^api/v1/(device-groups|user-groups)/(\d+)$#', $request->path(), $m)) {
            $col = $m[1] === 'device-groups' ? 'root_device_group_id' : 'root_user_group_id';
            if (DB::table('gia_tenants')->where($col, (int) $m[2])->exists()) {
                abort(response()->json(['code' => 409, 'data' => null, 'message' => __('gia_tenants.root_group_locked')], 409));
            }
            // Phase 3: a device group scoping a tenant-role assignment is not deleted from under its holders.
            if ($m[1] === 'device-groups' && rescue(fn () => DB::table('gia_tenant_role_users')->where('scope_device_group_id', (int) $m[2])->exists(), false, false)) {
                abort(response()->json(['code' => 409, 'data' => null, 'message' => __('gia_tenants.err_scope_in_use')], 409));
            }
        }
    }

    private function refuseClientAdminToken(Request $request, TenantContext $ctx): void
    {
        $plain = (string) $request->bearerToken();
        if ($plain === '') {
            return;
        }
        $token = ApiToken::query()->where('token_hash', hash('sha256', $plain))->first();
        if ($token !== null && $ctx->principalTenantId($token->user) !== null) {
            abort(response()->json(['code' => 403, 'data' => null, 'message' => 'API tokens are not available to client admins or tenant-role holders.'], 403));
        }
    }
}
