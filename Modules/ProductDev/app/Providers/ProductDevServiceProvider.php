<?php

namespace Modules\ProductDev\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Product development: tech packs (spec sheet + files per version), samples
 * and the buyer's decisions, cost sheets with approval, and costing against
 * what an order really used. Styles, BOM and minutes stay in FactoryErp (its
 * public StyleCosting service); last purchase prices come from Procurement
 * (its public Prices service) when that module is on.
 */
class ProductDevServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $root = dirname(__DIR__, 2);
        $this->loadTranslationsFrom($root.'/lang', 'product_dev');

        if (! $this->app->routesAreCached()) {
            Route::middleware('api')->prefix('api')->group($root.'/routes/api.php');
            Route::middleware('web')->group($root.'/routes/web.php');
        }
    }
}
