<?php

use Illuminate\Support\Facades\Route;
use Modules\EducationFees\Http\Controllers\BillingController;
use Modules\EducationFees\Http\Controllers\CollectionController;
use Modules\EducationFees\Http\Controllers\ConcessionController;
use Modules\EducationFees\Http\Controllers\FeeSetupController;
use Modules\EducationFees\Http\Controllers\PortalFeesController;
use Modules\EducationFees\Http\Controllers\ScholarshipController;

/*
| Student fees API (loaded by EducationFeesServiceProvider under /api, group
| "api"): a signed-in organization context, Education and fees on there
| (403 otherwise), and the permission checked in each controller at the unit
| in the address. Changes to money, discounts and fines: the sensitive limit.
*/

Route::middleware(['auth:sanctum', 'org', 'module:education', 'module:education_fees'])
    ->prefix('organizations/{organization}/fees')
    ->group(function () {
        Route::get('setup', [FeeSetupController::class, 'setup']);
        Route::get('structures', [FeeSetupController::class, 'structures']);
        Route::get('structures/{structure}', [FeeSetupController::class, 'showStructure']);
        Route::get('concessions', [ConcessionController::class, 'index']);
        Route::get('runs', [BillingController::class, 'runs']);
        Route::get('runs/{run}', [BillingController::class, 'showRun']);
        Route::get('bills', [BillingController::class, 'bills']);
        Route::get('bills/{bill}', [BillingController::class, 'showBill']);
        Route::get('students/{student}', [BillingController::class, 'student']);
        Route::get('receipts', [CollectionController::class, 'receipts']);
        Route::get('receipts/{receipt}', [CollectionController::class, 'showReceipt']);
        Route::get('voids', [CollectionController::class, 'voids']);
        Route::get('refunds', [CollectionController::class, 'refunds']);
        Route::get('takings', [CollectionController::class, 'summary']);
        Route::get('students', [CollectionController::class, 'findStudents']);
        Route::get('dues', [BillingController::class, 'dues']);
        Route::get('postings', [BillingController::class, 'postings']);
        Route::get('donors', [ScholarshipController::class, 'donors']);
        Route::get('donors/{donor}', [ScholarshipController::class, 'showDonor']);
        Route::get('scholarships', [ScholarshipController::class, 'index']);
        Route::get('scholarships/{scholarship}', [ScholarshipController::class, 'show']);
        Route::get('scholarships/{scholarship}/candidates', [ScholarshipController::class, 'candidates']);
        Route::get('scholarship-awards', [ScholarshipController::class, 'awards']);
        Route::get('stipends', [ScholarshipController::class, 'stipends']);
        Route::get('scholarship-report', [ScholarshipController::class, 'report']);

        // The counter: many parents at the start of a month, its own larger limit per person.
        Route::middleware('throttle:education-fees-counter')->post('receipts', [CollectionController::class, 'collect']);

        Route::middleware('throttle:tenancy-sensitive')->group(function () {
            Route::post('heads', [FeeSetupController::class, 'storeHead']);
            Route::patch('heads/{head}', [FeeSetupController::class, 'updateHead']);
            Route::post('structures', [FeeSetupController::class, 'storeStructure']);
            Route::patch('structures/{structure}', [FeeSetupController::class, 'updateStructure']);
            Route::post('structures/{structure}/activate', [FeeSetupController::class, 'activateStructure']);
            Route::post('structures/{structure}/archive', [FeeSetupController::class, 'archiveStructure']);

            Route::post('concessions', [ConcessionController::class, 'store']);
            Route::post('concessions/{concession}/approve', [ConcessionController::class, 'approve']);
            Route::post('concessions/{concession}/reject', [ConcessionController::class, 'reject']);
            Route::post('concessions/{concession}/end', [ConcessionController::class, 'end']);

            Route::post('runs', [BillingController::class, 'storeRun']);
            Route::post('runs/{run}/refresh', [BillingController::class, 'refreshRun']);
            Route::post('runs/{run}/finalize', [BillingController::class, 'finalizeRun']);
            Route::post('runs/{run}/cancel', [BillingController::class, 'cancelRun']);
            Route::post('bills/{bill}/cancel', [BillingController::class, 'cancelBill']);
            Route::post('bills/{bill}/waive-fine', [BillingController::class, 'waiveFine']);
            Route::post('postings/retry', [BillingController::class, 'retryPostings']);
            Route::post('reminders', [BillingController::class, 'remind']);

            Route::post('receipts/{receipt}/void', [CollectionController::class, 'requestVoid']);
            Route::post('voids/{void}/approve', [CollectionController::class, 'approveVoid']);
            Route::post('voids/{void}/reject', [CollectionController::class, 'rejectVoid']);
            Route::post('refunds', [CollectionController::class, 'requestRefund']);
            Route::post('refunds/{refund}/approve', [CollectionController::class, 'approveRefund']);
            Route::post('refunds/{refund}/reject', [CollectionController::class, 'rejectRefund']);

            Route::post('donors', [ScholarshipController::class, 'storeDonor']);
            Route::patch('donors/{donor}', [ScholarshipController::class, 'updateDonor']);
            Route::post('donors/{donor}/gifts', [ScholarshipController::class, 'gift']);
            Route::post('scholarships', [ScholarshipController::class, 'store']);
            Route::patch('scholarships/{scholarship}', [ScholarshipController::class, 'update']);
            Route::post('scholarships/{scholarship}/awards', [ScholarshipController::class, 'award']);
            Route::post('scholarships/{scholarship}/pay-bills', [ScholarshipController::class, 'payBills']);
            Route::post('scholarship-awards/{award}/approve', [ScholarshipController::class, 'approveAward']);
            Route::post('scholarship-awards/{award}/reject', [ScholarshipController::class, 'rejectAward']);
            Route::post('scholarship-awards/{award}/end', [ScholarshipController::class, 'endAward']);
            Route::post('stipends', [ScholarshipController::class, 'requestStipend']);
            Route::post('stipends/{stipend}/approve', [ScholarshipController::class, 'approveStipend']);
            Route::post('stipends/{stipend}/reject', [ScholarshipController::class, 'rejectStipend']);
        });
    });

/*
| A family's fees in the client's portal (B2B2C): portal members only (the
| API refuses them everything else), with the portal, Education and fees on.
| Starting an online payment: a few a minute.
*/
Route::middleware(['auth:sanctum', 'org', 'module:client_portal', 'module:education', 'module:education_fees'])
    ->prefix('portal/fees')
    ->group(function () {
        Route::get('/', [PortalFeesController::class, 'show']);
        Route::get('bills/{bill}', [PortalFeesController::class, 'showBill']);
        Route::get('receipts/{receipt}', [PortalFeesController::class, 'showReceipt']);
        Route::middleware('throttle:tenancy-sensitive')->post('bills/{bill}/pay', [PortalFeesController::class, 'pay']);
    });
