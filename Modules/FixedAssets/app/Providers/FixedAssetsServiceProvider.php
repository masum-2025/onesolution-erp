<?php

namespace Modules\FixedAssets\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\FixedAssets\Console\PostDepreciation;

/**
 * Fixed assets for every sector: a register with QR tags, hand-over and
 * return (offline too), moves between branches, maintenance, monthly
 * depreciation, disposal with approval, postings to Accounting.
 */
class FixedAssetsServiceProvider extends ServiceProvider
{
    /** Register, hand-over and disposal writes a person may send a minute. */
    private const WRITES_PER_MINUTE = 60;

    /** Bills and photos a person may upload a minute. */
    private const UPLOADS_PER_MINUTE = 20;

    /** Depreciation posts a person may send a minute (each one is a month of the books). */
    private const POSTS_PER_MINUTE = 5;

    public function register(): void
    {
        $this->commands([PostDepreciation::class]);
    }

    public function boot(): void
    {
        $root = dirname(__DIR__, 2);
        $this->loadTranslationsFrom($root.'/lang', 'fixed_assets');

        RateLimiter::for('fixed-assets-writes', fn (Request $request) => Limit::perMinute(self::WRITES_PER_MINUTE)
            ->by('fixed-assets-writes:'.($request->user()?->getKey() ?? $request->ip())));
        RateLimiter::for('fixed-assets-uploads', fn (Request $request) => Limit::perMinute(self::UPLOADS_PER_MINUTE)
            ->by('fixed-assets-uploads:'.($request->user()?->getKey() ?? $request->ip())));
        RateLimiter::for('fixed-assets-posts', fn (Request $request) => Limit::perMinute(self::POSTS_PER_MINUTE)
            ->by('fixed-assets-posts:'.($request->user()?->getKey() ?? $request->ip())));

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('fixed-assets:depreciate')->monthlyOn(1, '03:30')->withoutOverlapping()->onOneServer();
        });

        if (! $this->app->routesAreCached()) {
            Route::middleware('api')->prefix('api')->group($root.'/routes/api.php');
            Route::middleware('web')->group($root.'/routes/web.php');
        }
    }
}
