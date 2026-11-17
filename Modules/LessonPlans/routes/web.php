<?php

use Illuminate\Support\Facades\Route;
use Modules\LessonPlans\Http\Controllers\FileController;

// A syllabus file: only through a short-lived signed link, made after the person's access was checked.
// Module downloads live under files/ (the app shell's catch-all route leaves it alone).
Route::get('files/lesson-plans/{organization}/{syllabus}', [FileController::class, 'show'])
    ->middleware('signed:relative')
    ->name('lesson_plans.files.show');
