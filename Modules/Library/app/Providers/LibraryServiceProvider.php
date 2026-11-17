<?php

namespace Modules\Library\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Library\Console\SendOverdueReminders;

/**
 * Library: books with numbered copies, members (students from Education,
 * staff from HRM, anyone else), lending and returns at a desk by scan
 * (offline too), late fines (billed through Student fees for students),
 * e-books, late reminders and reports. Any sector.
 */
class LibraryServiceProvider extends ServiceProvider
{
    /** Catalogue, member and fine writes a person may send a minute. */
    private const WRITES_PER_MINUTE = 60;

    /** Desk scans a person may send a minute (a queue at the desk). */
    private const DESK_PER_MINUTE = 180;

    /** Covers and e-books a person may upload a minute. */
    private const UPLOADS_PER_MINUTE = 20;

    public function register(): void
    {
        $this->commands([SendOverdueReminders::class]);
    }

    public function boot(): void
    {
        $root = dirname(__DIR__, 2);
        $this->loadTranslationsFrom($root.'/lang', 'library');

        RateLimiter::for('library-writes', fn (Request $request) => Limit::perMinute(self::WRITES_PER_MINUTE)
            ->by('library-writes:'.($request->user()?->getKey() ?? $request->ip())));
        RateLimiter::for('library-desk', fn (Request $request) => Limit::perMinute(self::DESK_PER_MINUTE)
            ->by('library-desk:'.($request->user()?->getKey() ?? $request->ip())));
        RateLimiter::for('library-uploads', fn (Request $request) => Limit::perMinute(self::UPLOADS_PER_MINUTE)
            ->by('library-uploads:'.($request->user()?->getKey() ?? $request->ip())));

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('library:overdue-reminders')->dailyAt('04:00')->withoutOverlapping()->onOneServer();
        });

        if (! $this->app->routesAreCached()) {
            Route::middleware('api')->prefix('api')->group($root.'/routes/api.php');
            Route::middleware('web')->group($root.'/routes/web.php');
        }
    }
}
