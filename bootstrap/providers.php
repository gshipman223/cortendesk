<?php

// Modified by GIA Consulting: registers MgmtServiceProvider (GIA RD remote management).

use App\Providers\AppServiceProvider;
use App\Providers\ClientCliRouteServiceProvider;
use App\Providers\GiaEnrolServiceProvider; // GIA Consulting: preset auto-enrol
use App\Providers\MgmtServiceProvider;

return [
    AppServiceProvider::class,
    ClientCliRouteServiceProvider::class,
    GiaEnrolServiceProvider::class,
    MgmtServiceProvider::class,
];
