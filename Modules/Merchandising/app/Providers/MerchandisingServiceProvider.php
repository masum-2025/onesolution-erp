<?php

namespace Modules\Merchandising\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Merchandising: buyer inquiries, quotations with revisions, amendments of
 * buyers' orders and TNA milestone plans. Styles and orders stay in
 * FactoryErp (its public BuyerOrders service), buyers in CRM, purchases in
 * Procurement (its public PurchaseRequests service).
 */
class MerchandisingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $root = dirname(__DIR__, 2);
        $this->loadTranslationsFrom($root.'/lang', 'merchandising');

        if (! $this->app->routesAreCached()) {
            Route::middleware('api')->prefix('api')->group($root.'/routes/api.php');
        }
    }
}
