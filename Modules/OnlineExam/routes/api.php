<?php

use Illuminate\Support\Facades\Route;
use Modules\OnlineExam\Http\Controllers\InstructionController;
use Modules\OnlineExam\Http\Controllers\PortalTestController;
use Modules\OnlineExam\Http\Controllers\QuestionController;
use Modules\OnlineExam\Http\Controllers\ResultController;
use Modules\OnlineExam\Http\Controllers\TestController;

/*
| Online exam API (loaded by OnlineExamServiceProvider under /api, group
| "api"): a signed-in organization context, Education and online exams on
| (403 otherwise), and the permission checked in each controller at the
| unit in the address.
*/

Route::middleware(['auth:sanctum', 'org', 'module:education', 'module:online_exam'])
    ->prefix('organizations/{organization}/online-exam')
    ->group(function () {
        Route::get('setup', [TestController::class, 'setup']);

        Route::get('instructions', [InstructionController::class, 'index']);
        Route::get('questions', [QuestionController::class, 'index']);
        Route::get('questions/{question}', [QuestionController::class, 'show']);
        Route::get('tests', [TestController::class, 'index']);
        Route::get('tests/{test}', [TestController::class, 'show']);
        Route::get('tests/{test}/results', [ResultController::class, 'index']);
        Route::get('tests/{test}/exam-parts', [ResultController::class, 'parts']);
        Route::get('attempts/{attempt}', [ResultController::class, 'show']);

        Route::middleware('throttle:online-exam-writes')->group(function () {
            Route::post('instructions', [InstructionController::class, 'store']);
            Route::patch('instructions/{instruction}', [InstructionController::class, 'update']);
            Route::delete('instructions/{instruction}', [InstructionController::class, 'destroy']);

            Route::post('questions', [QuestionController::class, 'store']);
            Route::patch('questions/{question}', [QuestionController::class, 'update']);
            Route::delete('questions/{question}', [QuestionController::class, 'destroy']);
            Route::delete('questions/{question}/image', [QuestionController::class, 'removeImage']);

            Route::post('tests', [TestController::class, 'store']);
            Route::patch('tests/{test}', [TestController::class, 'update']);
            Route::delete('tests/{test}', [TestController::class, 'destroy']);
            Route::post('tests/{test}/{step}', [TestController::class, 'move'])->whereIn('step', ['publish', 'close']);
            Route::post('tests/{test}/send-to-paper', [ResultController::class, 'send']);
            Route::post('attempts/{attempt}/mark', [ResultController::class, 'mark']);
        });
        Route::post('questions/{question}/image', [QuestionController::class, 'setImage'])->middleware('throttle:online-exam-uploads');
    });

/*
| A student's tests (and a guardian's view of the child's results) in the
| client's portal (B2B2C): portal members only, with the portal, Education
| and online exams on.
*/
Route::middleware(['auth:sanctum', 'org', 'module:client_portal', 'module:education', 'module:online_exam'])
    ->prefix('portal/online-exams')
    ->group(function () {
        Route::get('/', [PortalTestController::class, 'index']);
        Route::get('attempts/{attempt}', [PortalTestController::class, 'attempt']);
        Route::middleware('throttle:online-exam-writes')->group(function () {
            Route::post('{test}/start', [PortalTestController::class, 'start']);
            Route::post('attempts/{attempt}/submit', [PortalTestController::class, 'submit']);
        });
        Route::put('attempts/{attempt}/answers', [PortalTestController::class, 'answer'])->middleware('throttle:online-exam-answers');
    });
