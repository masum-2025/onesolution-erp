<?php

use Illuminate\Support\Facades\Route;
use Modules\FactoryErp\Http\Controllers\BtbLcController;

// An L/C permit's scan: only through a short-lived signed link from the L/C.
// Module downloads live under files/ (the app shell's catch-all route leaves it alone).
Route::get('files/factory/{organization}/permits/{permit}', [BtbLcController::class, 'downloadPermit'])
    ->middleware('signed:relative')
    ->name('factory_erp.permits.download');
