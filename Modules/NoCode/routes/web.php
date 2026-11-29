<?php

use Illuminate\Support\Facades\Route;
use Modules\NoCode\Http\Controllers\FileController;

// VB-5c-2: a paper on a no-code record, only through a short-lived signed link (FileController::link).
// Module downloads live under files/ (the app shell's catch-all route leaves it alone).
Route::get('files/nocode/{organization}/{file}', [FileController::class, 'download'])
    ->middleware(['signed:relative', 'throttle:nocode-records'])
    ->name('nocode.files.download');
