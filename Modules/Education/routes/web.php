<?php

use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Modules\Education\Http\Controllers\AdmissionController;
use Modules\Education\Http\Controllers\AdmissionPayController;
use Modules\Education\Http\Controllers\DocumentController;
use Modules\Education\Http\Controllers\DocumentTemplateController;
use Modules\Education\Http\Controllers\StudentController;

// A student's photo: only through a short-lived signed link given with the student.
// Module files live under files/ (the app shell's catch-all route leaves it alone).
Route::get('files/education/{organization}/{student}/photo', [StudentController::class, 'photo'])
    ->middleware('signed:relative')
    ->name('education.photo');

// Images of document designs and the photo copied onto an issued document: signed, thirty minutes (to design or print).
Route::get('files/education/{organization}/assets/{asset}', [DocumentTemplateController::class, 'assetFile'])
    ->middleware('signed:relative')
    ->name('education.document-asset');
Route::get('files/education/{organization}/documents/{document}/photo', [DocumentController::class, 'photo'])
    ->middleware('signed:relative')
    ->name('education.document-photo');

/*
| EDU-3a: an online application's fee, "/pay/admissions/{company}/{admission}" (for the
| applicant, no sign-in; no session or cookie is started). The signature checked in
| the controller is the proof; limited per address.
*/
// A photo or paper sent with an online application: signed, a few minutes, given to people with education.admit.
Route::get('files/education/{organization}/admission-files/{file}', [AdmissionController::class, 'file'])
    ->middleware('signed:relative')
    ->name('education.admission-file');

$public = [StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class, AddQueuedCookiesToResponse::class];
$ulid = '[0-9A-Za-z]{26}';
Route::get('pay/admissions/{organization}/{admission}', [AdmissionPayController::class, 'show'])
    ->where(['organization' => $ulid, 'admission' => $ulid])->middleware('throttle:education-admission-pay')->withoutMiddleware($public)->name('education.admission-pay');
Route::post('pay/admissions/{organization}/{admission}', [AdmissionPayController::class, 'start'])
    ->where(['organization' => $ulid, 'admission' => $ulid])->middleware('throttle:education-admission-pay')->withoutMiddleware($public)->name('education.admission-pay.start');
