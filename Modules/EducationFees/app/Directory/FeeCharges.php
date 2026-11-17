<?php

namespace Modules\EducationFees\Directory;

use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Modules\EducationFees\Services\Billing;

/**
 * Student fees' public service for other modules: put a one-off charge (a
 * library fine) on a student's fee bill, so the family pays it at the fee
 * counter with everything else. Nothing happens while fees are off or the
 * student does not study anywhere now. The key makes a retry harmless.
 */
class FeeCharges
{
    public function __construct(private Billing $billing, private ModuleResolver $modules) {}

    public function available(Organization $company): bool
    {
        return $this->modules->isEnabled('education_fees', $company);
    }

    /**
     * @param  array<string, string>  $headName  The head's name per language, used when the head has to be made.
     * @return array{bill_id: string, number: ?string, status: string}|null Null when it could not be billed.
     */
    public function bill(Organization $company, string $studentId, string $headCode, array $headName, int $amountMinor, string $key, string $source): ?array
    {
        if (! $this->available($company)) {
            return null;
        }
        $bill = $this->billing->billCharge($company, $studentId, $headCode, $headName, $amountMinor, $key, $source);

        return $bill === null ? null : ['bill_id' => (string) $bill->getKey(), 'number' => $bill->number, 'status' => (string) $bill->status];
    }
}
