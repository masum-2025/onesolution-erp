<?php

use Illuminate\Support\Facades\Route;
use Modules\TradeSchemes\Http\Controllers\BudgetController;
use Modules\TradeSchemes\Http\Controllers\SchemeController;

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
        Route::get('schemes', [SchemeController::class, 'index']);
        Route::get('schemes/{scheme}', [SchemeController::class, 'show']);
        Route::get('dealers/{dealer}/schemes', [SchemeController::class, 'forDealer']);
        Route::get('budgets', [BudgetController::class, 'index']);
        Route::get('budgets/{budget}', [BudgetController::class, 'show']);

        Route::middleware('throttle:tenancy-sensitive')->group(function () {
            Route::post('schemes', [SchemeController::class, 'store']);
            Route::patch('schemes/{scheme}', [SchemeController::class, 'update']);
            // Unknown steps are refused by the controller, after the organization checks.
            Route::post('schemes/{scheme}/{step}', [SchemeController::class, 'step']);
            Route::post('budgets', [BudgetController::class, 'store']);
            Route::patch('budgets/{budget}', [BudgetController::class, 'update']);
            Route::post('budgets/{budget}/close', [BudgetController::class, 'close']);
        });
    });
