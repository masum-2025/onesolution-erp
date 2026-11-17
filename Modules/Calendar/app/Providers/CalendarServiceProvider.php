<?php

namespace Modules\Calendar\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Calendar: the company's events, with students' holidays, staff days off
 * and exam days read from their modules' public services; public holiday
 * lists to import; the portal's calendar and the website's coming days.
 * Any sector.
 */
class CalendarServiceProvider extends ServiceProvider
{
    /** Writes a person may send a minute (events, holidays, imports). */
    private const WRITES_PER_MINUTE = 60;

    /** Pictures a person may upload a minute. */
    private const UPLOADS_PER_MINUTE = 20;

    public function boot(): void
    {
        $root = dirname(__DIR__, 2);
        $this->loadTranslationsFrom($root.'/lang', 'calendar');

        RateLimiter::for('calendar-writes', fn (Request $request) => Limit::perMinute(self::WRITES_PER_MINUTE)
            ->by('calendar-writes:'.($request->user()?->getKey() ?? $request->ip())));
        RateLimiter::for('calendar-uploads', fn (Request $request) => Limit::perMinute(self::UPLOADS_PER_MINUTE)
            ->by('calendar-uploads:'.($request->user()?->getKey() ?? $request->ip())));

        if (! $this->app->routesAreCached()) {
            Route::middleware('api')->prefix('api')->group($root.'/routes/api.php');
            Route::middleware('web')->group($root.'/routes/web.php');
        }
    }
}
