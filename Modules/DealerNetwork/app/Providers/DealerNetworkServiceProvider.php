<?php

namespace Modules\DealerNetwork\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Dealer network: sales territories, dealer tiers, outlet channels and the
 * distributors, dealers and retailers a company sells through, with
 * onboarding, KYC papers, approval (maker-checker) and a dealer portal.
 * Contacts stay in Crm (ContactDirectory), customers in Accounting
 * (Customers); only their ids are kept here.
 */
class DealerNetworkServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $root = dirname(__DIR__, 2);
        $this->loadTranslationsFrom($root.'/lang', 'dealer_network');

        if (! $this->app->routesAreCached()) {
            Route::middleware('api')->prefix('api')->group($root.'/routes/api.php');
            Route::middleware('web')->group($root.'/routes/web.php');
        }
    }
}
