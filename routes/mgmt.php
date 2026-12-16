<?php

// Modified by GIA Consulting: GIA RD remote management routes, loaded by MgmtServiceProvider.

use App\Http\Controllers\Mgmt\AgentApiController;
use App\Http\Controllers\Mgmt\ConsoleController;
use App\Http\Controllers\Mgmt\LocalAccountController;
use Illuminate\Support\Facades\Route;

/*
| Agent API (docs/gia/mgmt-protocol.md). Stateless `api` group; bearer
| device tokens, rate limited per device and per address.
*/
Route::middleware('api')->prefix('api/mgmt')->group(function () {
    Route::post('/enroll', [AgentApiController::class, 'enroll'])->middleware('throttle:mgmt-enroll');

    Route::middleware('throttle:mgmt-agent')->group(function () {
        Route::post('/report', [AgentApiController::class, 'report']);
        Route::post('/telemetry', [AgentApiController::class, 'telemetry']);
        Route::get('/download/{job}', [AgentApiController::class, 'download'])->where('job', '[0-9A-Za-z]{26}');
        Route::post('/upload/{job}', [AgentApiController::class, 'upload'])->where('job', '[0-9A-Za-z]{26}');
    });
});

/*
| Console screens. Each Livewire component re-checks Mgmt\Access itself.
*/
Route::middleware(['web', 'auth'])->prefix('mgmt')->name('mgmt.')->group(function () {
    Route::view('/jobs', 'mgmt.jobs')->name('jobs');
    Route::view('/packages', 'mgmt.packages')->name('packages');
    Route::view('/scripts', 'mgmt.scripts')->name('scripts');
    Route::view('/alerts', 'mgmt.alerts')->name('alerts');
    Route::view('/settings', 'mgmt.settings')->name('settings');

    Route::post('/uploads', [ConsoleController::class, 'startUpload'])->middleware('throttle:60,1,mgmt-upload-start')->name('uploads.start');
    Route::post('/uploads/{token}', [ConsoleController::class, 'chunk'])->middleware('throttle:2000,1,mgmt-upload-chunk')->name('uploads.chunk');
    Route::get('/devices/{device}/jobs.csv', [ConsoleController::class, 'exportJobs'])->whereNumber('device')->name('jobs.csv');
    // Local OS accounts. Not on the client-admin allowlist (403 at GiaTenantGate).
    // Web middleware supplies the session CSRF check. The controller 403s anyone who is not a super-admin.
    Route::post('/devices/{device}/local-accounts/refresh', [LocalAccountController::class, 'refresh'])->whereNumber('device')->name('local-accounts.refresh');
    Route::post('/devices/{device}/local-accounts/actions', [LocalAccountController::class, 'action'])->whereNumber('device')->name('local-accounts.action');
    Route::get('/files/{file}', [ConsoleController::class, 'downloadFile'])->whereNumber('file')->name('files.download');
});
