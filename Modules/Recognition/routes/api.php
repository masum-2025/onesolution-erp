<?php

use Illuminate\Support\Facades\Route;
use Modules\Recognition\Http\Controllers\AwardController;
use Modules\Recognition\Http\Controllers\AwardTypeController;
use Modules\Recognition\Http\Controllers\PortalAwardController;

/*
| Recognition API (loaded by RecognitionServiceProvider under /api, group
| "api"): a signed-in organization context and the module on (403
| otherwise); the permission is checked in each controller at the unit in
| the address.
*/

Route::middleware(['auth:sanctum', 'org', 'module:recognition'])
    ->prefix('organizations/{organization}/recognition')
    ->group(function () {
        Route::get('setup', [AwardController::class, 'setup']);
        Route::get('types', [AwardTypeController::class, 'index']);
        Route::get('awards', [AwardController::class, 'index']);
        Route::get('awards/report', [AwardController::class, 'report'])->middleware('throttle:tenancy-sensitive');
        Route::get('awards/{award}', [AwardController::class, 'show']);
        Route::get('people', [AwardController::class, 'people']);

        Route::middleware('throttle:recognition-writes')->group(function () {
            Route::post('types', [AwardTypeController::class, 'store']);
            Route::post('types/defaults', [AwardTypeController::class, 'defaults']);
            Route::patch('types/{type}', [AwardTypeController::class, 'update']);
            Route::post('awards', [AwardController::class, 'store']);
            Route::patch('awards/{award}', [AwardController::class, 'update']);
            Route::post('awards/{award}/approve', [AwardController::class, 'approve']);
            Route::post('awards/{award}/reject', [AwardController::class, 'reject']);
            Route::post('awards/{award}/cancel', [AwardController::class, 'cancel']);
            Route::post('awards/{award}/web', [AwardController::class, 'web']);
        });
    });

/*
| A person's own awards (or the child's) in the client's portal (B2B2C):
| portal members only, with the portal and Recognition on.
*/
Route::middleware(['auth:sanctum', 'org', 'module:client_portal', 'module:recognition'])
    ->prefix('portal/awards')
    ->group(function () {
        Route::get('/', [PortalAwardController::class, 'index']);
        Route::post('{award}/consent', [PortalAwardController::class, 'consent'])->middleware('throttle:recognition-consents');
    });
