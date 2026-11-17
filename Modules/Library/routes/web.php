<?php

use Illuminate\Support\Facades\Route;
use Modules\Library\Http\Controllers\FileController;

// A cover or e-book: only through a short-lived signed link, made after the person's access was checked.
// Module downloads live under files/ (the app shell's catch-all route leaves it alone).
Route::get('files/library/{organization}/{kind}/{id}', [FileController::class, 'show'])
    ->whereIn('kind', ['book', 'ebook', 'ebook_cover'])
    ->middleware('signed:relative')
    ->name('library.files.show');
