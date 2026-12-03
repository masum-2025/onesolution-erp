<?php

namespace Modules\DealerSales\Providers;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Accounting\Events\JournalPosted;
use Modules\DealerSales\Console\ScoreDealerHealth;
use Modules\DealerSales\Contracts\DealerStockSource;
use Modules\DealerSales\Contracts\SchemeSource;
use Modules\DealerSales\Listeners\ApplyWaitingCollections;
use Modules\DealerSales\Services\NoDealerStock;
use Modules\DealerSales\Services\NoSchemes;

/**
 * Dealer sales: dealer price lists (list → dealer → net price and the
 * dealer's margin), credit limits, credit days and holds changed with
 * approval by someone else, security deposits (DL-1); primary orders with
 * the credit check, deliveries with their invoice, returns and damage
 * claims with their credit note, and the suggested order (DL-2). Dealers stay in Dealer
 * network (DealerDirectory), items in Inventory (Catalog) and what a
 * dealer owes in Accounting (Customers); only their ids are kept here.
 */
class DealerSalesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Field force (DL-6) binds its own: secondary sales and dealer stock for the suggested order.
        $this->app->bindIf(DealerStockSource::class, NoDealerStock::class);
        // Trade schemes (DL-4) binds its own: scheme discounts, free goods and cash-back on orders.
        $this->app->bindIf(SchemeSource::class, NoSchemes::class);
    }

    public function boot(): void
    {
        $root = dirname(__DIR__, 2);
        $this->loadTranslationsFrom($root.'/lang', 'dealer_sales');
        // DL-3a-1: money waiting on account goes to invoices as the books post them.
        Event::listen(JournalPosted::class, ApplyWaitingCollections::class);

        if ($this->app->runningInConsole()) {
            $this->commands([ScoreDealerHealth::class]);
        }
        // DL-3a-2: dealer health scores each night (companies with Dealer sales off are skipped).
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('dealer-sales:score-health')->dailyAt('02:30')->withoutOverlapping()->onOneServer();
        });

        if (! $this->app->routesAreCached()) {
            Route::middleware('api')->prefix('api')->group($root.'/routes/api.php');
            Route::middleware('web')->group($root.'/routes/web.php');
        }
    }
}
