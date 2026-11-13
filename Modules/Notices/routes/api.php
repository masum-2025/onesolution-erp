<?php

use Illuminate\Support\Facades\Route;
use Modules\Notices\Http\Controllers\BoardController;
use Modules\Notices\Http\Controllers\NoticeController;
use Modules\Notices\Http\Controllers\TemplateController;

/*
| Notices API (loaded by NoticesServiceProvider under /api, group "api"): a
| signed-in organization context and the module on there (403 otherwise);
| the permission is checked in each controller at the unit in the address.
*/

Route::middleware(['auth:sanctum', 'org', 'module:notices'])
    ->prefix('organizations/{organization}/notices')
    ->group(function () {
        Route::get('setup', [NoticeController::class, 'setup']);
        Route::get('templates', [TemplateController::class, 'index']);
        Route::get('/', [NoticeController::class, 'index']);
        Route::get('{notice}', [NoticeController::class, 'show']);
        Route::get('{notice}/estimate', [NoticeController::class, 'estimate']);
        Route::get('{notice}/recipients', [NoticeController::class, 'recipients']);

        Route::middleware('throttle:notices-writes')->group(function () {
            Route::post('templates', [TemplateController::class, 'store']);
            Route::patch('templates/{template}', [TemplateController::class, 'update']);
            Route::delete('templates/{template}', [TemplateController::class, 'destroy']);

            Route::post('/', [NoticeController::class, 'store']);
            Route::patch('{notice}', [NoticeController::class, 'update']);
            Route::delete('{notice}', [NoticeController::class, 'destroy']);
            Route::post('{notice}/cancel', [NoticeController::class, 'cancel']);
        });
        // Sending reaches many people at once (SMS costs money): its own, small allowance.
        Route::post('{notice}/send', [NoticeController::class, 'send'])->middleware('throttle:notices-send');
    });

/*
| One's own notice board in the current organization context: staff at
| /notice-board, students and guardians in the client's portal (B2B2C) at
| /portal/notices with the portal on. The same rows: only one's own.
*/
$board = function () {
    Route::get('/', [BoardController::class, 'index']);
    Route::get('unread', [BoardController::class, 'unread']);
    Route::post('{recipient}/read', [BoardController::class, 'read'])->middleware('throttle:notices-reads');
    Route::post('{recipient}/acknowledge', [BoardController::class, 'acknowledge'])->middleware('throttle:notices-reads');
};
Route::middleware(['auth:sanctum', 'org', 'module:notices'])->prefix('notice-board')->group($board);
Route::middleware(['auth:sanctum', 'org', 'module:client_portal', 'module:notices'])->prefix('portal/notices')->group($board);
