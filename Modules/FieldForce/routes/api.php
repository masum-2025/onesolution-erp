<?php

use Illuminate\Support\Facades\Route;
use Modules\FieldForce\Http\Controllers\VisitController;

/*
| Field force API (loaded by FieldForceServiceProvider under /api, group
| "api"): a signed-in organization context, the module on there (403
| otherwise), and the permission checked in the controller.
*/

Route::middleware(['auth:sanctum', 'org', 'module:field_force'])
    ->prefix('organizations/{organization}/field-force')
    ->group(function () {
        Route::get('me/visits', [VisitController::class, 'mine']);
        Route::get('me/outlets', [VisitController::class, 'outlets']);
        Route::get('visits', [VisitController::class, 'index']);
        Route::get('visits/lookups', [VisitController::class, 'lookups']);

        Route::middleware('throttle:field-force-visit')->group(function () {
            Route::post('me/visits', [VisitController::class, 'start']);
            Route::post('me/visits/{visit}/finish', [VisitController::class, 'finish']);
        });
    });
