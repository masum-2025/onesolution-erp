<?php

use Illuminate\Support\Facades\Route;
use Modules\EducationExams\Http\Controllers\ExamController;
use Modules\EducationExams\Http\Controllers\MarkSheetController;
use Modules\EducationExams\Http\Controllers\PortalResultController;
use Modules\EducationExams\Http\Controllers\ReportCardController;
use Modules\EducationExams\Http\Controllers\ResultController;
use Modules\EducationExams\Http\Controllers\RoutineController;

/*
| Exams API (loaded by EducationExamsServiceProvider under /api, group
| "api"): a signed-in organization context, Education and exams on there
| (403 otherwise), and the permission checked in each controller at the
| unit in the address. Teachers save marks often: their own limit.
*/

Route::middleware(['auth:sanctum', 'org', 'module:education', 'module:education_exams'])
    ->prefix('organizations/{organization}/exams')
    ->group(function () {
        Route::get('setup', [ExamController::class, 'setup']);
        Route::get('/', [ExamController::class, 'index']);
        Route::get('sheets', [MarkSheetController::class, 'mine']);
        Route::get('sheets/{sheet}', [MarkSheetController::class, 'show']);
        Route::get('combinations', [ResultController::class, 'combinations']);
        Route::get('combinations/{combination}/results', [ResultController::class, 'combinationResults']);
        Route::get('combinations/{combination}/report-cards', [ReportCardController::class, 'combination']);
        Route::get('students', [ResultController::class, 'students'])->middleware('throttle:education-exams-search');
        Route::get('students/{student}/results', [ResultController::class, 'transcript']);
        Route::get('corrections', [ResultController::class, 'allCorrections']);
        Route::get('invigilation', [RoutineController::class, 'invigilation']);
        Route::get('{exam}', [ExamController::class, 'show']);
        Route::get('{exam}/sheets', [MarkSheetController::class, 'index']);
        Route::get('{exam}/results', [ResultController::class, 'exam']);
        Route::get('{exam}/report-cards', [ReportCardController::class, 'exam']);
        Route::get('{exam}/corrections', [ResultController::class, 'corrections']);
        Route::get('{exam}/routine', [RoutineController::class, 'show']);
        Route::get('{exam}/papers/{paper}/sittings', [RoutineController::class, 'sittings']);
        Route::get('{exam}/admit-cards', [RoutineController::class, 'admitCards']);

        Route::middleware('throttle:education-exams-marks')->group(function () {
            Route::put('sheets/{sheet}/marks', [MarkSheetController::class, 'save']);
            Route::post('sheets/{sheet}/submit', [MarkSheetController::class, 'submit']);
            // Exam attendance from a phone in the hall (EDU-4a).
            Route::put('{exam}/papers/{paper}/sittings', [RoutineController::class, 'saveSittings']);
        });

        Route::middleware('throttle:tenancy-sensitive')->group(function () {
            Route::post('schemes', [ExamController::class, 'storeScheme']);
            Route::patch('schemes/{scheme}', [ExamController::class, 'updateScheme']);
            Route::post('/', [ExamController::class, 'store']);
            Route::patch('{exam}', [ExamController::class, 'update']);
            Route::post('{exam}/status', [ExamController::class, 'status']);
            Route::post('{exam}/papers', [ExamController::class, 'storePaper']);
            Route::post('{exam}/papers/from-curriculum', [ExamController::class, 'fromCurriculum']);
            Route::patch('{exam}/papers/{paper}', [ExamController::class, 'updatePaper']);
            Route::delete('{exam}/papers/{paper}', [ExamController::class, 'deletePaper']);
            Route::put('{exam}/papers/{paper}/rooms', [RoutineController::class, 'saveRooms']);
            Route::post('{exam}/admit-cards', [RoutineController::class, 'issueAdmitCards']);
            Route::post('sheets/{sheet}/approve', [MarkSheetController::class, 'approve']);
            Route::post('sheets/{sheet}/send-back', [MarkSheetController::class, 'sendBack']);
            Route::post('sheets/{sheet}/assign', [MarkSheetController::class, 'assign']);
            Route::post('{exam}/results/compute', [ResultController::class, 'compute']);
            Route::post('{exam}/publish', [ResultController::class, 'publish']);
            Route::post('combinations', [ResultController::class, 'storeCombination']);
            Route::post('combinations/{combination}/publish', [ResultController::class, 'publishCombination']);
            Route::post('combinations/{combination}/send-results', [ReportCardController::class, 'sendCombination']);
            Route::post('{exam}/send-results', [ReportCardController::class, 'sendExam']);
            Route::post('sheets/{sheet}/corrections', [ResultController::class, 'requestCorrection']);
            Route::post('corrections/{correction}/approve', [ResultController::class, 'approveCorrection']);
            Route::post('corrections/{correction}/reject', [ResultController::class, 'rejectCorrection']);
        });
    });

/*
| A family's results in the client's portal (B2B2C): portal members only (the
| API refuses them everything else), with the portal, Education and exams on.
*/
Route::middleware(['auth:sanctum', 'org', 'module:client_portal', 'module:education', 'module:education_exams'])
    ->prefix('portal/results')
    ->group(function () {
        Route::get('/', [PortalResultController::class, 'show']);
        Route::get('admit-cards', [PortalResultController::class, 'admitCards']);
        Route::get('{result}/report-card', [PortalResultController::class, 'reportCard']);
    });
