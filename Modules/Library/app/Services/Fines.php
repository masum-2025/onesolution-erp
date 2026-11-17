<?php

namespace Modules\Library\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\EducationFees\Directory\FeeCharges;
use Modules\Library\Events\FineCharged;
use Modules\Library\Exceptions\LibraryException;
use Modules\Library\Models\Book;
use Modules\Library\Models\Fine;
use Modules\Library\Models\Loan;
use Modules\Library\Models\Member;

/**
 * Money a member owes for a loan. A late book: each day after the due date
 * times library.fine_per_day, at most library.fine_cap. A lost book: its
 * price (rule library.lost_book_charge). A damaged book: what the desk
 * enters. The amount never changes once made; the fine is settled once:
 * - billed: a student's fine goes on a fee bill through Student fees'
 *   FeeCharges (rule library.bill_fines_to_fees, fees on), paid at the fee
 *   counter with everything else;
 * - paid: taken at the library desk (anyone else, or fees off);
 * - waived: let go with a reason (permission library.waive), audited.
 */
class Fines
{
    public function __construct(
        private Place $place,
        private People $people,
        private Catalogue $catalogue,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private AuditLogger $audit,
    ) {}

    /** The late fine of a loan that came back (or was lost) on a day, when the rule asks for one. Inside the caller's transaction. */
    public function late(Organization $company, Loan $loan, CarbonImmutable $on, ?User $actor): ?Fine
    {
        // Whole days between two dates (both read as plain dates, so the company's time zone never cuts a day).
        $days = (int) CarbonImmutable::parse($loan->due_on->toDateString())->diffInDays(CarbonImmutable::parse($on->toDateString()), false);
        $unit = Organization::query()->find($loan->unit_id) ?? $company;
        $perDay = $this->rules->get('library.fine_per_day', $this->contexts->forOrganization($unit));
        if ($days <= 0 || ! is_array($perDay) || (int) ($perDay['amount'] ?? 0) <= 0) {
            return null;
        }
        $amount = $days * (int) $perDay['amount'];
        $cap = $this->rules->get('library.fine_cap', $this->contexts->forOrganization($unit));
        if (is_array($cap) && ($cap['currency'] ?? null) === ($perDay['currency'] ?? null) && (int) ($cap['amount'] ?? 0) > 0) {
            $amount = min($amount, (int) $cap['amount']);
        }

        return $this->make($company, $loan, 'late', $amount, (string) $perDay['currency'], $days, $actor);
    }

    /** The charge for a lost book (its price), when the rule asks for one and the book has a price. */
    public function lost(Organization $company, Loan $loan, ?User $actor): ?Fine
    {
        $unit = Organization::query()->find($loan->unit_id) ?? $company;
        $book = $this->place->query(Book::class, $company)->whereKey($loan->book_id)->first();
        if ($this->rules->get('library.lost_book_charge', $this->contexts->forOrganization($unit)) !== 'price' || $book === null || (int) $book->price_minor <= 0 || $book->currency === null) {
            return null;
        }

        return $this->make($company, $loan, 'lost', (int) $book->price_minor, $book->currency, 0, $actor);
    }

    public function damaged(Organization $company, Loan $loan, int $amountMinor, User $actor): ?Fine
    {
        $currency = $this->place->currency($company);
        if ($amountMinor <= 0 || $currency === null) {
            return null;
        }

        return $this->make($company, $loan, 'damaged', $amountMinor, $currency, 0, $actor);
    }

