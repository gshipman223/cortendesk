<?php

// Modified by GIA Consulting: registers MgmtServiceProvider (GIA RD remote management).

use App\Providers\AppServiceProvider;
use App\Providers\ClientCliRouteServiceProvider;
use App\Providers\MgmtServiceProvider;

return [
    AppServiceProvider::class,
    ClientCliRouteServiceProvider::class,
    MgmtServiceProvider::class,
];
