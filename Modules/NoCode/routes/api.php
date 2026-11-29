<?php

use Illuminate\Support\Facades\Route;
use Modules\NoCode\Http\Controllers\AppController;
use Modules\NoCode\Http\Controllers\FileController;
use Modules\NoCode\Http\Controllers\PortalRecordController;
use Modules\NoCode\Http\Controllers\RecordController;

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

        // VB-5b: an installed app's records, in the generated modules' shape ("{app}.view" / "{app}.manage" in the controller).
        Route::prefix('apps/{app}')->where(['app' => '[a-z][a-z0-9_]{1,30}', 'entity' => '[a-z][a-z0-9-]{1,40}'])->group(function () {
            Route::get('setup', [RecordController::class, 'setup']);
            Route::get('{entity}', [RecordController::class, 'index']);
            Route::get('{entity}/{record}', [RecordController::class, 'show'])->whereUlid('record');
            Route::get('{entity}/{record}/decisions', [RecordController::class, 'decisions'])->whereUlid('record');
            // VB-5c-2: papers on a record (opened through a short-lived signed link, routes/web.php).
            Route::get('{entity}/{record}/files', [FileController::class, 'index'])->whereUlid('record');
            Route::get('{entity}/{record}/files/{file}/link', [FileController::class, 'link'])->whereUlid(['record', 'file']);
            Route::middleware('throttle:nocode-records')->group(function () {
                Route::post('{entity}/{record}/files', [FileController::class, 'store'])->whereUlid('record');
                Route::delete('{entity}/{record}/files/{file}', [FileController::class, 'destroy'])->whereUlid(['record', 'file']);
                // VB-5b-2: a workflow step ("{app}.manage" or "{app}.approve", as the step says).
                Route::post('{entity}/{record}/steps/{step}', [RecordController::class, 'act'])->whereUlid('record')->where('step', '[a-z][a-z0-9_]{0,29}');
                Route::post('{entity}', [RecordController::class, 'store']);
                Route::patch('{entity}/{record}', [RecordController::class, 'update'])->whereUlid('record');
                Route::delete('{entity}/{record}', [RecordController::class, 'destroy'])->whereUlid('record');
            });
        });
    });

/*
| VB-5d-2: a person's own record of a no-code app in the company's portal (B2B2C): portal members
| only (the controller refuses everyone else with the same 404), the client portal and the module
| on, the app installed and on; read only.
*/
Route::middleware(['auth:sanctum', 'org', 'module:client_portal', 'module:nocode', 'throttle:nocode-portal'])
    ->prefix('portal/no-code/{app}/{entity}/{subject}')
    ->where(['app' => '[a-z][a-z0-9_]{1,30}', 'entity' => '[a-z][a-z0-9-]{1,40}', 'subject' => '[0-9A-Za-z]{26}', 'child' => '[a-z][a-z0-9-]{1,40}'])
    ->group(function () {
        Route::get('/', [PortalRecordController::class, 'show']);
        Route::get('{child}', [PortalRecordController::class, 'children']);
    });
