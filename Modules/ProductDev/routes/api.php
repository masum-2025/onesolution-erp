<?php

use Illuminate\Support\Facades\Route;
use Modules\ProductDev\Http\Controllers\CostSheetController;
use Modules\ProductDev\Http\Controllers\SampleController;
use Modules\ProductDev\Http\Controllers\SetupController;
use Modules\ProductDev\Http\Controllers\TechPackController;

/*
| Product development API (loaded by ProductDevServiceProvider under /api,
| group "api"): a signed-in organization context, the module on there (403
| otherwise), and the permission checked in each controller at the record's
| unit. Styles and orders are FactoryErp's, reached through its StyleCosting.
*/

Route::middleware(['auth:sanctum', 'org', 'module:product_dev'])
    ->prefix('organizations/{organization}/product-dev')
    ->group(function () {
        Route::get('lookups', [SetupController::class, 'lookups']);
        Route::get('setup', [SetupController::class, 'index']);
        Route::get('presets', [SetupController::class, 'presets']);
        Route::get('styles/{style}/tech-packs', [TechPackController::class, 'index']);
        Route::get('tech-packs/{techPack}/files/{file}/link', [TechPackController::class, 'link']);
        Route::get('samples', [SampleController::class, 'index']);
        Route::get('samples/due', [SampleController::class, 'due']);
        Route::get('samples/{sample}', [SampleController::class, 'show']);
        Route::get('cost-sheets', [CostSheetController::class, 'index']);
        Route::get('cost-sheets/{costSheet}', [CostSheetController::class, 'show']);
        Route::get('styles/{style}/cost-sheets', [CostSheetController::class, 'ofStyle']);
        Route::get('orders', [CostSheetController::class, 'orders']);
        Route::get('orders/{order}/costing', [CostSheetController::class, 'costing']);

        Route::middleware('throttle:tenancy-sensitive')->group(function () {
            Route::post('sample-types', [SetupController::class, 'storeSampleType']);
            Route::patch('sample-types/{sampleType}', [SetupController::class, 'updateSampleType']);
            Route::post('cost-components', [SetupController::class, 'storeComponent']);
            Route::patch('cost-components/{component}', [SetupController::class, 'updateComponent']);
            Route::post('presets/{key}/apply', [SetupController::class, 'applyPreset']);

            Route::post('styles/{style}/tech-packs', [TechPackController::class, 'store']);
            Route::patch('tech-packs/{techPack}', [TechPackController::class, 'update']);
            Route::post('tech-packs/{techPack}/release', [TechPackController::class, 'release']);
            Route::post('tech-packs/{techPack}/files', [TechPackController::class, 'upload']);
            Route::delete('tech-packs/{techPack}/files/{file}', [TechPackController::class, 'removeFile']);

            Route::post('samples', [SampleController::class, 'store']);
            Route::patch('samples/{sample}', [SampleController::class, 'update']);
            // Unknown steps are refused by the controller, after the organization checks.
            Route::post('samples/{sample}/{step}', [SampleController::class, 'step']);

            Route::post('styles/{style}/cost-sheets', [CostSheetController::class, 'store']);
            Route::patch('cost-sheets/{costSheet}', [CostSheetController::class, 'update']);
            Route::post('cost-sheets/{costSheet}/{step}', [CostSheetController::class, 'step']);
        });
    });
