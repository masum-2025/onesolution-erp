<?php

use Illuminate\Support\Facades\Route;
use Modules\TradeSchemes\Http\Controllers\BudgetController;
use Modules\TradeSchemes\Http\Controllers\ClaimController;
use Modules\TradeSchemes\Http\Controllers\CommissionPlanController;
use Modules\TradeSchemes\Http\Controllers\CommissionRunController;
use Modules\TradeSchemes\Http\Controllers\FlashOfferController;
use Modules\TradeSchemes\Http\Controllers\LookupController;
use Modules\TradeSchemes\Http\Controllers\PortalTradeSchemesController;
use Modules\TradeSchemes\Http\Controllers\SchemeController;
use Modules\TradeSchemes\Http\Controllers\TargetController;

/*
| Trade schemes API (loaded by TradeSchemesServiceProvider under /api, group
| "api"): a signed-in organization context, Dealer network, Dealer sales and
| Trade schemes on there (403 otherwise), and the permission checked in each
| controller at the record's unit; dealers only in the territories the
| person looks after.
*/

Route::middleware(['auth:sanctum', 'org', 'module:dealer_network', 'module:dealer_sales', 'module:trade_schemes'])
    ->prefix('organizations/{organization}/trade-schemes')
    ->group(function () {
        // DL-4b: what the screens choose from.
        Route::get('lookups', [LookupController::class, 'index']);
        Route::get('items', [LookupController::class, 'items']);
        Route::get('schemes', [SchemeController::class, 'index']);
        Route::get('schemes/{scheme}', [SchemeController::class, 'show']);
        Route::get('dealers/{dealer}/schemes', [SchemeController::class, 'forDealer']);
        Route::get('budgets', [BudgetController::class, 'index']);
        Route::get('budgets/{budget}', [BudgetController::class, 'show']);
        // DL-4a-2: targets with achievement, commission plans and runs, claims.
        Route::get('targets', [TargetController::class, 'index']);
        Route::get('targets/{target}', [TargetController::class, 'show']);
        Route::get('commission-plans', [CommissionPlanController::class, 'index']);
        Route::get('commission-plans/{plan}', [CommissionPlanController::class, 'show']);
        Route::get('commission-runs', [CommissionRunController::class, 'index']);
        Route::get('commission-runs/{run}', [CommissionRunController::class, 'show']);
        Route::get('claims', [ClaimController::class, 'index']);
        Route::get('claims/{claim}', [ClaimController::class, 'show']);
        // DL-5a-1: flash offers live or coming, a dealer's offers, an offer's claims.
        Route::get('flash-offers', [FlashOfferController::class, 'index']);
        Route::get('dealers/{dealer}/flash-offers', [FlashOfferController::class, 'forDealer']);
        Route::get('schemes/{scheme}/flash-claims', [FlashOfferController::class, 'claims']);

        Route::middleware('throttle:tenancy-sensitive')->group(function () {
            Route::post('schemes', [SchemeController::class, 'store']);
            Route::patch('schemes/{scheme}', [SchemeController::class, 'update']);
            Route::post('schemes/{scheme}/claims', [ClaimController::class, 'fromScheme']);
            Route::post('schemes/{scheme}/flash-claims', [FlashOfferController::class, 'claim']);
            Route::post('flash-claims/{claim}/release', [FlashOfferController::class, 'release']);
            // Unknown steps are refused by the controller, after the organization checks.
            Route::post('schemes/{scheme}/{step}', [SchemeController::class, 'step']);
            Route::post('budgets', [BudgetController::class, 'store']);
            Route::patch('budgets/{budget}', [BudgetController::class, 'update']);
            Route::post('budgets/{budget}/close', [BudgetController::class, 'close']);
            Route::post('targets', [TargetController::class, 'store']);
            Route::patch('targets/{target}', [TargetController::class, 'update']);
            Route::post('targets/{target}/{step}', [TargetController::class, 'step']);
            Route::post('commission-plans', [CommissionPlanController::class, 'store']);
            Route::patch('commission-plans/{plan}', [CommissionPlanController::class, 'update']);
            Route::post('commission-plans/{plan}/{step}', [CommissionPlanController::class, 'step']);
            Route::post('commission-runs', [CommissionRunController::class, 'store']);
            Route::post('commission-runs/{run}/{step}', [CommissionRunController::class, 'step']);
            Route::post('claims/{claim}/{step}', [ClaimController::class, 'step']);
        });
    });

/*
| DL-4a-2: a dealer's own targets and claims in the client's portal (B2B2C):
| portal members only, with the portal, Dealer network, Dealer sales and
| Trade schemes on.
*/
Route::middleware(['auth:sanctum', 'org', 'module:client_portal', 'module:dealer_network', 'module:dealer_sales', 'module:trade_schemes'])
    ->group(function () {
        Route::get('portal/trade-schemes', [PortalTradeSchemesController::class, 'show']);
        // DL-5a-1: the dealer's live flash offers, and claiming one (rate limited; op_id claims once).
        Route::get('portal/trade-schemes/flash-offers', [PortalTradeSchemesController::class, 'flashOffers']);
        Route::post('portal/trade-schemes/flash-offers/{scheme}/claim', [PortalTradeSchemesController::class, 'claimFlash'])->middleware('throttle:tenancy-sensitive');
    });
