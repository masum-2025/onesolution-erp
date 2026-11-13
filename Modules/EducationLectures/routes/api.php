<?php

use Illuminate\Support\Facades\Route;
use Modules\EducationLectures\Http\Controllers\HomeworkController;
use Modules\EducationLectures\Http\Controllers\LectureController;
use Modules\EducationLectures\Http\Controllers\LiveClassController;
use Modules\EducationLectures\Http\Controllers\PortalClassworkController;
use Modules\EducationLectures\Http\Controllers\PortalLectureController;

/*
| Class lectures API (loaded by EducationLecturesServiceProvider under /api,
| group "api"): a signed-in organization context, Education and lectures on
| there (403 otherwise), and the permission checked in each controller at
| the unit in the address.
*/

Route::middleware(['auth:sanctum', 'org', 'module:education', 'module:education_lectures'])
    ->prefix('organizations/{organization}')
    ->group(function () {
        Route::prefix('lectures')->group(function () {
            Route::get('setup', [LectureController::class, 'setup']);
            Route::get('/', [LectureController::class, 'index']);
            Route::get('{lecture}', [LectureController::class, 'show']);

            Route::middleware('throttle:education-lectures-writes')->group(function () {
                Route::post('/', [LectureController::class, 'store']);
                Route::patch('{lecture}', [LectureController::class, 'update']);
                Route::delete('{lecture}', [LectureController::class, 'destroy']);
                Route::post('{lecture}/publish', [LectureController::class, 'publish']);
                Route::post('{lecture}/approve', [LectureController::class, 'approve']);
                Route::post('{lecture}/withdraw', [LectureController::class, 'withdraw']);
                Route::delete('{lecture}/files/{file}', [LectureController::class, 'removeFile']);
            });
            Route::post('{lecture}/files', [LectureController::class, 'addFile'])->middleware('throttle:education-lectures-uploads');
        });

        // EDU-5: homework (given, answered, checked).
        Route::prefix('homework')->group(function () {
            Route::get('/', [HomeworkController::class, 'index']);
            Route::get('{homework}', [HomeworkController::class, 'show']);
            Route::get('{homework}/submissions', [HomeworkController::class, 'submissions']);

            Route::middleware('throttle:education-lectures-writes')->group(function () {
                Route::post('/', [HomeworkController::class, 'store']);
                Route::patch('{homework}', [HomeworkController::class, 'update']);
                Route::delete('{homework}', [HomeworkController::class, 'destroy']);
                Route::post('{homework}/withdraw', [HomeworkController::class, 'withdraw']);
                Route::post('{homework}/{step}', [HomeworkController::class, 'move'])->whereIn('step', ['publish', 'close', 'reopen']);
                Route::delete('{homework}/files/{file}', [HomeworkController::class, 'removeFile']);
                Route::post('{homework}/submissions/{submission}/check', [HomeworkController::class, 'check']);
            });
            Route::post('{homework}/files', [HomeworkController::class, 'addFile'])->middleware('throttle:education-lectures-uploads');
        });

        // EDU-5: live classes (a plain meeting link at a time).
        Route::prefix('live-classes')->group(function () {
            Route::get('/', [LiveClassController::class, 'index']);
            Route::get('{liveClass}', [LiveClassController::class, 'show']);
            Route::get('{liveClass}/attendance', [LiveClassController::class, 'attendance']);

            Route::middleware('throttle:education-lectures-writes')->group(function () {
                Route::post('/', [LiveClassController::class, 'store']);
                Route::patch('{liveClass}', [LiveClassController::class, 'update']);
                Route::post('{liveClass}/cancel', [LiveClassController::class, 'cancel']);
                Route::post('{liveClass}/attendance', [LiveClassController::class, 'markAttendance']);
            });
        });
    });

/*
| A student's (or their child's) lectures, homework and live classes in the
| client's portal (B2B2C): portal members only, with the portal, Education
| and lectures on.
*/
Route::middleware(['auth:sanctum', 'org', 'module:client_portal', 'module:education', 'module:education_lectures'])
    ->prefix('portal')
    ->group(function () {
        Route::get('lectures', [PortalLectureController::class, 'index']);
        Route::get('homework', [PortalClassworkController::class, 'homework']);
        Route::get('live-classes', [PortalClassworkController::class, 'liveClasses']);

        Route::middleware('throttle:education-lectures-writes')->group(function () {
            Route::post('homework/{homework}/submission', [PortalClassworkController::class, 'submit']);
            Route::delete('homework/{homework}/submission/files/{file}', [PortalClassworkController::class, 'removeFile']);
            Route::post('live-classes/{liveClass}/join', [PortalClassworkController::class, 'join']);
        });
        Route::post('homework/{homework}/submission/files', [PortalClassworkController::class, 'addFile'])->middleware('throttle:education-lectures-uploads');
    });
