<?php

namespace Modules\Timetable\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Class routine: each section's weekly classes on its campus's bell
 * schedule, checked for teacher, room and section clashes; teachers see
 * their own week, students and guardians theirs in the portal. Reads
 * Education through its AcademicDirectory.
 */
class TimetableServiceProvider extends ServiceProvider
{
    /** Routine writes a person may send a minute (a whole routine is about 40 classes). */
    private const WRITES_PER_MINUTE = 120;

    /** Clash checks a person may ask for a minute (one per drag). */
    private const CHECKS_PER_MINUTE = 240;

    public function boot(): void
    {
        $root = dirname(__DIR__, 2);
        $this->loadTranslationsFrom($root.'/lang', 'timetable');

        RateLimiter::for('timetable-writes', fn (Request $request) => Limit::perMinute(self::WRITES_PER_MINUTE)
            ->by('timetable-writes:'.($request->user()?->getKey() ?? $request->ip())));
        RateLimiter::for('timetable-checks', fn (Request $request) => Limit::perMinute(self::CHECKS_PER_MINUTE)
            ->by('timetable-checks:'.($request->user()?->getKey() ?? $request->ip())));

        if (! $this->app->routesAreCached()) {
            Route::middleware('api')->prefix('api')->group($root.'/routes/api.php');
        }
    }
}
