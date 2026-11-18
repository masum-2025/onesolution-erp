<?php

namespace Modules\EducationFees\Listeners;

use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Contracts\Queue\ShouldQueue;
use Modules\EducationFees\Events\BillIssued;
use Modules\EducationFees\Models\Bill;
use Modules\EducationFees\Services\FeeOffice;
use Modules\EducationFees\Services\Scholarships;

/** A new bill of a student on a fund scholarship is paid its share from the donor's fund. */
class PayFromScholarship implements ShouldQueue
{
    public function __construct(private FeeOffice $office, private Scholarships $scholarships, private ModuleResolver $modules) {}

    public function handle(BillIssued $event): void
    {
        $company = Organization::query()->find($event->companyId);
        if ($company === null || ! $this->modules->isEnabled('education_fees', $company)) {
            return;
        }
        $bill = $this->office->query(Bill::class, $company)->find($event->billId);
        if ($bill !== null) {
            $this->scholarships->billIssued($company, $bill);
        }
    }
}
