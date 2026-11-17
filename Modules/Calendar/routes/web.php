<?php

use Illuminate\Support\Facades\Route;
use Modules\Calendar\Http\Controllers\PictureController;

// An event's picture: only through a short-lived signed link, made after the person's access was checked.
// Module downloads live under files/ (the app shell's catch-all route leaves it alone).
Route::get('files/calendar/{organization}/{event}', [PictureController::class, 'show'])
    ->middleware('signed:relative')
    ->name('calendar.pictures.show');
