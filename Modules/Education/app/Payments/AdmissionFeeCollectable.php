<?php

namespace Modules\Education\Payments;

use App\Models\User;
use App\Platform\Payments\CollectionDue;
use App\Platform\Payments\Contracts\CollectableProvider;
use App\Platform\Payments\Contracts\GuestCollectable;
use App\Platform\Payments\Models\Payment;
use App\Platform\Payments\PaymentCustomer;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Facades\URL;
use Modules\Education\Models\Admission;
use Modules\Education\Models\AdmissionRound;
use Modules\Education\Services\Admissions;
use Modules\Education\Services\Education;

/**
 * EDU-3a: an online application's fee, paid by the applicant through a
 * short-lived signed link (from the status page) into the institution's
 * own merchant account. Only as a guest; the amount is the application's
 * fee still due while it is undecided.
 */
class AdmissionFeeCollectable implements CollectableProvider, GuestCollectable
{
    public const KIND = 'education.admission_fee';

    public function __construct(private Education $education, private Admissions $admissions) {}

    public function key(): string
    {
        return self::KIND;
    }

    public function label(?string $locale = null): string
    {
        return __('education::education.pay.kind', [], $locale);
    }

    /** Signed-in people do not pay application fees here (the office takes them at the desk). */
    public function due(Organization $organization, string $id, User $payer): ?CollectionDue
    {
        return null;
    }

    public function dueForGuest(Organization $organization, string $id): ?CollectionDue
    {
        $admission = $this->find($organization, $id);
        if ($admission === null || $admission->confirmed_at === null || in_array($admission->status, Admission::FINAL, true) || $admission->feeDue() === 0) {
            return null;
        }
        $currency = $this->education->query(AdmissionRound::class, $organization)->whereKey($admission->round_id)->value('currency_code');

        return $currency === null ? null : new CollectionDue($admission->feeDue(), (string) $currency);
    }

    public function guestCustomer(Organization $organization, string $id): PaymentCustomer
    {
        $admission = $this->find($organization, $id) ?? abort(404);
        $guardian = (array) (($admission->applicant['guardians'] ?? [])[0] ?? []);

        return new PaymentCustomer(
            name: (string) ($guardian['name'] ?? $admission->applicant['name'] ?? ''),
            email: $admission->applicant['email'] ?? null,
            phone: $guardian['phone'] ?? null,
            countryCode: $organization->country_code ?? (string) config('tenancy.defaults.country_code'),
        );
    }

    public function paid(Payment $payment): void
    {
        $company = Organization::query()->findOrFail($payment->organization_id);
        $this->admissions->feePaidOnline($company, (string) $payment->subject_id, (int) $payment->amount_minor, 'payment-'.$payment->getKey());
    }

    /** Back to the same signed page, which shows how the payment went. */
    public function returnPath(Payment $payment): string
    {
        return URL::temporarySignedRoute('education.admission-pay', now()->addHour(), ['organization' => $payment->organization_id, 'admission' => $payment->subject_id, 'payment' => $payment->getKey()], absolute: false);
    }

    private function find(Organization $organization, string $id): ?Admission
    {
        return $this->education->query(Admission::class, $organization)->whereKey($id)->where('source', 'online')->first();
    }
}
