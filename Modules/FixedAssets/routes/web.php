<?php

use Illuminate\Support\Facades\Route;
use Modules\FixedAssets\Http\Controllers\FileController;

// An asset's bill or photo: only through a short-lived signed link, made after fixed_assets.view was checked.
// Module downloads live under files/ (the app shell's catch-all route leaves it alone).
Route::get('files/fixed-assets/{organization}/{asset}', [FileController::class, 'show'])
    ->middleware('signed:relative')
    ->name('fixed_assets.files.show');
