<?php

// Added by GIA Consulting (gia-enrol): auto-enrol GIA RD Admin / Client fleet installs
// from the RustDesk preset-* fields the client sends in /api/sysinfo. Additive only.

namespace App\Providers;

use App\Models\Device;
use App\Services\GiaPresetEnrolment;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

class GiaEnrolServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Device::saved(function (Device $device): void {
            if ($this->app->runningInConsole() || GiaPresetEnrolment::$applying) {
                return;
            }
            $request = request();
            if (! $request->is('api/sysinfo')) {
                return;
            }
            try {
                GiaPresetEnrolment::apply($device, $request->all());
            } catch (\Throwable $e) {
                // Never break the sysinfo ack because of enrolment.
                Log::warning('gia-enrol failed for '.$device->rustdesk_id.': '.$e->getMessage());
            }
        });
    }
}
