<?php

namespace Modules\EducationFees\Listeners;

use App\Platform\Tenancy\Models\Organization;
use Illuminate\Contracts\Queue\ShouldQueue;
use Modules\EducationFees\Events\ReceiptVoided;
use Modules\EducationFees\Models\Receipt;
use Modules\EducationFees\Services\FeeOffice;
use Modules\EducationFees\Services\Scholarships;

/** A voided receipt that a scholarship fund paid gives the money back to the fund (even with fees off: money stays right). */
class ReturnVoidedToFund implements ShouldQueue
{
    public function __construct(private FeeOffice $office, private Scholarships $scholarships) {}

    public function handle(ReceiptVoided $event): void
    {
        $company = Organization::query()->find($event->companyId);
        $receipt = $company === null ? null : $this->office->query(Receipt::class, $company)->find($event->receiptId);
        if ($receipt !== null && $receipt->status === 'voided') {
            $this->scholarships->receiptVoided($company, $receipt);
        }
    }
}
