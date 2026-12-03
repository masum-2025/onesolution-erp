<?php

namespace Modules\NoCode\Providers;

use App\Platform\Modules\Contracts\LedgerAccountSource;
use App\Platform\Modules\Contracts\MenuSource;
use App\Platform\Portal\Contracts\PortalSubjectSource;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\NoCode\Console\MoveAppToCode;
use Modules\NoCode\Runtime\AppMenu;
use Modules\NoCode\Runtime\LedgerAccounts;
use Modules\NoCode\Runtime\PortalKinds;

/**
 * No-code apps (VB-5): modules made in the platform's Studio, published
 * with maker-checker and installed by a company; they run from their
 * blueprint (data, never code). VB-5a: installs, upgrades, on/off.
 */
class NoCodeServiceProvider extends ServiceProvider
{
    /** Installs, upgrades and switches a person may send a minute. */
    private const WRITES_PER_MINUTE = 20;

    /** Portal page reads a portal member may send a minute (VB-5d-2). */
    private const PORTAL_READS_PER_MINUTE = 60;

    /** Record writes a person may send a minute (VB-5b). */
    private const RECORD_WRITES_PER_MINUTE = 120;

    public function register(): void
    {
        // VB-5c: each installed app in the menu.
        $this->app->tag([AppMenu::class], MenuSource::TAG);
        // VB-5d-1: the apps' posting keys on Accounting's posting accounts page.
        $this->app->tag([LedgerAccounts::class], LedgerAccountSource::TAG);
        // VB-5d-2: the apps' portal entities as portal record kinds.
        $this->app->tag([PortalKinds::class], PortalSubjectSource::TAG);
    }

    public function boot(): void
    {
        $root = dirname(__DIR__, 2);
        $this->loadTranslationsFrom($root.'/lang', 'nocode');
        if ($this->app->runningInConsole()) {
            // VB-6d-2: a promoted app's records into its code module.
            $this->commands([MoveAppToCode::class]);
        }

        RateLimiter::for('nocode-writes', fn (Request $request) => Limit::perMinute(self::WRITES_PER_MINUTE)
            ->by('nocode-writes:'.($request->user()?->getKey() ?? $request->ip())));
        // VB-5b: record writes, as a generated module allows.
        RateLimiter::for('nocode-records', fn (Request $request) => Limit::perMinute(self::RECORD_WRITES_PER_MINUTE)
            ->by('nocode-records:'.($request->user()?->getKey() ?? $request->ip())));

        RateLimiter::for('nocode-portal', fn (Request $request) => Limit::perMinute(self::PORTAL_READS_PER_MINUTE)
            ->by('nocode-portal:'.($request->user()?->getKey() ?? $request->ip())));

        if (! $this->app->routesAreCached()) {
            Route::middleware('api')->prefix('api')->group($root.'/routes/api.php');
            Route::middleware('web')->group($root.'/routes/web.php');
        }
    }
}
