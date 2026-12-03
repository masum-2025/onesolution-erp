<?php

namespace Modules\TradeSchemes\Providers;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\DealerSales\Contracts\SchemeSource;
use Modules\DealerSales\Events\DealerGoodsReturned;
use Modules\DealerSales\Events\PrimaryOrderDelivered;
use Modules\TradeSchemes\Events\SchemeEnded;
use Modules\TradeSchemes\Listeners\AccrueDeliveredSchemes;
use Modules\TradeSchemes\Listeners\ClaimEndedCashBack;
use Modules\TradeSchemes\Listeners\ReverseReturnedSchemes;
use Modules\TradeSchemes\Services\SchemeEngine;

/**
 * Trade schemes: schemes on dealer orders (slab discount, free goods,
 * cash-back, combo) approved by someone else, applied when Dealer sales
 * prices an order (its SchemeSource contract), and trade budgets with what
 * the schemes cost accrued as goods go out (DL-4a-1). Dealers stay in Dealer
 * network, orders and deliveries in Dealer sales, items in Inventory; only
 * their ids are kept here.
 */
class TradeSchemesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Replaces Dealer sales' "no schemes"; the engine itself gives nothing where Trade schemes is off.
        $this->app->bind(SchemeSource::class, SchemeEngine::class);
    }

    public function boot(): void
    {
        $root = dirname(__DIR__, 2);
        $this->loadTranslationsFrom($root.'/lang', 'trade_schemes');
        Event::listen(PrimaryOrderDelivered::class, AccrueDeliveredSchemes::class);
        Event::listen(DealerGoodsReturned::class, ReverseReturnedSchemes::class);
        Event::listen(SchemeEnded::class, ClaimEndedCashBack::class);

        if (! $this->app->routesAreCached()) {
            Route::middleware('api')->prefix('api')->group($root.'/routes/api.php');
        }
    }
}
