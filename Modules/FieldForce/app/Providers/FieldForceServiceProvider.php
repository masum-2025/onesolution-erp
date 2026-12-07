<?php

namespace Modules\FieldForce\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\FieldForce\Attendance\OutletWork;
use Modules\FieldForce\Console\ForgetVisitLocations;
use Modules\FieldForce\Export\FieldForceExporter;

/**
 * Field force: visits of sales representatives to the dealers and outlets
 * of their territories (Dealer network's DealerDirectory), made while their
 * attendance timer runs. Attendance learns of outlets and visits through
 * its FieldWork contract.
 */
class FieldForceServiceProvider extends ServiceProvider
{
    /** Visit taps one person may send a minute (a tap or two, retries). */
    private const TAPS_PER_MINUTE = 12;

    public function register(): void
    {
        $this->app->tag([FieldForceExporter::class], 'module.exporters');
        $this->app->tag([OutletWork::class], 'attendance.field_work');
    }

    public function boot(): void
    {
        $root = dirname(__DIR__, 2);
        $this->loadTranslationsFrom($root.'/lang', 'field_force');

        RateLimiter::for('field-force-visit', fn (Request $request) => Limit::perMinute(self::TAPS_PER_MINUTE)
            ->by('field-force-visit:'.($request->user()?->getKey() ?? $request->ip())));

        if ($this->app->runningInConsole()) {
            $this->commands([ForgetVisitLocations::class]);
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('field-force:forget-locations')->dailyAt('02:15')->withoutOverlapping()->onOneServer();
        });

        if (! $this->app->routesAreCached()) {
            Route::middleware('api')->prefix('api')->group($root.'/routes/api.php');
        }
    }
}
