<?php

use Illuminate\Support\Facades\Route;
use Modules\OnlineExam\Http\Controllers\QuestionImageController;

// A question's image: only through a short-lived signed link, made after the person's access was checked.
// Module downloads live under files/ (the app shell's catch-all route leaves it alone).
Route::get('files/online-exam/{organization}/{question}', [QuestionImageController::class, 'show'])
    ->middleware('signed:relative')
    ->name('online_exam.images.show');
