<?php

namespace Modules\Recognition\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Recognition for every sector: kinds of award, awards to students, staff
 * or anyone named (one or a team), approval of cash above a set amount,
 * a wall of fame on the website with consent, each person's own awards in
 * the portal.
 */
class RecognitionServiceProvider extends ServiceProvider
{
    /** Award and kind writes a person may send a minute. */
    private const WRITES_PER_MINUTE = 60;

    /** Portal consent changes a person may send a minute. */
    private const CONSENTS_PER_MINUTE = 10;

    public function boot(): void
    {
        $root = dirname(__DIR__, 2);
        $this->loadTranslationsFrom($root.'/lang', 'recognition');

        RateLimiter::for('recognition-writes', fn (Request $request) => Limit::perMinute(self::WRITES_PER_MINUTE)
            ->by('recognition-writes:'.($request->user()?->getKey() ?? $request->ip())));
        RateLimiter::for('recognition-consents', fn (Request $request) => Limit::perMinute(self::CONSENTS_PER_MINUTE)
            ->by('recognition-consents:'.($request->user()?->getKey() ?? $request->ip())));

        if (! $this->app->routesAreCached()) {
            Route::middleware('api')->prefix('api')->group($root.'/routes/api.php');
        }
    }
}
