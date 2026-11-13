<?php

namespace Modules\Education\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Platform\Payments\Exceptions\PaymentException;
use App\Platform\Payments\Models\Payment;
use App\Platform\Payments\Services\CollectPayment;
use App\Platform\Support\LocaleResolver;
use App\Platform\Support\MoneyText;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Modules\Education\Models\Admission;
use Modules\Education\Payments\AdmissionFeeCollectable;
use Modules\Education\Services\Education;

/**
 * EDU-3a: the page an applicant opens to pay the application fee (from the
 * status page): no sign-in, no session, no scripts. The signed link is the
 * proof; the amount is always the application's own fee still due. "Pay"
 * sends them to the institution's gateway; coming back shows how it went.
 */
class AdmissionPayController extends Controller
{
    public function __construct(private Education $education, private AdmissionFeeCollectable $fees) {}

    public function show(Request $request, string $organization, string $admission): Response
    {
        [$company, $row] = $this->found($request, $organization, $admission);
        $locale = $this->locale($request, $company);
        if ($row === null) {
            return $this->page('expired', ['locale' => $locale], 410);
        }
        $data = $this->facts($company, $row, $locale);
        $paymentId = (string) $request->query('payment', '');
        if (Str::isUlid($paymentId)) {
            $payment = Payment::query()->whereKey($paymentId)->where('organization_id', $company->getKey())
                ->where('subject_type', AdmissionFeeCollectable::KIND)->where('subject_id', $row->getKey())->first();
            $data['outcome'] = match ($payment?->status) {
                Payment::SUCCEEDED => 'paid',
                Payment::PENDING, Payment::REVIEW => 'checking',
                null => null,
                default => 'failed',
            };
        }

        return $this->page('pay', $data);
    }

    public function start(Request $request, string $organization, string $admission, CollectPayment $collect): RedirectResponse|Response
    {
        [$company, $row] = $this->found($request, $organization, $admission);
        $locale = $this->locale($request, $company);
        if ($row === null) {
            return $this->page('expired', ['locale' => $locale], 410);
        }
        try {
            $payment = $collect->startForGuest($company, AdmissionFeeCollectable::KIND, $row->getKey());
        } catch (PaymentException $exception) {
            return $this->page('pay', [...$this->facts($company, $row, $locale), 'error' => $exception->getMessage()], 422);
        }

        return redirect()->away((string) $payment->checkout_url, 303);
    }

    /** @return array{0: Organization|null, 1: Admission|null} */
    private function found(Request $request, string $organization, string $admission): array
    {
        if (! $request->hasValidRelativeSignature() || ! Str::isUlid($organization) || ! Str::isUlid($admission)) {
            return [null, null];
        }
        $company = Organization::query()->find($organization);

        return [$company, $company === null ? null : $this->education->query(Admission::class, $company)->whereKey($admission)->where('source', 'online')->first()];
    }

    /** @return array<string, mixed> */
    private function facts(Organization $company, Admission $admission, string $locale): array
    {
        $due = $this->fees->dueForGuest($company, $admission->getKey());

        return [
            'locale' => $locale,
            'company' => $company->displayName($locale),
            'number' => $admission->number,
            'name' => (string) ($admission->applicant['name'] ?? ''),
            'amount' => $due === null ? null : MoneyText::shown($due->amountMinor, $due->currency, $locale),
            'action' => request()->getRequestUri(),
            'outcome' => null,
            'error' => null,
        ];
    }

    private function locale(Request $request, ?Organization $company): string
    {
        $lang = $request->query('lang');

        return app(LocaleResolver::class)->resolve(is_string($lang) ? $lang : null, null, $company);
    }

    /** @param  array<string, mixed>  $data */
    private function page(string $view, array $data, int $status = 200): Response
    {
        $locale = (string) $data['locale'];
        $html = view("education::pay.{$view}", [...$data, 'ui' => fn (string $key, array $replace = []) => __("education::education.pay.{$key}", $replace, $locale)])->render();
        $styles = preg_match_all('#<style>(.*?)</style>#s', $html, $found)
            ? implode(' ', array_map(fn (string $code) => "'sha256-".base64_encode(hash('sha256', $code, true))."'", array_unique($found[1])))
            : "'none'";

        return response($html, $status, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => "default-src 'none'; style-src {$styles}; script-src 'none'; base-uri 'none'; form-action 'self' https:; frame-ancestors 'none'",
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Cache-Control' => 'no-store',
        ]);
    }
}
