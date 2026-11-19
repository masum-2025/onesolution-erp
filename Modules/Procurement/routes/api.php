<?php

use Illuminate\Support\Facades\Route;
use Modules\Procurement\Http\Controllers\OrderController;
use Modules\Procurement\Http\Controllers\RequisitionController;
use Modules\Procurement\Http\Controllers\RfqController;
use Modules\Procurement\Http\Controllers\SupplierController;

/*
| Procurement API (loaded by ProcurementServiceProvider under /api, group
| "api"): a signed-in organization context, the module on there (403
| otherwise), and the permission checked in each controller at the record's
| unit.
*/

Route::middleware(['auth:sanctum', 'org', 'module:procurement'])
    ->prefix('organizations/{organization}/procurement')
    ->group(function () {
        Route::get('requisitions', [RequisitionController::class, 'index']);
        Route::get('requisitions/{requisition}', [RequisitionController::class, 'show']);
        Route::get('rfqs', [RfqController::class, 'index']);
        Route::get('rfqs/{rfq}', [RfqController::class, 'show']);
        Route::get('rfqs/{rfq}/compare', [RfqController::class, 'compare']);
        Route::get('orders', [OrderController::class, 'index']);
        Route::get('orders/{order}', [OrderController::class, 'show']);
        Route::get('suppliers', [SupplierController::class, 'index']);
        Route::get('suppliers/{party}', [SupplierController::class, 'show']);
        Route::get('pending', [SupplierController::class, 'pending']);
        Route::get('lookups', [SupplierController::class, 'lookups']);

        Route::middleware('throttle:tenancy-sensitive')->group(function () {
            Route::post('requisitions', [RequisitionController::class, 'store']);
            Route::patch('requisitions/{requisition}', [RequisitionController::class, 'update']);
            // Unknown steps are refused by the controllers, after the organization checks.
            Route::post('requisitions/{requisition}/{step}', [RequisitionController::class, 'step']);
            Route::post('rfqs', [RfqController::class, 'store']);
            Route::patch('rfqs/{rfq}', [RfqController::class, 'update']);
            Route::post('rfqs/{rfq}/quotes', [RfqController::class, 'quote']);
            Route::post('rfqs/{rfq}/{step}', [RfqController::class, 'step']);
            Route::post('orders', [OrderController::class, 'store']);
            Route::patch('orders/{order}', [OrderController::class, 'update']);
            Route::post('orders/{order}/receive', [OrderController::class, 'receive']);
            Route::post('orders/{order}/{step}', [OrderController::class, 'step']);
            Route::post('receipts/{receipt}/bill', [OrderController::class, 'bill']);
            Route::patch('suppliers/{party}', [SupplierController::class, 'update']);
        });
    });
