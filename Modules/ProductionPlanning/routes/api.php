<?php

use Illuminate\Support\Facades\Route;
use Modules\ProductionPlanning\Http\Controllers\BoardController;
use Modules\ProductionPlanning\Http\Controllers\PlanController;
use Modules\ProductionPlanning\Http\Controllers\SetupController;

/*
| Production planning API (loaded by ProductionPlanningServiceProvider under
| /api, group "api"): a signed-in organization context, the module on there
| (403 otherwise), and the permission checked in each controller at the
| record's unit. Lines, orders and output are FactoryErp's, reached through
| its public services.
*/

Route::middleware(['auth:sanctum', 'org', 'module:production_planning'])
    ->prefix('organizations/{organization}/production-planning')
    ->group(function () {
        Route::get('lookups', [SetupController::class, 'lookups']);
        Route::get('setup', [SetupController::class, 'index']);
        Route::get('presets', [SetupController::class, 'presets']);
        Route::get('calendar-days', [SetupController::class, 'calendar']);
        Route::get('board', [BoardController::class, 'board']);
        Route::get('orders/unplanned', [BoardController::class, 'unplanned']);
        Route::get('late', [BoardController::class, 'late']);
        Route::get('mrp', [BoardController::class, 'mrp']);
        Route::get('plans', [PlanController::class, 'index']);
        Route::get('plans/{plan}', [PlanController::class, 'show']);
        Route::get('plans/{plan}/vs-actual', [PlanController::class, 'versusActual']);

        Route::middleware('throttle:tenancy-sensitive')->group(function () {
            Route::post('curves', [SetupController::class, 'storeCurve']);
            Route::patch('curves/{curve}', [SetupController::class, 'updateCurve']);
            Route::post('presets/{key}/apply', [SetupController::class, 'applyPreset']);
            Route::post('capacities', [SetupController::class, 'storeCapacity']);
            Route::patch('capacities/{capacity}', [SetupController::class, 'updateCapacity']);
            Route::delete('capacities/{capacity}', [SetupController::class, 'destroyCapacity']);
            Route::post('calendar-days', [SetupController::class, 'storeDay']);
            Route::patch('calendar-days/{day}', [SetupController::class, 'updateDay']);
            Route::delete('calendar-days/{day}', [SetupController::class, 'destroyDay']);

            Route::post('plans', [PlanController::class, 'store']);
            Route::patch('plans/{plan}', [PlanController::class, 'update']);
            // Unknown steps are refused by the controller, after the organization checks.
            Route::post('plans/{plan}/{step}', [PlanController::class, 'step']);
            Route::post('orders/{order}/requisition', [PlanController::class, 'requisition']);
        });
    });
