<?php

// Modified by GIA Consulting: GIA RD multi-tenancy routes, loaded by GiaTenantServiceProvider.

use App\Models\GiaTenant;
use App\Services\Tenants\TenantContext;
use App\Services\Tenants\TenantManager;
use Illuminate\Support\Facades\Route;

Route::middleware(['web', 'auth'])->group(function () {
    // Tenants administration: super-admins only.
    Route::view('/tenants', 'gia-tenants.index')->name('gia.tenants')->middleware('admin');

    // A client admin's own tenant summary (404 for everyone else).
    Route::get('/my-tenant', function () {
        $ctx = TenantContext::get();
        abort_unless($ctx->active() && $ctx->tenant() instanceof GiaTenant, 404);

        return view('gia-tenants.my-tenant', ['tenant' => $ctx->tenant(), 'counts' => TenantManager::counts($ctx->tenant())]);
    })->name('gia.my-tenant');

    // Phase 2: the tenant's sub-group tree (client admins; role holders with `group` view).
    Route::get('/my-tenant/groups', function () {
        $ctx = TenantContext::get();
        abort_unless($ctx->active() && $ctx->allows('group', 'r'), 404);

        return view('gia-tenants.groups');
    })->name('gia.tenant-groups');

    // Phase 3: tenant custom roles (client admins only).
    Route::get('/my-tenant/roles', function () {
        abort_unless(TenantContext::get()->isClientAdminSession(), 404);

        return view('gia-tenants.roles');
    })->name('gia.tenant-roles');
});
