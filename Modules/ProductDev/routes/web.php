<?php

use Illuminate\Support\Facades\Route;
use Modules\ProductDev\Http\Controllers\TechPackController;

// A tech pack file: only through a short-lived signed link from the tech pack.
// Module downloads live under files/ (the app shell's catch-all route leaves it alone).
Route::get('files/product-dev/{organization}/{file}', [TechPackController::class, 'download'])
    ->middleware('signed:relative')
    ->name('product_dev.files.download');
