<?php

namespace Modules\Library\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Modules\Library\Events\LoanIssued;
use Modules\Library\Events\LoanReturned;
use Modules\Library\Exceptions\LibraryException;
use Modules\Library\Models\Copy;
use Modules\Library\Models\Fine;
use Modules\Library\Models\Loan;
use Modules\Library\Models\Member;

/**
 * The library desk: lend a copy (scan the member's card, then the book),
 * take it back, renew, or write it off as lost.
 *
 * - Lending checks the copy is on the shelf here, the member is active
 *   and not expired, holds fewer books than the rule allows (students and
 *   others library.max_books_per_member, staff library.max_books_staff)
 *   and, by rule library.block_when_overdue, has no late book. The due
 *   date is the one asked for, else today plus library.loan_days (staff:
 *   library.loan_days_staff).
 * - A return closes the loan, puts the copy back (or marks it damaged) and
 *   makes the late fine; a damage charge may be added.
 * - Renewing (not when late) moves the due date, up to library.max_renewals.
 * - A phone without a network sends the same actions later with the day
 *   they happened (DeskSync); op ids make a resend harmless.
 */
class Desk
{
    public function __construct(
        private Place $place,
        private Catalogue $catalogue,
        private Members $members,
        private Fines $fines,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  array{copy: string, member: string, due_on?: ?string}  $data  The copy's accession number or barcode; the member's card or id.
     */
    public function issue(Organization $company, Organization $unit, array $data, User $actor, ?string $opId = null, ?CarbonImmutable $on = null): Loan
    {
        if ($opId !== null && ($done = $this->place->query(Loan::class, $company)->where('op_id', $opId)->first()) !== null) {
            return $done;
        }
        $today = $this->day($company, $on);

        $loan = $this->place->transaction($company, function () use ($company, $unit, $data, $actor, $opId, $today) {
            $copy = $this->catalogue->copyByCode($company, $unit, (string) $data['copy']) ?? throw LibraryException::notFound('copy');
            $copy = $this->catalogue->locked(Copy::class, $company, $copy->getKey(), null);
            if ($copy->status !== 'available') {
                throw LibraryException::copyNotAvailable($copy->status);
            }
            $member = $this->members->find($company, (string) $data['member']) ?? throw LibraryException::notFound('member');
            $member = $this->catalogue->locked(Member::class, $company, $member->getKey(), null);
            if (! $member->is_active || ($member->expires_on !== null && $member->expires_on->toDateString() < $today->toDateString())) {
                throw LibraryException::memberInactive();
            }
            $context = $this->contexts->forOrganization(Organization::query()->find($copy->unit_id) ?? $unit);
            $open = $this->place->query(Loan::class, $company)->where('member_id', $member->getKey())->where('status', 'open');
            $limit = (int) $this->rules->get($member->type === 'staff' ? 'library.max_books_staff' : 'library.max_books_per_member', $context);
            if ((clone $open)->count() >= $limit) {
                throw LibraryException::limitReached($limit);
            }
            if ($this->rules->get('library.block_when_overdue', $context) && ($late = (clone $open)->where('due_on', '<', $today->toDateString())->count()) > 0) {
                throw LibraryException::hasOverdue($late);
            }
            $due = isset($data['due_on']) && $data['due_on'] !== null
                ? CarbonImmutable::parse($data['due_on'])
                : $today->addDays((int) $this->rules->get($member->type === 'staff' ? 'library.loan_days_staff' : 'library.loan_days', $context));
            if ($due->toDateString() < $today->toDateString() || $due->toDateString() > $today->addDays(365)->toDateString()) {
                throw LibraryException::invalid('bad_due_date', 'due_on');
            }
            $loan = new Loan;
            $loan->fill([
                'organization_id' => $company->getKey(), 'unit_id' => $copy->unit_id, 'copy_id' => $copy->getKey(), 'book_id' => $copy->book_id,
                'member_id' => $member->getKey(), 'status' => 'open', 'issued_on' => $today->toDateString(), 'due_on' => $due->toDateString(),
                'renewals' => 0, 'issued_by' => $actor->getKey(), 'op_id' => $opId, 'version' => 1,
            ])->save();
            $copy->forceFill(['status' => 'on_loan', 'version' => $copy->version + 1])->save();
            $this->audit->record('library.loan_issued', $loan, new: ['accession_no' => $copy->accession_no, 'card_no' => $member->card_no, 'due_on' => $loan->due_on->toDateString()],
                actor: $actor, organizationId: $company->getKey());
            DB::afterCommit(fn () => event(new LoanIssued((string) $company->getKey(), (string) $loan->getKey())));

            return $loan;
        });

        return $loan;
    }

    /**
     * @param  array{copy: string, condition?: ?string, damage_minor?: ?int}  $data
     * @return array{loan: Loan, fines: list<Fine>}
     */
    public function receive(Organization $company, Organization $unit, array $data, User $actor, ?string $opId = null, ?CarbonImmutable $on = null): array
    {
        if ($opId !== null && ($done = $this->place->query(Loan::class, $company)->where('return_op_id', $opId)->first()) !== null) {
            return ['loan' => $done, 'fines' => $this->place->query(Fine::class, $company)->where('loan_id', $done->getKey())->get()->all()];
        }
        $copy = $this->catalogue->copyByCode($company, $unit, (string) $data['copy']) ?? throw LibraryException::notFound('copy');

        return $this->close($company, $copy, $actor, $on, function (Loan $loan, Copy $copy, CarbonImmutable $day) use ($company, $data, $actor, $opId) {
            $damaged = ($data['condition'] ?? 'good') === 'damaged';
            $loan->forceFill(['status' => 'returned', 'returned_on' => $day->toDateString(), 'return_condition' => $damaged ? 'damaged' : 'good',
                'returned_by' => $actor->getKey(), 'return_op_id' => $opId])->save();
            $copy->forceFill(['status' => $damaged ? 'damaged' : 'available'])->save();
            $fines = array_filter([
                $this->fines->late($company, $loan, $day, $actor),
                $damaged ? $this->fines->damaged($company, $loan, (int) ($data['damage_minor'] ?? 0), $actor) : null,
            ]);

            return array_values($fines);
        });
    }

    /** @return array{loan: Loan, fines: list<Fine>} */
    public function lost(Organization $company, Loan $loan, int $baseVersion, User $actor): array
    {
        if ($loan->version !== $baseVersion) {
            throw LibraryException::versionConflict(['version' => $loan->version]);
        }
        $copy = $this->place->query(Copy::class, $company)->whereKey($loan->copy_id)->firstOrFail();

        return $this->close($company, $copy, $actor, null, function (Loan $loan, Copy $copy, CarbonImmutable $day) use ($company, $actor) {
            $loan->forceFill(['status' => 'lost', 'returned_on' => $day->toDateString(), 'returned_by' => $actor->getKey()])->save();
            $copy->forceFill(['status' => 'lost'])->save();

            return array_values(array_filter([$this->fines->late($company, $loan, $day, $actor), $this->fines->lost($company, $loan, $actor)]));
        });
    }

    public function renew(Organization $company, Loan $loan, int $baseVersion, User $actor): Loan
    {
        return $this->place->transaction($company, function () use ($company, $loan, $baseVersion, $actor) {
            $loan = $this->catalogue->locked(Loan::class, $company, $loan->getKey(), $baseVersion);
            $today = $this->day($company, null);
            if ($loan->status !== 'open') {
                throw LibraryException::notOnLoan();
            }
            if ($loan->due_on->toDateString() < $today->toDateString()) {
                throw LibraryException::overdueRenewal();
            }
            $member = $this->place->query(Member::class, $company)->whereKey($loan->member_id)->firstOrFail();
            $context = $this->contexts->forOrganization(Organization::query()->find($loan->unit_id) ?? $company);
            $max = (int) $this->rules->get('library.max_renewals', $context);
            if ($loan->renewals >= $max) {
                throw LibraryException::renewalsUsed($max);
            }
            $days = (int) $this->rules->get($member->type === 'staff' ? 'library.loan_days_staff' : 'library.loan_days', $context);
            $old = $loan->due_on->toDateString();
            $loan->forceFill(['due_on' => $today->addDays($days)->toDateString(), 'renewals' => $loan->renewals + 1, 'reminded_on' => null, 'version' => $loan->version + 1])->save();
            $this->audit->record('library.loan_renewed', $loan, old: ['due_on' => $old], new: ['due_on' => $loan->due_on->toDateString()], actor: $actor, organizationId: $company->getKey());

            return $loan;
        });
    }

    /** Today in the company's own time; a phone's day when it is not in the future. */
    public function day(Organization $company, ?CarbonImmutable $on): CarbonImmutable
    {
        $today = $this->place->localNow($company)->startOfDay();
        if ($on === null) {
            return $today;
        }
        $day = $on->setTimezone($this->place->timezone($company))->startOfDay();

        return $day->greaterThan($today) ? $today : $day;
    }

    /**
     * The open loan of a copy, ended by $end, then each fine sent to fees.
     *
     * @param  callable(Loan, Copy, CarbonImmutable): list<Fine>  $end
     * @return array{loan: Loan, fines: list<Fine>}
     */
    private function close(Organization $company, Copy $copy, User $actor, ?CarbonImmutable $on, callable $end): array
    {
        $result = $this->place->transaction($company, function () use ($company, $copy, $actor, $on, $end) {
            $copy = $this->catalogue->locked(Copy::class, $company, $copy->getKey(), null);
            $loan = $this->place->query(Loan::class, $company)->where('copy_id', $copy->getKey())->where('status', 'open')->lockForUpdate()->first()
                ?? throw LibraryException::notOnLoan();
            $day = $this->day($company, $on);
            if ($day->toDateString() < $loan->issued_on->toDateString()) {
                $day = CarbonImmutable::parse($loan->issued_on->toDateString(), $this->place->timezone($company));
            }
            $loan->forceFill(['version' => $loan->version + 1]);
            $copy->forceFill(['version' => $copy->version + 1]);
            $fines = $end($loan, $copy, $day);
            $this->audit->record('library.loan_'.$loan->status, $loan, old: ['status' => 'open'],
                new: ['status' => $loan->status, 'returned_on' => $day->toDateString(), 'accession_no' => $copy->accession_no, 'condition' => $loan->return_condition],
                actor: $actor, organizationId: $company->getKey());
            DB::afterCommit(fn () => event(new LoanReturned((string) $company->getKey(), (string) $loan->getKey())));

            return ['loan' => $loan, 'fines' => $fines];
        });
        $result['fines'] = array_map(fn (Fine $fine) => $this->fines->toFees($company, $fine), $result['fines']);

        return $result;
    }
}
