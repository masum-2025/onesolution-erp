<?php

use Illuminate\Support\Facades\Route;
use Modules\DealerSales\Http\Controllers\CollectionController;
use Modules\DealerSales\Http\Controllers\CreditRequestController;
use Modules\DealerSales\Http\Controllers\DealerCreditController;
use Modules\DealerSales\Http\Controllers\LedgerController;
use Modules\DealerSales\Http\Controllers\OrderController;
use Modules\DealerSales\Http\Controllers\PortalDealerSalesController;
use Modules\DealerSales\Http\Controllers\PriceListController;
use Modules\DealerSales\Http\Controllers\ReturnController;

/*
| Dealer sales API (loaded by DealerSalesServiceProvider under /api, group
| "api"): a signed-in organization context, Dealer network and Dealer sales
| on there (403 otherwise), and the permission checked in each controller at
| the record's unit; dealers only in the territories the person looks after.
*/

Route::middleware(['auth:sanctum', 'org', 'module:dealer_network', 'module:dealer_sales'])
    ->prefix('organizations/{organization}/dealer-sales')
    ->group(function () {
        Route::get('lookups', [DealerCreditController::class, 'lookups']);
        Route::get('items', [PriceListController::class, 'items']);
        Route::get('price-lists', [PriceListController::class, 'index']);
        Route::get('price-lists/{list}', [PriceListController::class, 'show']);
        Route::get('credit-requests', [CreditRequestController::class, 'index']);
        Route::get('dealers/{dealer}/credit', [DealerCreditController::class, 'show']);
        Route::get('dealers/{dealer}/credit-check', [DealerCreditController::class, 'check']);
        Route::get('dealers/{dealer}/prices', [DealerCreditController::class, 'prices']);
        Route::get('dealers/{dealer}/deposits', [DealerCreditController::class, 'deposits']);
        Route::get('dealers/{dealer}/suggested-order', [OrderController::class, 'suggested']);
        Route::get('orders', [OrderController::class, 'index']);
        Route::get('orders/{order}', [OrderController::class, 'show']);
        Route::get('deliveries/{delivery}', [ReturnController::class, 'delivery']);
        Route::get('returns', [ReturnController::class, 'index']);
        Route::get('returns/{return}', [ReturnController::class, 'show']);
        Route::get('collections', [CollectionController::class, 'index']);
        // DL-3a-2: ledger, ageing, DSO, health scores.
        Route::get('dealers/{dealer}/ledger', [LedgerController::class, 'ledger']);
        Route::get('dealers/{dealer}/health', [LedgerController::class, 'health']);
        Route::get('health', [LedgerController::class, 'healthList']);
        Route::get('ageing', [LedgerController::class, 'ageing']);
        Route::get('dso', [LedgerController::class, 'dso']);
        Route::get('collections/{collection}', [CollectionController::class, 'show'])->whereUlid('collection');

        Route::middleware('throttle:tenancy-sensitive')->group(function () {
            Route::post('price-lists', [PriceListController::class, 'store']);
            Route::patch('price-lists/{list}', [PriceListController::class, 'update']);
            // Unknown steps are refused by the controller, after the organization checks.
            Route::post('price-lists/{list}/{step}', [PriceListController::class, 'step']);
            Route::post('dealers/{dealer}/credit-requests', [DealerCreditController::class, 'requestChange']);
            Route::post('credit-requests/{creditRequest}/{step}', [CreditRequestController::class, 'step']);
            Route::post('dealers/{dealer}/deposits', [DealerCreditController::class, 'storeDeposit']);
            Route::post('dealers/{dealer}/deposits/{deposit}/reverse', [DealerCreditController::class, 'reverseDeposit']);
            Route::post('orders', [OrderController::class, 'store']);
            Route::patch('orders/{order}', [OrderController::class, 'update']);
            Route::post('orders/{order}/deliveries', [OrderController::class, 'deliver']);
            Route::post('orders/{order}/{step}', [OrderController::class, 'step']);
            Route::post('deliveries/{delivery}/returns', [ReturnController::class, 'store']);
            Route::post('returns/{return}/{step}', [ReturnController::class, 'step']);
            // DL-3a-1: collections (offline safe by op_id); unknown steps are refused by the controller.
            Route::post('collections', [CollectionController::class, 'store']);
            Route::post('collections/{collection}/slip', [CollectionController::class, 'slip'])->whereUlid('collection');
            Route::post('collections/{collection}/{step}', [CollectionController::class, 'step'])->whereUlid('collection');
        });
    });

/*
| A dealer's own prices, credit, deposit and orders in the client's portal (B2B2C):
| portal members only, with the portal, Dealer network and Dealer sales on.
*/
Route::middleware(['auth:sanctum', 'org', 'module:client_portal', 'module:dealer_network', 'module:dealer_sales'])
    ->group(function () {
        Route::get('portal/dealer-sales', [PortalDealerSalesController::class, 'show']);
        Route::get('portal/dealer-sales/orders', [PortalDealerSalesController::class, 'orders']);
        Route::get('portal/dealer-sales/statement', [PortalDealerSalesController::class, 'statement']);
    });