    /**
     * A student's due fine onto a fee bill, when fees are on and the rule
     * says so. Runs after the desk's own transaction: if billing cannot
     * happen (no class now, fees off) the fine stays due at the desk.
     */
    public function toFees(Organization $company, Fine $fine, bool $asked = false): Fine
    {
        $member = $this->place->query(Member::class, $company)->whereKey($fine->member_id)->first();
        $unit = Organization::query()->find($fine->unit_id) ?? $company;
        $billable = $fine->status === 'due' && $member?->type === 'student' && $member->person_id !== null
            && $this->people->educationOn($company) && $this->people->feesOn($company)
            && (bool) $this->rules->get('library.bill_fines_to_fees', $this->contexts->forOrganization($unit))
            && $fine->currency === $this->place->currency($company);
        if (! $billable) {
            return $asked ? throw LibraryException::notBillable() : $fine;
        }
        $code = (string) $this->rules->get('library.fee_head_code', $this->contexts->forOrganization($company));
        $bill = app(FeeCharges::class)->bill($company, $member->person_id, $code, [
            'bn' => __('library::library.fee_head', [], 'bn'), 'en' => __('library::library.fee_head', [], 'en'),
        ], $fine->amount_minor, 'library:'.$fine->getKey(), 'library');
        if ($bill === null) {
            return $asked ? throw LibraryException::notBillable() : $fine;
        }

        return $this->place->transaction($company, function () use ($company, $fine, $bill) {
            $fine = $this->catalogue->locked(Fine::class, $company, $fine->getKey(), null);
            if ($fine->status !== 'due') {
                return $fine;
            }
            $fine->forceFill(['status' => 'billed', 'bill_id' => $bill['bill_id'], 'bill_number' => $bill['number'], 'settled_at' => now(), 'version' => $fine->version + 1])->save();
            $this->audit->record('library.fine_billed', $fine, new: ['bill_number' => $bill['number'], 'amount_minor' => $fine->amount_minor], organizationId: $company->getKey());

            return $fine;
        });
    }

    /** Money taken at the library desk. */
    public function collect(Organization $company, Fine $fine, string $method, int $baseVersion, User $actor): Fine
    {
        return $this->settle($company, $fine, $baseVersion, $actor, 'paid', ['method' => $method], 'library.fine_paid');
    }

    public function waive(Organization $company, Fine $fine, string $reason, int $baseVersion, User $actor): Fine
    {
        return $this->settle($company, $fine, $baseVersion, $actor, 'waived', ['reason' => $reason], 'library.fine_waived');
    }

    /** @param  array<string, string>  $extra */
    private function settle(Organization $company, Fine $fine, int $baseVersion, User $actor, string $status, array $extra, string $action): Fine
    {
        return $this->place->transaction($company, function () use ($company, $fine, $baseVersion, $actor, $status, $extra, $action) {
            $fine = $this->catalogue->locked(Fine::class, $company, $fine->getKey(), $baseVersion);
            if ($fine->status !== 'due') {
                throw LibraryException::fineSettled($fine->status);
            }
            $fine->forceFill([...$extra, 'status' => $status, 'settled_at' => now(), 'settled_by' => $actor->getKey(), 'version' => $fine->version + 1])->save();
            $this->audit->record($action, $fine, old: ['status' => 'due'], new: ['status' => $status, 'amount_minor' => $fine->amount_minor, 'currency' => $fine->currency, ...$extra],
                reason: $extra['reason'] ?? null, actor: $actor, organizationId: $company->getKey());

            return $fine;
        });
    }

    private function make(Organization $company, Loan $loan, string $kind, int $amount, string $currency, int $days, ?User $actor): Fine
    {
        $fine = new Fine;
        $fine->fill([
            'organization_id' => $company->getKey(), 'unit_id' => $loan->unit_id, 'loan_id' => $loan->getKey(), 'member_id' => $loan->member_id,
            'kind' => $kind, 'days_late' => $days, 'amount_minor' => $amount, 'currency' => $currency, 'status' => 'due',
            'created_by' => $actor?->getKey(), 'version' => 1,
        ])->save();
        $this->audit->record('library.fine_charged', $fine, new: $fine->only(['kind', 'days_late', 'amount_minor', 'currency']), actor: $actor, organizationId: $company->getKey());
        DB::afterCommit(fn () => event(new FineCharged((string) $company->getKey(), (string) $fine->getKey())));

        return $fine;
    }
}
