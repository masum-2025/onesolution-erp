<?php

use Illuminate\Support\Facades\Route;
use Modules\DealerNetwork\Http\Controllers\DealerController;

// A dealer's paper: only through a short-lived signed link from the dealer.
// Module downloads live under files/ (the app shell's catch-all route leaves it alone).
Route::get('files/dealer-network/{organization}/{file}', [DealerController::class, 'download'])
    ->middleware('signed:relative')
    ->name('dealer_network.files.download');
