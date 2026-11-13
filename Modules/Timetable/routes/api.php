<?php

use Illuminate\Support\Facades\Route;
use Modules\Timetable\Http\Controllers\PortalRoutineController;
use Modules\Timetable\Http\Controllers\RoutineController;
use Modules\Timetable\Http\Controllers\SettingsController;

/*
| Class routine API (loaded by TimetableServiceProvider under /api, group
| "api"): a signed-in organization context, Education and the routine on
| there (403 otherwise), and the permission checked in each controller at
| the unit in the address.
*/

Route::middleware(['auth:sanctum', 'org', 'module:education', 'module:timetable'])
    ->prefix('organizations/{organization}/timetable')
    ->group(function () {
        Route::get('setup', [RoutineController::class, 'setup']);
        Route::get('bells', [SettingsController::class, 'bellSchedules']);
        Route::get('rooms', [SettingsController::class, 'rooms']);
        Route::get('clashes', [RoutineController::class, 'clashes']);
        Route::get('mine', [RoutineController::class, 'mine']);
        Route::get('teachers/{employee}', [RoutineController::class, 'teacherWeek']);
        Route::get('rooms/{room}/week', [RoutineController::class, 'roomWeek']);
        Route::get('routines/{timetable}', [RoutineController::class, 'show']);

        Route::middleware('throttle:timetable-writes')->group(function () {
            Route::post('bells', [SettingsController::class, 'storeBellSchedule']);
            Route::patch('bells/{schedule}', [SettingsController::class, 'updateBellSchedule']);
            Route::delete('bells/{schedule}', [SettingsController::class, 'destroyBellSchedule']);
            Route::post('rooms', [SettingsController::class, 'storeRoom']);
            Route::patch('rooms/{room}', [SettingsController::class, 'updateRoom']);
            Route::delete('rooms/{room}', [SettingsController::class, 'destroyRoom']);

            Route::post('routines', [RoutineController::class, 'store']);
            Route::patch('routines/{timetable}', [RoutineController::class, 'update']);
            Route::post('routines/{timetable}/publish', [RoutineController::class, 'publish']);
            Route::post('routines/{timetable}/copy', [RoutineController::class, 'copy']);
            Route::post('routines/{timetable}/slots', [RoutineController::class, 'storeSlot']);
            Route::patch('routines/{timetable}/slots/{slot}', [RoutineController::class, 'updateSlot']);
            Route::delete('routines/{timetable}/slots/{slot}', [RoutineController::class, 'destroySlot']);
        });
        // Asked on every drag: its own, larger allowance.
        Route::post('routines/{timetable}/check', [RoutineController::class, 'check'])->middleware('throttle:timetable-checks');
    });

/*
| A student's (or their child's) routine in the client's portal (B2B2C):
| portal members only, with the portal, Education and the routine on.
*/
Route::middleware(['auth:sanctum', 'org', 'module:client_portal', 'module:education', 'module:timetable'])
    ->get('portal/timetable', [PortalRoutineController::class, 'show']);
