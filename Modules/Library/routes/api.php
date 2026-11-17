<?php

use Illuminate\Support\Facades\Route;
use Modules\Library\Http\Controllers\BookController;
use Modules\Library\Http\Controllers\DeskController;
use Modules\Library\Http\Controllers\EbookController;
use Modules\Library\Http\Controllers\LoanController;
use Modules\Library\Http\Controllers\MemberController;
use Modules\Library\Http\Controllers\PortalLibraryController;
use Modules\Library\Http\Controllers\ReportController;

/*
| Library API (loaded by LibraryServiceProvider under /api, group "api"): a
| signed-in organization context and the library on (403 otherwise); the
| permission is checked in each controller at the unit in the address.
*/

Route::middleware(['auth:sanctum', 'org', 'module:library'])
    ->prefix('organizations/{organization}/library')
    ->group(function () {
        Route::get('setup', [ReportController::class, 'setup']);
        Route::get('reports/summary', [ReportController::class, 'summary']);
        Route::get('my', [PortalLibraryController::class, 'mine']);

        Route::get('books', [BookController::class, 'index']);
        Route::get('books/{book}', [BookController::class, 'show']);
        Route::get('members', [MemberController::class, 'index']);
        Route::get('members/candidates', [MemberController::class, 'candidates']);
        Route::get('members/{member}', [MemberController::class, 'show']);
        Route::get('loans', [LoanController::class, 'index']);
        Route::get('fines', [LoanController::class, 'fines']);
        Route::get('ebooks', [EbookController::class, 'index']);
        Route::get('ebooks/{ebook}/link', [EbookController::class, 'link']);
        Route::get('desk/lookup', [DeskController::class, 'lookup'])->middleware('throttle:library-desk');

        Route::middleware('throttle:library-writes')->group(function () {
            Route::post('books', [BookController::class, 'store']);
            Route::patch('books/{book}', [BookController::class, 'update']);
            Route::delete('books/{book}', [BookController::class, 'destroy']);
            Route::post('books/{book}/copies', [BookController::class, 'addCopies']);
            Route::patch('copies/{copy}', [BookController::class, 'updateCopy']);
            Route::delete('copies/{copy}', [BookController::class, 'destroyCopy']);

            Route::post('members', [MemberController::class, 'store']);
            Route::patch('members/{member}', [MemberController::class, 'update']);
            Route::delete('members/{member}', [MemberController::class, 'destroy']);

            Route::patch('ebooks/{ebook}', [EbookController::class, 'update']);
            Route::delete('ebooks/{ebook}', [EbookController::class, 'destroy']);

            Route::post('fines/{fine}/collect', [LoanController::class, 'collect']);
            Route::post('fines/{fine}/waive', [LoanController::class, 'waive']);
            Route::post('fines/{fine}/bill', [LoanController::class, 'bill']);
        });

        // The desk scans fast: its own, larger allowance.
        Route::middleware('throttle:library-desk')->group(function () {
            Route::post('desk/issue', [DeskController::class, 'issue']);
            Route::post('desk/return', [DeskController::class, 'receive']);
            Route::post('loans/{loan}/renew', [DeskController::class, 'renew']);
            Route::post('loans/{loan}/lost', [DeskController::class, 'lost']);
        });

        Route::middleware('throttle:library-uploads')->group(function () {
            Route::post('books/{book}/cover', [BookController::class, 'setCover']);
            Route::delete('books/{book}/cover', [BookController::class, 'removeCover']);
            Route::post('ebooks', [EbookController::class, 'store']);
            Route::post('ebooks/{ebook}/file', [EbookController::class, 'update']);
            Route::post('ebooks/{ebook}/cover', [EbookController::class, 'setCover']);
        });
    });

/*
| A student's library (and a guardian's view of the child's) in the
| client's portal (B2B2C): portal members only, with the portal, Education
| and the library on.
*/
Route::middleware(['auth:sanctum', 'org', 'module:client_portal', 'module:education', 'module:library'])
    ->prefix('portal/library')
    ->group(function () {
        Route::get('/', [PortalLibraryController::class, 'index']);
        Route::get('ebooks/{ebook}/link', [PortalLibraryController::class, 'ebookLink'])->middleware('throttle:library-desk');
    });
