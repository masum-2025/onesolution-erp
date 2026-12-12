<?php

use Illuminate\Support\Facades\Route;
use Modules\Projects\Http\Controllers\FileController;

// A project's file (PJ-5): only through a short-lived signed link from the project or the portal.
// Module downloads live under files/ (the app shell's catch-all route leaves it alone).
Route::get('files/projects/{organization}/{file}', [FileController::class, 'download'])
    ->middleware('signed:relative')
    ->name('projects.files.download');
