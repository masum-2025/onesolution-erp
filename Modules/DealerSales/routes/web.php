<?php

use Illuminate\Support\Facades\Route;
use Modules\DealerSales\Http\Controllers\CollectionController;

// A collection's deposit slip or cheque photo: only through a short-lived signed link (DL-3a-1).
// Module downloads live under files/ (the app shell's catch-all route leaves it alone).
Route::get('files/dealer-sales/{organization}/{collection}', [CollectionController::class, 'download'])
    ->middleware('signed:relative')
    ->name('dealer_sales.slips.download');
