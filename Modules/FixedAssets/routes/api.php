<?php

use Illuminate\Support\Facades\Route;
use Modules\FixedAssets\Http\Controllers\AssetController;
use Modules\FixedAssets\Http\Controllers\CategoryController;
use Modules\FixedAssets\Http\Controllers\DepreciationController;
use Modules\FixedAssets\Http\Controllers\DisposalController;
use Modules\FixedAssets\Http\Controllers\HandoverController;
use Modules\FixedAssets\Http\Controllers\PortalAssetsController;
use Modules\FixedAssets\Http\Controllers\ReportController;

/*
| Fixed assets API (loaded by FixedAssetsServiceProvider under /api, group
| "api"): a signed-in organization context and the module on (403
| otherwise); the permission is checked in each controller at the unit in
| the address.
*/

Route::middleware(['auth:sanctum', 'org', 'module:fixed_assets'])
    ->prefix('organizations/{organization}/fixed-assets')
    ->group(function () {
        Route::get('setup', [ReportController::class, 'setup']);
        Route::get('reports/summary', [ReportController::class, 'summary']);
        Route::get('my', [ReportController::class, 'mine']);

        Route::get('categories', [CategoryController::class, 'index']);
        Route::get('assets', [AssetController::class, 'index']);
        Route::get('assets/lookup', [AssetController::class, 'lookup']);
        Route::get('assets/labels', [AssetController::class, 'labels']);
        Route::get('assets/{asset}', [AssetController::class, 'show']);
        Route::get('assets/{asset}/document', [AssetController::class, 'documentLink']);
        Route::get('handovers', [HandoverController::class, 'index']);
        Route::get('holders', [HandoverController::class, 'holders']);
        Route::get('depreciation', [DepreciationController::class, 'index']);
        Route::get('depreciation/preview', [DepreciationController::class, 'preview']);
        Route::get('disposals', [DisposalController::class, 'index']);

        Route::middleware('throttle:fixed-assets-writes')->group(function () {
            Route::post('categories', [CategoryController::class, 'store']);
            Route::post('categories/defaults', [CategoryController::class, 'defaults']);
            Route::patch('categories/{category}', [CategoryController::class, 'update']);

            Route::post('assets', [AssetController::class, 'store']);
            Route::patch('assets/{asset}', [AssetController::class, 'update']);
            Route::delete('assets/{asset}', [AssetController::class, 'destroy']);
            Route::delete('assets/{asset}/document', [AssetController::class, 'removeDocument']);

            Route::post('assets/{asset}/assign', [HandoverController::class, 'assign']);
            Route::post('assets/{asset}/return', [HandoverController::class, 'receive']);
            Route::post('assets/{asset}/move', [HandoverController::class, 'move']);
            Route::post('assets/{asset}/maintenance', [HandoverController::class, 'maintain']);

            Route::post('assets/{asset}/disposals', [DisposalController::class, 'store']);
            Route::post('disposals/{disposal}/approve', [DisposalController::class, 'approve']);
            Route::post('disposals/{disposal}/reject', [DisposalController::class, 'reject']);
        });

        Route::post('assets/{asset}/document', [AssetController::class, 'setDocument'])->middleware('throttle:fixed-assets-uploads');
        Route::post('depreciation', [DepreciationController::class, 'store'])->middleware('throttle:fixed-assets-posts');
    });

/*
| What is lent to a student (and a guardian's view of the child's) in the
| client's portal (B2B2C): portal members only, with the portal, Education
| and fixed assets on.
*/
Route::middleware(['auth:sanctum', 'org', 'module:client_portal', 'module:education', 'module:fixed_assets'])
    ->get('portal/fixed-assets', [PortalAssetsController::class, 'index']);
