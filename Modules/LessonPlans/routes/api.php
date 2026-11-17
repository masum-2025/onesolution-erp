<?php

use Illuminate\Support\Facades\Route;
use Modules\LessonPlans\Http\Controllers\PlanController;
use Modules\LessonPlans\Http\Controllers\PortalLessonPlanController;
use Modules\LessonPlans\Http\Controllers\ProgressController;
use Modules\LessonPlans\Http\Controllers\SyllabusController;

/*
| Lesson plans API (loaded by LessonPlansServiceProvider under /api, group
| "api"): a signed-in organization context, Education and lesson plans on
| there (403 otherwise), and the permission checked in each controller at
| the unit in the address.
*/

Route::middleware(['auth:sanctum', 'org', 'module:education', 'module:lesson_plans'])
    ->prefix('organizations/{organization}/lesson-plans')
    ->group(function () {
        Route::get('setup', [SyllabusController::class, 'setup']);
        Route::get('syllabi', [SyllabusController::class, 'index']);
        Route::get('syllabi/{syllabus}', [SyllabusController::class, 'show']);
        Route::get('plan', [PlanController::class, 'show']);
        Route::get('plan/links', [PlanController::class, 'links']);
        Route::get('progress', [ProgressController::class, 'index']);

        Route::middleware('throttle:lesson-plans-writes')->group(function () {
            Route::post('syllabi', [SyllabusController::class, 'store']);
            Route::patch('syllabi/{syllabus}', [SyllabusController::class, 'update']);
            Route::delete('syllabi/{syllabus}', [SyllabusController::class, 'destroy']);
            Route::delete('syllabi/{syllabus}/file', [SyllabusController::class, 'removeFile']);
            Route::post('syllabi/{syllabus}/lessons', [SyllabusController::class, 'addLessons']);
            Route::patch('lessons/{lesson}', [SyllabusController::class, 'updateLesson']);
            Route::delete('lessons/{lesson}', [SyllabusController::class, 'destroyLesson']);
            Route::post('lessons/{lesson}/topics', [SyllabusController::class, 'addTopics']);
            Route::patch('topics/{topic}', [SyllabusController::class, 'updateTopic']);
            Route::delete('topics/{topic}', [SyllabusController::class, 'destroyTopic']);

            Route::put('plan/topics/{topic}/dates', [PlanController::class, 'dates']);
            Route::post('plan/topics/{topic}/done', [PlanController::class, 'done']);
            Route::delete('plan/topics/{topic}/done', [PlanController::class, 'undo']);
        });
        Route::post('syllabi/{syllabus}/file', [SyllabusController::class, 'setFile'])->middleware('throttle:lesson-plans-uploads');
    });

/*
| What was taught, in the client's portal (B2B2C): portal members only, with
| the portal, Education and lesson plans on.
*/
Route::middleware(['auth:sanctum', 'org', 'module:client_portal', 'module:education', 'module:lesson_plans'])
    ->get('portal/lesson-plans', [PortalLessonPlanController::class, 'index']);
