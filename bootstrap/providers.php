<?php

use App\Providers\AppServiceProvider;
use App\Providers\ClientCliRouteServiceProvider;
use App\Providers\GiaEnrolServiceProvider; // GIA Consulting: preset auto-enrol

return [
    AppServiceProvider::class,
    ClientCliRouteServiceProvider::class,
    GiaEnrolServiceProvider::class,
];
