<?php

// Modified by GIA Consulting: GIA RD multi-tenancy (client admins), phase 1.

namespace App\Http\Middleware;

use App\Models\ApiToken;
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
        // the client admin's own tenant summary
        'gia.my-tenant',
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
        $tenantId = $ctx->adminTenantId($user);
        if ($tenantId === null || ! $user->is_active) {
            return $next($request);
        }

        $ctx->activate($user, $tenantId);

        $name = (string) $route?->getName();
        $allowed = $name !== ''
            ? in_array($name, self::ROUTES, true)
            : in_array(ltrim($route?->uri() ?? '', '/'), self::PATHS, true);
        abort_unless($allowed, 403, __('gia_tenants.denied'));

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
        }
    }

    private function refuseClientAdminToken(Request $request, TenantContext $ctx): void
    {
        $plain = (string) $request->bearerToken();
        if ($plain === '') {
            return;
        }
        $token = ApiToken::query()->where('token_hash', hash('sha256', $plain))->first();
        if ($token !== null && $ctx->adminTenantId($token->user) !== null) {
            abort(response()->json(['code' => 403, 'data' => null, 'message' => 'API tokens are not available to client admins.'], 403));
        }
    }
}
