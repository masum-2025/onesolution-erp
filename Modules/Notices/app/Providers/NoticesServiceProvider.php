<?php

namespace Modules\Notices\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Notices\Console\SendScheduledNotices;

/**
 * Notices and messages: one notice to staff, roles, chosen people and
 * (where Education is on) classes, sections, students and guardians, on
 * their board, by SMS and by mail through the platform's Notifier; read
 * receipts, templates with fields, an SMS estimate, quiet hours and a daily
 * SMS limit; scheduled sending by a queued job.
 */
class NoticesServiceProvider extends ServiceProvider
{
    /** Notice and template writes a person may send a minute. */
    private const WRITES_PER_MINUTE = 60;

    /** Notices a person may send a minute (each may reach a whole school). */
    private const SENDS_PER_MINUTE = 5;

    /** Board opens a person may send a minute. */
    private const READS_PER_MINUTE = 120;

    public function boot(): void
    {
        $root = dirname(__DIR__, 2);
        $this->loadTranslationsFrom($root.'/lang', 'notices');

        RateLimiter::for('notices-writes', fn (Request $request) => Limit::perMinute(self::WRITES_PER_MINUTE)
            ->by('notices-writes:'.($request->user()?->getKey() ?? $request->ip())));
        RateLimiter::for('notices-send', fn (Request $request) => Limit::perMinute(self::SENDS_PER_MINUTE)
            ->by('notices-send:'.($request->user()?->getKey() ?? $request->ip())));
        RateLimiter::for('notices-reads', fn (Request $request) => Limit::perMinute(self::READS_PER_MINUTE)
            ->by('notices-reads:'.($request->user()?->getKey() ?? $request->ip())));

        if ($this->app->runningInConsole()) {
            $this->commands([SendScheduledNotices::class]);
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('notices:send-due')->everyMinute()->withoutOverlapping()->onOneServer();
        });

        if (! $this->app->routesAreCached()) {
            Route::middleware('api')->prefix('api')->group($root.'/routes/api.php');
        }
    }
}
