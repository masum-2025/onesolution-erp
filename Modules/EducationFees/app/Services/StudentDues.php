<?php

namespace Modules\EducationFees\Services;

use App\Platform\Tenancy\Models\Organization;
use Modules\EducationFees\Models\Bill;

/**
 * Public read service for other modules (Notices fills {due_amount}): what
 * each student owes now on open bills, in the institution's currency.
 */
class StudentDues
{
    public function __construct(private FeeOffice $office) {}

    /**
     * @param  list<string>  $studentIds
     * @return array<string, int> Minor units by student id (0 when nothing is owed).
     */
    public function owed(Organization $company, array $studentIds): array
    {
        $owed = array_fill_keys($studentIds, 0);
        if ($studentIds === []) {
            return $owed;
        }
        $bills = $this->office->query(Bill::class, $company)->whereIn('student_id', $studentIds)->where('status', 'open')
            ->get(['student_id', 'total_minor', 'paid_minor']);
        foreach ($bills as $bill) {
            $owed[$bill->student_id] += max(0, $bill->balanceMinor());
        }

        return $owed;
    }

    public function currency(Organization $company): string
    {
        return $this->office->currency($company);
    }
}
