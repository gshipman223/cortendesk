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
});
