<?php

namespace Modules\ProductionPlanning\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Production planning: each line's capacity and calendar, plans of orders
 * on lines with their start and end worked out (minutes, people,
 * efficiency, learning curve), material shortages (MRP) and plan against
 * actual. Lines, orders, minutes and output stay in FactoryErp (its public
 * PlanningFeed, BuyerOrders and StyleCosting services); stock comes from
 * Inventory, purchases from Procurement when that module is on.
 */
class ProductionPlanningServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $root = dirname(__DIR__, 2);
        $this->loadTranslationsFrom($root.'/lang', 'production_planning');

        if (! $this->app->routesAreCached()) {
            Route::middleware('api')->prefix('api')->group($root.'/routes/api.php');
        }
    }
}
