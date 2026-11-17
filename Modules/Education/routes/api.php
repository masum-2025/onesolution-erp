<?php

use Illuminate\Support\Facades\Route;
use Modules\Education\Http\Controllers\AdmissionController;
use Modules\Education\Http\Controllers\AdmissionRoundController;
use Modules\Education\Http\Controllers\DocumentController;
use Modules\Education\Http\Controllers\DocumentTemplateController;
use Modules\Education\Http\Controllers\EnrollmentController;
use Modules\Education\Http\Controllers\FieldController;
use Modules\Education\Http\Controllers\OverviewController;
use Modules\Education\Http\Controllers\PromotionController;
use Modules\Education\Http\Controllers\ReportController;
use Modules\Education\Http\Controllers\SetupController;
use Modules\Education\Http\Controllers\SetupStepsController;
use Modules\Education\Http\Controllers\StructureController;
use Modules\Education\Http\Controllers\StudentController;
use Modules\Education\Http\Controllers\VerifyController;

/*
| Education API (loaded by EducationServiceProvider under /api, group "api"):
| a signed-in organization context, Education on there (403 otherwise), and
| the permission checked in each controller at the unit in the address.
| Unknown structure kinds and presets are a 404 in the controller, after the
| organization check (parameters are not constrained in the address).
*/

Route::middleware(['auth:sanctum', 'org', 'module:education'])
    ->prefix('organizations/{organization}/education')
    ->group(function () {
        Route::get('setup', [SetupController::class, 'show']);
        Route::get('overview', OverviewController::class);
        // Students on the roll per section by gender (EDU-16).
        Route::get('reports/student-counts', [ReportController::class, 'counts']);
        Route::get('setup-steps', SetupStepsController::class);
        Route::get('structure/{kind}', [StructureController::class, 'index']);
        Route::get('fields', [FieldController::class, 'index']);
        Route::get('students', [StudentController::class, 'index']);
        Route::get('students/{student}', [StudentController::class, 'show']);
        Route::get('sections/{section}/students', [EnrollmentController::class, 'roster']);
        Route::get('admission-rounds', [AdmissionRoundController::class, 'index']);
        Route::get('admissions', [AdmissionController::class, 'index']);
        Route::get('admissions/{admission}', [AdmissionController::class, 'show']);
        Route::get('promotions', [PromotionController::class, 'index']);
        Route::get('promotions/{batch}', [PromotionController::class, 'show']);
        Route::get('document-templates', [DocumentTemplateController::class, 'index']);
        Route::get('document-templates/{template}', [DocumentTemplateController::class, 'show']);
        Route::get('document-assets', [DocumentTemplateController::class, 'assets']);
        Route::get('documents', [DocumentController::class, 'index']);
        Route::get('documents/{document}', [DocumentController::class, 'show']);
        // Filling a design with a student's values: often while designing.
        Route::post('document-templates/{template}/preview', [DocumentTemplateController::class, 'preview'])->middleware('throttle:education-preview');
        // Checking a file and then making it: a few per minute.
        Route::post('students/import', [StudentController::class, 'import'])->middleware('throttle:education-import');

        Route::middleware('throttle:tenancy-sensitive')->group(function () {
            Route::post('promotions', [PromotionController::class, 'store']);
            Route::post('promotions/{batch}/lines', [PromotionController::class, 'decide']);
            // Unknown steps are refused by the controller, after the organization checks.
            Route::post('promotions/{batch}/{step}', [PromotionController::class, 'step']);

            Route::post('presets/{preset}/apply', [SetupController::class, 'applyPreset']);
            Route::post('structure/{kind}', [StructureController::class, 'store']);
            Route::patch('structure/{kind}/{id}', [StructureController::class, 'update']);
            Route::delete('structure/{kind}/{id}', [StructureController::class, 'destroy']);
            Route::post('fields', [FieldController::class, 'store']);
            Route::patch('fields/{field}', [FieldController::class, 'update']);

            Route::post('students', [StudentController::class, 'store']);
            Route::patch('students/{student}', [StudentController::class, 'update']);
            Route::post('students/{student}/leave', [StudentController::class, 'leave']);
            Route::post('students/{student}/guardians', [StudentController::class, 'linkGuardian']);
            Route::patch('students/{student}/guardians/{guardian}', [StudentController::class, 'updateGuardian']);
            Route::delete('students/{student}/guardians/{guardian}', [StudentController::class, 'unlinkGuardian']);
            Route::post('students/{student}/photo', [StudentController::class, 'storePhoto']);

            Route::post('enrollments/{enrollment}/place', [EnrollmentController::class, 'place']);
            Route::post('sections/{section}/rolls', [EnrollmentController::class, 'renumber']);

            Route::post('admissions', [AdmissionController::class, 'store']);
            Route::patch('admissions/{admission}', [AdmissionController::class, 'update']);
            Route::post('admissions/{admission}/step', [AdmissionController::class, 'step']);
            Route::post('admissions/{admission}/admit', [AdmissionController::class, 'admit']);
            Route::post('admissions/{admission}/score', [AdmissionController::class, 'score']);
            Route::post('admissions/{admission}/fee-taken', [AdmissionController::class, 'feeTaken']);
            Route::post('admission-rounds', [AdmissionRoundController::class, 'store']);
            Route::patch('admission-rounds/{round}', [AdmissionRoundController::class, 'update']);
            Route::post('admission-rounds/{round}/step', [AdmissionRoundController::class, 'step']);

            Route::post('document-templates', [DocumentTemplateController::class, 'store']);
            Route::patch('document-templates/{template}', [DocumentTemplateController::class, 'update']);
            Route::post('document-templates/presets/{preset}/apply', [DocumentTemplateController::class, 'applyPreset']);
            Route::post('document-assets', [DocumentTemplateController::class, 'storeAsset']);
            Route::patch('document-assets/{asset}', [DocumentTemplateController::class, 'updateAsset']);
            Route::post('documents', [DocumentController::class, 'store']);
            Route::post('documents/{document}/revoke', [DocumentController::class, 'revoke']);
        });
    });

// The public check behind a document's QR code: no sign-in, a few a minute per address,
// one answer for every code that does not verify (VerifyController).
Route::get('public/education/verify/{organization}/{code}', VerifyController::class)->middleware('throttle:education-verify');
