<?php

// Modified by GIA Consulting: GIA RD multi-tenancy (client admins), phase 1; phases 2-3.

namespace App\Providers;

use App\Http\Middleware\GiaTenantGate;
use App\Livewire\GroupList;
use App\Models\User;
use App\Services\Tenants\LivewireGuard;
use App\Services\Tenants\TenantContext;
use App\Services\Tenants\TenantScopes;
use App\Services\Tenants\TenantUi;
use App\Services\Tenants\TenantWriteGuard;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

/**
 * GIA RD multi-tenancy, phase 1 (docs/gia/TENANTS.md). Registered from
 * MgmtServiceProvider::register(), so bootstrap/providers.php (byte-identical
 * to production's) is not touched again.
 *
 * Enforcement for client-admin sessions, all fail-closed:
 *  1. GiaTenantGate: route allowlist (web) + refusal of client-admin API tokens (api)
 *  2. TenantScopes: Eloquent global scopes on every tenant-bearing model
 *  3. LivewireGuard + TenantPolicy: component/method allowlist with per-method checks
 *  4. TenantWriteGuard: every SQL write checked against the tenant before it runs
 * Everything is inert unless the request is a client-admin session.
 */
class GiaTenantServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TenantContext::class, fn () => new TenantContext);
    }

    public function boot(): void
    {
        if (! $this->app->routesAreCached()) {
            Route::group([], base_path('routes/gia-tenants.php'));
        }

        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $router->pushMiddlewareToGroup('web', GiaTenantGate::class);
        $router->pushMiddlewareToGroup('api', GiaTenantGate::class);

        TenantScopes::register();
        TenantWriteGuard::register();
        LivewireGuard::register();

        // A user created inside a client-admin request belongs to that tenant
        // from the start (its group membership is written right after).
        User::created(function (User $user) {
            $ctx = TenantContext::get();
            if ($ctx->active()) {
                $ctx->noteCreatedUser((int) $user->id);
            }
        });

        // Tenant root groups must never be deleted, by anyone: GroupList detaches
        // the members before deleting, which would silently empty the tenant.
        \Livewire\before('call', function ($component, $method, $params) {
            if ($component instanceof GroupList && $method === 'deleteGroup') {
                $type = (string) ($params[0] ?? '');
                $col = $type === 'devices' ? 'root_device_group_id' : 'root_user_group_id';
                if (DB::table('gia_tenants')->where($col, (int) ($params[1] ?? 0))->exists()) {
                    abort(409, __('gia_tenants.root_group_locked'));
                }
                // Phase 3: nor a device group that scopes a tenant-role assignment.
                if ($type === 'devices' && DB::table('gia_tenant_role_users')->where('scope_device_group_id', (int) ($params[1] ?? 0))->exists()) {
                    abort(409, __('gia_tenants.err_scope_in_use'));
                }
            }
        });

        View::composer('layouts.app', TenantUi::class.'@layout');
        View::composer('webclient', TenantUi::class.'@webclient');
    }
}
