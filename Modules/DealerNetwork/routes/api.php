<?php

use Illuminate\Support\Facades\Route;
use Modules\DealerNetwork\Http\Controllers\DealerController;
use Modules\DealerNetwork\Http\Controllers\SetupController;

/*
| Dealer network API (loaded by DealerNetworkServiceProvider under /api,
| group "api"): a signed-in organization context, the module on there (403
| otherwise), and the permission checked in each controller at the record's
| unit; dealers only in the territories the person looks after.
*/

Route::middleware(['auth:sanctum', 'org', 'module:dealer_network'])
    ->prefix('organizations/{organization}/dealer-network')
    ->group(function () {
        Route::get('lookups', [SetupController::class, 'lookups']);
        Route::get('setup', [SetupController::class, 'index']);
        Route::get('presets', [SetupController::class, 'presets']);
        Route::get('territories', [SetupController::class, 'territories']);
        Route::get('assignments', [SetupController::class, 'assignments']);
        Route::get('dealers', [DealerController::class, 'index']);
        Route::get('dealers/{dealer}', [DealerController::class, 'show']);
        Route::get('dealers/{dealer}/files/{file}/link', [DealerController::class, 'link']);

        Route::middleware('throttle:tenancy-sensitive')->group(function () {
            Route::post('presets/{key}/apply', [SetupController::class, 'applyPreset']);
            Route::post('setup/{kind}', [SetupController::class, 'storeItem']);
            Route::patch('setup/{kind}/{item}', [SetupController::class, 'updateItem']);
            Route::delete('setup/{kind}/{item}', [SetupController::class, 'destroyLevel']);
            Route::post('territories', [SetupController::class, 'storeTerritory']);
            Route::patch('territories/{territory}', [SetupController::class, 'updateTerritory']);
            Route::post('assignments', [SetupController::class, 'storeAssignment']);
            Route::delete('assignments/{assignment}', [SetupController::class, 'destroyAssignment']);

            Route::post('dealers', [DealerController::class, 'store']);
            Route::patch('dealers/{dealer}', [DealerController::class, 'update']);
            Route::post('dealers/{dealer}/files', [DealerController::class, 'upload']);
            Route::delete('dealers/{dealer}/files/{file}', [DealerController::class, 'removeFile']);
            // Unknown steps are refused by the controller, after the organization checks.
            Route::post('dealers/{dealer}/{step}', [DealerController::class, 'step']);
        });
    });
