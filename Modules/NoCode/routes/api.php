<?php

use Illuminate\Support\Facades\Route;
use Modules\NoCode\Http\Controllers\AppController;

/*
| No-code apps API (loaded by NoCodeServiceProvider under /api, group "api"):
| a signed-in organization context and the module on there (403 otherwise);
| the permission is checked in the controller at the unit's company.
*/

Route::middleware(['auth:sanctum', 'org', 'module:nocode'])
    ->prefix('organizations/{organization}/nocode')
    ->group(function () {
        Route::get('apps', [AppController::class, 'index']);

        Route::middleware('throttle:nocode-writes')->group(function () {
            Route::post('installs', [AppController::class, 'store']);
            Route::post('installs/{install}/upgrade', [AppController::class, 'upgrade'])->whereUlid('install');
            Route::post('installs/{install}/switch', [AppController::class, 'switch'])->whereUlid('install');
        });
    });
