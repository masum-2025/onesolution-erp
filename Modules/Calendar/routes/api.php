<?php

use Illuminate\Support\Facades\Route;
use Modules\Calendar\Http\Controllers\CalendarController;
use Modules\Calendar\Http\Controllers\EventController;
use Modules\Calendar\Http\Controllers\HolidayController;
use Modules\Calendar\Http\Controllers\PortalCalendarController;

/*
| Calendar API (loaded by CalendarServiceProvider under /api, group "api"):
| a signed-in organization context and the calendar on (403 otherwise); the
| permission is checked in each controller at the unit in the address.
*/

Route::middleware(['auth:sanctum', 'org', 'module:calendar'])
    ->prefix('organizations/{organization}/calendar')
    ->group(function () {
        Route::get('setup', [CalendarController::class, 'setup']);
        Route::get('agenda', [CalendarController::class, 'agenda']);
        Route::get('events/{event}', [EventController::class, 'show']);
        Route::get('public-holidays', [HolidayController::class, 'publicList']);

        Route::middleware('throttle:calendar-writes')->group(function () {
            Route::post('events', [EventController::class, 'store']);
            Route::patch('events/{event}', [EventController::class, 'update']);
            Route::delete('events/{event}', [EventController::class, 'destroy']);
            Route::delete('events/{event}/picture', [EventController::class, 'removePicture']);
            Route::post('holidays', [HolidayController::class, 'store']);
            Route::delete('holidays/{target}/{holiday}', [HolidayController::class, 'destroy'])->whereIn('target', ['school', 'staff']);
            Route::post('public-holidays/import', [HolidayController::class, 'import']);
        });
        Route::post('events/{event}/picture', [EventController::class, 'setPicture'])->middleware('throttle:calendar-uploads');
    });

/*
| A student's (or their child's) calendar in the client's portal (B2B2C):
| portal members only, with the portal, Education and the calendar on.
*/
Route::middleware(['auth:sanctum', 'org', 'module:client_portal', 'module:education', 'module:calendar'])
    ->get('portal/calendar', [PortalCalendarController::class, 'index']);
