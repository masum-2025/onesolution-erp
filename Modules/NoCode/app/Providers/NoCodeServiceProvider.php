<?php

namespace Modules\NoCode\Providers;

use App\Platform\Modules\Contracts\LedgerAccountSource;
use App\Platform\Modules\Contracts\MenuSource;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\NoCode\Runtime\AppMenu;
use Modules\NoCode\Runtime\LedgerAccounts;

/**
 * No-code apps (VB-5): modules made in the platform's Studio, published
 * with maker-checker and installed by a company; they run from their
 * blueprint (data, never code). VB-5a: installs, upgrades, on/off.
 */
class NoCodeServiceProvider extends ServiceProvider
{
    /** Installs, upgrades and switches a person may send a minute. */
    private const WRITES_PER_MINUTE = 20;

    /** Record writes a person may send a minute (VB-5b). */
    private const RECORD_WRITES_PER_MINUTE = 120;

    public function register(): void
    {
        // VB-5c: each installed app in the menu.
        $this->app->tag([AppMenu::class], MenuSource::TAG);
        // VB-5d-1: the apps' posting keys on Accounting's posting accounts page.
        $this->app->tag([LedgerAccounts::class], LedgerAccountSource::TAG);
    }

    public function boot(): void
    {
        $root = dirname(__DIR__, 2);
        $this->loadTranslationsFrom($root.'/lang', 'nocode');

        RateLimiter::for('nocode-writes', fn (Request $request) => Limit::perMinute(self::WRITES_PER_MINUTE)
            ->by('nocode-writes:'.($request->user()?->getKey() ?? $request->ip())));
        // VB-5b: record writes, as a generated module allows.
        RateLimiter::for('nocode-records', fn (Request $request) => Limit::perMinute(self::RECORD_WRITES_PER_MINUTE)
            ->by('nocode-records:'.($request->user()?->getKey() ?? $request->ip())));

        if (! $this->app->routesAreCached()) {
            Route::middleware('api')->prefix('api')->group($root.'/routes/api.php');
            Route::middleware('web')->group($root.'/routes/web.php');
        }
    }
}
