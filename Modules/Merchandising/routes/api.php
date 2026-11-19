<?php

use Illuminate\Support\Facades\Route;
use Modules\Merchandising\Http\Controllers\InquiryController;
use Modules\Merchandising\Http\Controllers\OrderController;
use Modules\Merchandising\Http\Controllers\QuotationController;
use Modules\Merchandising\Http\Controllers\TnaController;

/*
| Merchandising API (loaded by MerchandisingServiceProvider under /api,
| group "api"): a signed-in organization context, the module on there (403
| otherwise), and the permission checked in each controller at the record's
| unit. Factory orders are FactoryErp's, reached through its BuyerOrders.
*/

Route::middleware(['auth:sanctum', 'org', 'module:merchandising'])
    ->prefix('organizations/{organization}/merchandising')
    ->group(function () {
        Route::get('inquiries', [InquiryController::class, 'index']);
        Route::get('inquiries/{inquiry}', [InquiryController::class, 'show']);
        Route::get('orders', [OrderController::class, 'index']);
        Route::get('orders/{order}', [OrderController::class, 'show']);
        Route::get('tna-templates', [TnaController::class, 'templates']);
        Route::get('tna-templates/presets', [TnaController::class, 'presets']);
        Route::get('tna/due', [TnaController::class, 'due']);
        Route::get('lookups', [TnaController::class, 'lookups']);

        Route::middleware('throttle:tenancy-sensitive')->group(function () {
            Route::post('inquiries', [InquiryController::class, 'store']);
            Route::patch('inquiries/{inquiry}', [InquiryController::class, 'update']);
            Route::post('inquiries/{inquiry}/quotations', [InquiryController::class, 'quote']);
            // Unknown steps are refused by the controllers, after the organization checks.
            Route::post('inquiries/{inquiry}/{step}', [InquiryController::class, 'step']);
            Route::patch('quotations/{quotation}', [QuotationController::class, 'update']);
            Route::post('quotations/{quotation}/convert', [QuotationController::class, 'convert']);
            Route::post('quotations/{quotation}/{step}', [QuotationController::class, 'step']);
            Route::post('orders/{order}/amendments', [OrderController::class, 'amend']);
            Route::post('amendments/{amendment}/{step}', [OrderController::class, 'amendmentStep']);
            Route::post('orders/{order}/tna', [OrderController::class, 'tna']);
            Route::post('orders/{order}/tna/{step}', [OrderController::class, 'tna']);
            Route::post('orders/{order}/book-materials', [OrderController::class, 'book']);
            Route::post('tna-templates', [TnaController::class, 'storeTemplate']);
            Route::patch('tna-templates/{template}', [TnaController::class, 'updateTemplate']);
            Route::post('tna-templates/presets/{key}/apply', [TnaController::class, 'applyPreset']);
            Route::patch('tna-tasks/{task}', [TnaController::class, 'updateTask']);
        });
    });
