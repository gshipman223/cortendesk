<?php

// Modified by GIA Consulting: GIA RD remote management service provider.

namespace App\Providers;

use App\Services\Mgmt\HeartbeatMiddleware;
use App\Services\Mgmt\Signer;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Everything GIA RD remote management hooks into, in one place, so the
 * upstream files stay untouched (pattern: ClientCliRouteServiceProvider):
 *
 *  - routes/mgmt.php (agent API under /api/mgmt, console screens under /mgmt)
 *  - the heartbeat middleware, pushed onto the `api` group
 *  - rate limiters and the scheduled tasks
 *
 * Registered in bootstrap/providers.php (the only required upstream edit
 * besides the two device blades; see docs/gia/UPSTREAM-EDITS.md).
 */
class MgmtServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(config_path('mgmt.php'), 'mgmt');
        $this->app->singleton(Signer::class, fn () => new Signer);
        // GIA RD multi-tenancy (docs/gia/TENANTS.md) rides on this provider so
        // bootstrap/providers.php stays byte-identical to production's.
        $this->app->register(GiaTenantServiceProvider::class);
    }

    public function boot(): void
    {

        if (! $this->app->routesAreCached()) {
            Route::group([], base_path('routes/mgmt.php'));
        }

        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $router->pushMiddlewareToGroup('api', HeartbeatMiddleware::class);

        RateLimiter::for('mgmt-enroll', fn (Request $request) => [
            Limit::perMinute((int) config('mgmt.rate.enroll_per_ip', 30))->by('mgmt-enroll|'.$request->ip()),
        ]);
        RateLimiter::for('mgmt-agent', fn (Request $request) => [
            Limit::perMinute((int) config('mgmt.rate.agent_per_device', 120))
                ->by('mgmt-agent|'.hash('sha256', (string) $request->bearerToken())),
            Limit::perMinute((int) config('mgmt.rate.agent_per_ip', 2000))->by('mgmt-agent-ip|'.$request->ip()),
        ]);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $releaseOnSignals = function_exists('pcntl_signal') && function_exists('pcntl_async_signals');
            $schedule->command('mgmt:tick')->everyMinute()->withoutOverlapping(10, $releaseOnSignals);
            $schedule->command('mgmt:digest')->dailyAt((string) config('mgmt.alerts.digest_time', '07:30'))
                ->timezone((string) config('mgmt.alerts.timezone', 'Australia/Melbourne'));
            $schedule->command('mgmt:prune')->dailyAt('04:40');
            $schedule->command('mgmt:redact-account-secrets')->everyMinute()->withoutOverlapping(5, $releaseOnSignals);
        });
    }
}
