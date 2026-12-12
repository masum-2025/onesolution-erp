<?php

namespace Modules\Procurement\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Procurement\Projects\OrdersForProjects;
use Modules\Projects\Contracts\CostSource;

/**
 * Procurement: requisitions, requests for quotation, purchase orders and
 * deliveries; its public PurchaseRequests service for other modules
 * (merchandising). Stock goes in through Inventory, bills through
 * Accounting, both by their public services.
 */
class ProcurementServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // PJ-7: approved orders for a project are its actual cost (Projects' CostSource), when Projects is installed.
        if (interface_exists(CostSource::class)) {
            $this->app->tag([OrdersForProjects::class], 'projects.cost_sources');
        }
    }

    public function boot(): void
    {
        $root = dirname(__DIR__, 2);
        $this->loadTranslationsFrom($root.'/lang', 'procurement');

        if (! $this->app->routesAreCached()) {
            Route::middleware('api')->prefix('api')->group($root.'/routes/api.php');
        }
    }
}
