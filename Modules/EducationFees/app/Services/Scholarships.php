<?php

namespace Modules\EducationFees\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Modules\EducationFees\Exceptions\FeeException;
use Modules\EducationFees\Models\Allocation;
use Modules\EducationFees\Models\Bill;
use Modules\EducationFees\Models\BillLine;
use Modules\EducationFees\Models\Concession;
use Modules\EducationFees\Models\Donor;
use Modules\EducationFees\Models\FundMove;
use Modules\EducationFees\Models\Receipt;
use Modules\EducationFees\Models\Scholarship;
use Modules\EducationFees\Models\ScholarshipAward;
use Modules\EducationFees\Models\Stipend;

/**
 * Scholarships (EDU-14): donors, their funds, schemes and the students chosen.
 *
 * - A "discount" scheme is borne by the institution: an approved award becomes
 *   an active concession, so bills take it off like any discount.
 * - A "fund" scheme is paid by its donor: each bill of an awarded student is
 *   paid its share (percent or fixed per bill) from the donor's fund by a
 *   receipt of method "fund", never more than the fund holds. A voided
 *   receipt gives the money back to the fund.
 * - The fund is append-only (fee_fund_moves); its balance is the sum, read
 *   with the donor's row locked, so two payments never spend the same money.
 * - Awards wait for another person when the rule
 *   education_fees.scholarship_needs_approval is on; stipends always do.
 */
class Scholarships
{
    public function __construct(
        private FeeOffice $office,
        private Collections $collections,
        private Concessions $concessions,
        private FeePostings $postings,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
        private AuditLogger $audit,
    ) {}

    // ── Donors and their funds ───────────────────────────────────────────

    /** @param  array<string, mixed>  $data  unit_id, kind, name, phone?, email?, address?, note?, show_name?, status? */
    public function saveDonor(Organization $company, ?Donor $donor, array $data, ?int $baseVersion, User $actor): Donor
    {
        return $this->office->transaction($company, function () use ($company, $donor, $data, $baseVersion, $actor) {
            $old = [];
            if ($donor === null) {
                $donor = new Donor;
                $donor->fill(['organization_id' => $company->getKey(), 'unit_id' => $data['unit_id'], 'status' => 'active', 'version' => 1]);
            } else {
                $donor = $this->locked(Donor::class, $company, $donor->getKey(), $baseVersion);
                $old = $donor->only(['kind', 'name', 'phone', 'email', 'show_name', 'status']);
                $donor->version++;
            }
            $donor->fill(array_intersect_key($data, array_flip(['kind', 'name', 'phone', 'email', 'address', 'note', 'show_name', 'status'])));
            $donor->save();
            $this->audit->record('education_fees.donor_saved', $donor, old: $old, new: $donor->only(['kind', 'name', 'phone', 'email', 'show_name', 'status']), actor: $actor, organizationId: $company->getKey());

            return $donor;
        });
    }

    /** Money given into a donor's fund (op_id: the same gift twice is one). @param  array<string, mixed>  $data  amount_minor, method, reference?, moved_on, note?, scholarship_id?, op_id? */
    public function gift(Organization $company, Donor $donor, array $data, User $actor): FundMove
    {
        if (($data['op_id'] ?? null) !== null && ($done = $this->office->query(FundMove::class, $company)->where('op_id', $data['op_id'])->first()) !== null) {
            return $done;
        }

        return $this->office->transaction($company, function () use ($company, $donor, $data, $actor) {
            $move = $this->move($company, $donor, [
                'kind' => 'gift', 'amount_minor' => (int) $data['amount_minor'], 'method' => $data['method'], 'reference' => $data['reference'] ?? null,
                'moved_on' => $data['moved_on'], 'note' => $data['note'] ?? null, 'scholarship_id' => $data['scholarship_id'] ?? null,
                'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null,
            ]);
            $this->postings->queue($company, 'fund', $move->getKey());
            $this->audit->record('education_fees.fund_gift', $move, new: $move->only(['donor_id', 'amount_minor', 'method', 'moved_on']), actor: $actor, organizationId: $company->getKey());

            return $move;
        });
    }

    /** What a donor's fund holds now. */
    public function balance(Organization $company, string $donorId): int
    {
        return (int) $this->office->query(FundMove::class, $company)->where('donor_id', $donorId)->sum('amount_minor');
    }

    // ── Schemes and awards ───────────────────────────────────────────────

    /** @param  array<string, mixed>  $data */
    public function saveScholarship(Organization $company, ?Scholarship $scholarship, array $data, ?int $baseVersion, User $actor): Scholarship
    {
        return $this->office->transaction($company, function () use ($company, $scholarship, $data, $baseVersion, $actor) {
            $old = [];
            if ($scholarship === null) {
                $scholarship = new Scholarship;
                $scholarship->fill(['organization_id' => $company->getKey(), 'unit_id' => $data['unit_id'], 'status' => 'open', 'version' => 1,
                    'donor_id' => $data['donor_id'] ?? null, 'pays_as' => $data['pays_as']]);
            } else {
                $scholarship = $this->locked(Scholarship::class, $company, $scholarship->getKey(), $baseVersion);
                $old = $this->auditedScheme($scholarship);
                $scholarship->version++;
            }
            if ($scholarship->pays_as === 'fund' && $scholarship->donor_id === null) {
                throw FeeException::fundNeedsDonor();
            }
            $fields = array_intersect_key($data, array_flip(['name', 'mode', 'percent_bp', 'amount_minor', 'head_id', 'seats', 'criteria', 'starts_on', 'ends_on', 'status']));
            if (isset($fields['mode'])) {
                $fields['percent_bp'] = $fields['mode'] === 'percent' ? (int) $fields['percent_bp'] : null;
                $fields['amount_minor'] = $fields['mode'] === 'fixed' ? (int) $fields['amount_minor'] : null;
            }
            $scholarship->fill($fields);
            if ($scholarship->ends_on !== null && $scholarship->ends_on->lt($scholarship->starts_on)) {
                throw FeeException::endsBeforeStart();
            }
            $scholarship->save();
            $this->audit->record('education_fees.scholarship_saved', $scholarship, old: $old, new: $this->auditedScheme($scholarship), actor: $actor, organizationId: $company->getKey());

            return $scholarship;
        });
    }

    /**
     * Students chosen for a scheme (each a pending or, without the approval
     * rule, an active award). A student already on it is refused, and so is
     * more than its seats.
     *
     * @param  list<array<string, mixed>>  $students  student records (id, unit_id)
     * @param  array<string, mixed>  $data  starts_on?, ends_on?, note?
     * @return list<ScholarshipAward>
     */
    public function award(Organization $company, Scholarship $scholarship, array $students, array $data, User $actor): array
    {
        if ($scholarship->status !== 'open') {
            throw FeeException::wrongStatus($scholarship->status);
        }
        $pending = $this->needsApproval($company, $scholarship);

        $awards = $this->office->transaction($company, function () use ($company, $scholarship, $students, $data, $actor, $pending) {
            $scheme = $this->locked(Scholarship::class, $company, $scholarship->getKey(), null);
            $taken = $this->office->query(ScholarshipAward::class, $company)->where('scholarship_id', $scheme->getKey())->whereIn('status', ['pending', 'active'])->pluck('student_id')->all();
            if ($scheme->seats !== null && count($taken) + count($students) > $scheme->seats) {
                throw FeeException::seatsFull(max(0, $scheme->seats - count($taken)));
            }
            $made = [];
            foreach ($students as $student) {
                if (in_array($student['id'], $taken, true)) {
                    throw FeeException::alreadyAwarded((string) ($student['name'] ?? ''));
                }
                $award = new ScholarshipAward;
                $award->fill([
                    'organization_id' => $company->getKey(), 'unit_id' => $student['unit_id'], 'scholarship_id' => $scheme->getKey(), 'student_id' => $student['id'],
                    'starts_on' => max($data['starts_on'] ?? $scheme->starts_on->toDateString(), $scheme->starts_on->toDateString()),
                    'ends_on' => $data['ends_on'] ?? $scheme->ends_on?->toDateString(), 'status' => 'pending', 'note' => $data['note'] ?? null,
                    'requested_by' => $actor->getKey(), 'version' => 1,
                ]);
                $award->save();
                $this->audit->record('education_fees.award_requested', $award, new: $award->only(['scholarship_id', 'student_id', 'status']), reason: $award->note, actor: $actor, organizationId: $company->getKey());
                if (! $pending) {
                    $award = $this->activate($company, $scheme, $award, null, $actor);
                }
                $taken[] = $student['id'];
                $made[] = $award;
            }

            return $made;
        });
        if (! $pending && $scholarship->pays_as === 'fund') {
            foreach ($awards as $award) {
                $this->payOpenBills($company, $award);
            }
        }

        return $awards;
    }

    /** Another person approves (active, and its open bills paid from the fund) or rejects a pending award. */
    public function decideAward(Organization $company, ScholarshipAward $award, bool $approve, ?string $note, int $baseVersion, User $actor): ScholarshipAward
    {
        $award = $this->office->transaction($company, function () use ($company, $award, $approve, $note, $baseVersion, $actor) {
            $award = $this->locked(ScholarshipAward::class, $company, $award->getKey(), $baseVersion);
            if ($award->status !== 'pending') {
                throw FeeException::wrongStatus($award->status);
            }
            if ($award->requested_by === $actor->getKey()) {
                throw FeeException::ownApproval();
            }
            if (! $approve) {
                $award->forceFill(['status' => 'rejected', 'decided_by' => $actor->getKey(), 'decided_at' => now(), 'decision_note' => $note, 'version' => $award->version + 1])->save();
                $this->audit->record('education_fees.award_rejected', $award, old: ['status' => 'pending'], new: ['status' => 'rejected'], reason: $note, actor: $actor, organizationId: $company->getKey());

                return $award;
            }
            $scheme = $this->office->query(Scholarship::class, $company)->findOrFail($award->scholarship_id);

            return $this->activate($company, $scheme, $award, $note, $actor);
        });
        if ($award->status === 'active') {
            $this->payOpenBills($company, $award);
        }

        return $award;
    }

    /** An award stops after a day (its concession too); a pending one is withdrawn. */
    public function endAward(Organization $company, ScholarshipAward $award, string $endsOn, ?string $note, int $baseVersion, User $actor): ScholarshipAward
    {
        return $this->office->transaction($company, function () use ($company, $award, $endsOn, $note, $baseVersion, $actor) {
            $award = $this->locked(ScholarshipAward::class, $company, $award->getKey(), $baseVersion);
            if (! in_array($award->status, ['pending', 'active'], true)) {
                throw FeeException::wrongStatus($award->status);
            }
            $endsOn = max($endsOn, $award->starts_on->toDateString());
            if ($award->concession_id !== null && ($concession = $this->office->query(Concession::class, $company)->find($award->concession_id)) !== null
                && in_array($concession->status, ['pending', 'active'], true)) {
                $this->concessions->end($company, $concession, $endsOn, $note, $concession->version, $actor);
            }
            $old = ['status' => $award->status, 'ends_on' => $award->ends_on?->toDateString()];
            $award->forceFill(['status' => 'ended', 'ends_on' => $endsOn, 'decision_note' => $note ?? $award->decision_note, 'version' => $award->version + 1])->save();
            $this->audit->record('education_fees.award_ended', $award, old: $old, new: ['status' => 'ended', 'ends_on' => $endsOn], reason: $note, actor: $actor, organizationId: $company->getKey());

            return $award;
        });
    }

    // ── Paying bills from a fund ─────────────────────────────────────────

    /** A newly issued bill: each running fund award of its student pays its share (rule education_fees.scholarship_pays_on_issue). */
    public function billIssued(Organization $company, Bill $bill): int
    {
        if (! (bool) $this->rules->get('education_fees.scholarship_pays_on_issue', $this->contexts->forOrganization($company))) {
            return 0;
        }
        $paid = 0;
        foreach ($this->fundAwardsOf($company, $bill->student_id) as $award) {
            $paid += $this->payBill($company, $award, $bill->getKey(), null);
        }

        return $paid;
    }

    /** The open bills of every running award of a fund scheme, paid now (the office's button). */
    public function payScheme(Organization $company, Scholarship $scholarship, User $actor): int
    {
        if ($scholarship->pays_as !== 'fund') {
            throw FeeException::notAFund();
        }
        $paid = 0;
        $awards = $this->office->query(ScholarshipAward::class, $company)->where('scholarship_id', $scholarship->getKey())->where('status', 'active')->get();
        foreach ($awards as $award) {
            $paid += $this->payOpenBills($company, $award, $actor);
        }

        return $paid;
    }

    /** What one award pays on one bill now: its share less what it paid already, at most what is owed and what the fund holds. */
    public function payBill(Organization $company, ScholarshipAward $award, string $billId, ?User $actor): int
    {
        return $this->office->transaction($company, function () use ($company, $award, $billId, $actor) {
            $scheme = $this->office->query(Scholarship::class, $company)->findOrFail($award->scholarship_id);
            /** @var Donor $donor */
            $donor = $this->office->query(Donor::class, $company)->whereKey($scheme->donor_id)->lockForUpdate()->firstOrFail();
            $bill = $this->office->query(Bill::class, $company)->whereKey($billId)->where('student_id', $award->student_id)->first();
            if ($bill === null || $bill->status !== 'open' || ! $award->runsOn($bill->issue_date->toDateString())) {
                return 0;
            }
            $drawn = -(int) $this->office->query(FundMove::class, $company)->where('award_id', $award->getKey())->where('bill_id', $bill->getKey())->sum('amount_minor');
            $amount = min($this->share($company, $scheme, $bill) - $drawn, $bill->balanceMinor(), $this->balance($company, $donor->getKey()));
            if ($amount <= 0) {
                return 0;
            }
            $receipt = $this->collections->collect($company, [
                'student_id' => $bill->student_id, 'unit_id' => $bill->unit_id, 'amount_minor' => $amount, 'method' => 'fund',
                'received_on' => $this->office->today($company)->toDateString(), 'note' => mb_substr($scheme->name, 0, 300),
                'allocations' => [['bill_id' => $bill->getKey(), 'amount_minor' => $amount]],
            ], $actor);
            $this->move($company, $donor, [
                'kind' => 'bill_paid', 'amount_minor' => -$amount, 'moved_on' => $receipt->received_on->toDateString(), 'scholarship_id' => $scheme->getKey(),
                'award_id' => $award->getKey(), 'student_id' => $bill->student_id, 'bill_id' => $bill->getKey(), 'receipt_id' => $receipt->getKey(), 'created_by' => $actor?->getKey(),
            ]);

            return $amount;
        });
    }

    /**
     * A cancelled bill that fund receipts paid (inside the cancel's
     * transaction): that money returns to each fund (kind "returned"; in the
     * books Dr receivable / Cr fund), never to the family's advance.
     *
     * @param  array<string, int>  $byReceipt  receipt id => amount freed
     */
    public function billCancelled(Organization $company, Bill $bill, array $byReceipt, User $actor): void
    {
        foreach ($byReceipt as $receiptId => $amount) {
            $paid = $this->office->query(FundMove::class, $company)->where('receipt_id', $receiptId)->where('kind', 'bill_paid')->first();
            if ($paid === null || $amount <= 0) {
                continue;
            }
            $donor = $this->office->query(Donor::class, $company)->whereKey($paid->donor_id)->lockForUpdate()->firstOrFail();
            $move = $this->move($company, $donor, [
                'kind' => 'returned', 'amount_minor' => $amount, 'moved_on' => $this->office->today($company)->toDateString(), 'scholarship_id' => $paid->scholarship_id,
                'award_id' => $paid->award_id, 'student_id' => $paid->student_id, 'bill_id' => $bill->getKey(), 'receipt_id' => $receiptId,
                'note' => $bill->number, 'created_by' => $actor->getKey(), 'op_id' => "cancel-{$bill->getKey()}-{$receiptId}",
            ]);
            $this->postings->queue($company, 'fund', $move->getKey());
        }
    }

    /** A voided fund receipt: what the void took back from the bills returns to the fund (once). */
    public function receiptVoided(Organization $company, Receipt $receipt): ?FundMove
    {
        if ($receipt->method !== 'fund') {
            return null;
        }

        return $this->office->transaction($company, function () use ($company, $receipt) {
            $paid = $this->office->query(FundMove::class, $company)->where('receipt_id', $receipt->getKey())->where('kind', 'bill_paid')->first();
            if ($paid === null || $this->office->query(FundMove::class, $company)->where('op_id', "void-{$receipt->getKey()}")->exists()) {
                return null;
            }
            // What the void took back, less what a cancelled bill already returned to the fund.
            $back = -(int) $this->office->query(Allocation::class, $company)->where('receipt_id', $receipt->getKey())->where('kind', 'reversal')->sum('amount_minor')
                - (int) $this->office->query(FundMove::class, $company)->where('receipt_id', $receipt->getKey())->where('kind', 'returned')->sum('amount_minor');
            if ($back <= 0) {
                return null;
            }
            $donor = $this->office->query(Donor::class, $company)->whereKey($paid->donor_id)->lockForUpdate()->firstOrFail();

            return $this->move($company, $donor, [
                'kind' => 'reversal', 'amount_minor' => $back, 'moved_on' => $this->office->today($company)->toDateString(), 'scholarship_id' => $paid->scholarship_id,
                'award_id' => $paid->award_id, 'student_id' => $paid->student_id, 'bill_id' => $paid->bill_id, 'receipt_id' => $receipt->getKey(), 'op_id' => "void-{$receipt->getKey()}",
            ]);
        });
    }

    // ── Stipends ─────────────────────────────────────────────────────────

    /** @param  array<string, mixed>  $data  amount_minor, method, reference?, paid_on, note?, op_id? */
    public function requestStipend(Organization $company, ScholarshipAward $award, array $data, User $actor): Stipend
    {
        if (($data['op_id'] ?? null) !== null && ($done = $this->office->query(Stipend::class, $company)->where('op_id', $data['op_id'])->first()) !== null) {
            return $done;
        }
        $scheme = $this->office->query(Scholarship::class, $company)->findOrFail($award->scholarship_id);
        if ($scheme->pays_as !== 'fund') {
            throw FeeException::notAFund();
        }
        if ($award->status !== 'active') {
            throw FeeException::wrongStatus($award->status);
        }
        $available = $this->balance($company, $scheme->donor_id);
        if ((int) $data['amount_minor'] > $available) {
            throw FeeException::fundTooSmall($available);
        }

        return $this->office->transaction($company, function () use ($company, $award, $scheme, $data, $actor) {
            $stipend = new Stipend;
            $stipend->fill([
                'organization_id' => $company->getKey(), 'unit_id' => $award->unit_id, 'award_id' => $award->getKey(), 'scholarship_id' => $scheme->getKey(),
                'donor_id' => $scheme->donor_id, 'student_id' => $award->student_id, 'amount_minor' => (int) $data['amount_minor'], 'currency' => $this->office->currency($company),
                'method' => $data['method'], 'reference' => $data['reference'] ?? null, 'paid_on' => $data['paid_on'], 'note' => $data['note'] ?? null,
                'status' => 'pending', 'requested_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null, 'version' => 1,
            ]);
            $stipend->save();
            $this->audit->record('education_fees.stipend_requested', $stipend, new: $stipend->only(['student_id', 'donor_id', 'amount_minor', 'method', 'paid_on']), reason: $stipend->note, actor: $actor, organizationId: $company->getKey());

            return $stipend;
        });
    }

    /** Another person pays (out of the fund, into the books) or rejects a stipend. */
    public function decideStipend(Organization $company, Stipend $stipend, bool $approve, ?string $note, int $baseVersion, User $actor): Stipend
    {
        return $this->office->transaction($company, function () use ($company, $stipend, $approve, $note, $baseVersion, $actor) {
            $stipend = $this->locked(Stipend::class, $company, $stipend->getKey(), $baseVersion);
            if ($stipend->status !== 'pending') {
                throw FeeException::wrongStatus($stipend->status);
            }
            if ($stipend->requested_by === $actor->getKey()) {
                throw FeeException::ownApproval();
            }
            $stipend->forceFill(['status' => $approve ? 'paid' : 'rejected', 'decided_by' => $actor->getKey(), 'decided_at' => now(), 'decision_note' => $note, 'version' => $stipend->version + 1]);
            if ($approve) {
                $donor = $this->office->query(Donor::class, $company)->whereKey($stipend->donor_id)->lockForUpdate()->firstOrFail();
                $available = $this->balance($company, $donor->getKey());
                if ($stipend->amount_minor > $available) {
                    throw FeeException::fundTooSmall($available);
                }
                $move = $this->move($company, $donor, [
                    'kind' => 'stipend', 'amount_minor' => -$stipend->amount_minor, 'method' => $stipend->method, 'reference' => $stipend->reference,
                    'moved_on' => $stipend->paid_on->toDateString(), 'scholarship_id' => $stipend->scholarship_id, 'award_id' => $stipend->award_id,
                    'student_id' => $stipend->student_id, 'stipend_id' => $stipend->getKey(), 'created_by' => $actor->getKey(),
                ]);
                $this->postings->queue($company, 'fund', $move->getKey());
            }
            $stipend->save();
            $this->audit->record('education_fees.stipend_'.($approve ? 'paid' : 'rejected'), $stipend, old: ['status' => 'pending'], new: ['status' => $stipend->status], reason: $note, actor: $actor, organizationId: $company->getKey());

            return $stipend;
        });
    }

    // ── Reports ──────────────────────────────────────────────────────────

    /**
     * Each donor at the units: given, spent on bills (net of voids), stipends,
     * what is left, schemes and students helped. Dates narrow the moves; the
     * balance is always the fund's today.
     *
     * @param  list<string>  $unitIds
     * @return list<array<string, mixed>>
     */
    public function donorReport(Organization $company, array $unitIds, ?string $from, ?string $to): array
    {
        $donors = $this->office->query(Donor::class, $company)->whereIn('unit_id', $unitIds)->orderBy('name')->limit(500)->get();
        $ids = $donors->pluck('id')->all();
        $moves = $ids === [] ? collect() : $this->office->query(FundMove::class, $company)->whereIn('donor_id', $ids)->get(['donor_id', 'kind', 'amount_minor', 'moved_on', 'student_id']);
        $schemes = $ids === [] ? collect() : $this->office->query(Scholarship::class, $company)->whereIn('donor_id', $ids)->get(['id', 'donor_id']);
        $awards = $schemes->isEmpty() ? collect() : $this->office->query(ScholarshipAward::class, $company)->whereIn('scholarship_id', $schemes->pluck('id'))
            ->whereIn('status', ['active', 'ended'])->get(['scholarship_id', 'student_id']);
        $schemeDonor = $schemes->pluck('donor_id', 'id');

        return $donors->map(function (Donor $donor) use ($moves, $schemes, $awards, $schemeDonor, $from, $to) {
            /** @var Collection<int, FundMove> $own */
            $own = $moves->where('donor_id', $donor->getKey());
            $inPeriod = $own->filter(fn (FundMove $move) => ($from === null || $move->moved_on->toDateString() >= $from) && ($to === null || $move->moved_on->toDateString() <= $to));

            return [
                'donor' => $donor,
                'given_minor' => (int) $inPeriod->where('kind', 'gift')->sum('amount_minor'),
                'bills_minor' => (int) -$inPeriod->whereIn('kind', ['bill_paid', 'reversal', 'returned'])->sum('amount_minor'),
                'stipends_minor' => (int) -$inPeriod->where('kind', 'stipend')->sum('amount_minor'),
                'balance_minor' => (int) $own->sum('amount_minor'),
                'schemes' => $schemes->where('donor_id', $donor->getKey())->count(),
                'students' => $awards->filter(fn ($award) => $schemeDonor[$award->scholarship_id] === $donor->getKey())->pluck('student_id')->unique()->count(),
            ];
        })->values()->all();
    }

    /**
     * Each discount scholarship at the units: students helped and what its
     * concessions took off bills issued in the days (cancelled bills left
     * out). Where several discounts meet on one bill line, the line's
     * discount is split between them in proportion to what each asks for.
     *
     * @param  list<string>  $unitIds
     * @return list<array{scholarship: Scholarship, students: int, discount_minor: int}>
     */
    public function discountReport(Organization $company, array $unitIds, ?string $from, ?string $to): array
    {
        $schemes = $this->office->query(Scholarship::class, $company)->whereIn('unit_id', $unitIds)->where('pays_as', 'discount')->orderBy('name')->limit(500)->get();
        if ($schemes->isEmpty()) {
            return [];
        }
        $awards = $this->office->query(ScholarshipAward::class, $company)->whereIn('scholarship_id', $schemes->pluck('id'))->whereIn('status', ['active', 'ended'])->get();
        $schemeOf = $awards->whereNotNull('concession_id')->pluck('scholarship_id', 'concession_id');
        $given = [];
        if ($schemeOf->isNotEmpty()) {
            $bills = $this->office->query(Bill::class, $company)->whereIn('student_id', $awards->pluck('student_id')->unique())->where('status', '!=', 'cancelled')
                ->when($from, fn ($query) => $query->where('issue_date', '>=', $from))->when($to, fn ($query) => $query->where('issue_date', '<=', $to))->pluck('id');
            $lines = $bills->isEmpty() ? collect() : $this->office->query(BillLine::class, $company)->whereIn('bill_id', $bills)->where('discount_minor', '>', 0)->get();
            $lines = $lines->filter(fn (BillLine $line) => array_intersect($line->basis['concessions'] ?? [], $schemeOf->keys()->all()) !== []);
            $concessions = $this->office->query(Concession::class, $company)->whereKey($lines->flatMap(fn (BillLine $line) => $line->basis['concessions'] ?? [])->unique())->get()->keyBy('id');
            foreach ($lines as $line) {
                $amount = (int) $line->amount_minor;
                $asks = ['sibling' => FeeMath::percentOf($amount, (int) ($line->basis['sibling_bp'] ?? 0))];
                foreach ($line->basis['concessions'] ?? [] as $id) {
                    $concession = $concessions[$id] ?? null;
                    $asks[$id] = $concession === null ? 0 : ($concession->mode === 'percent' ? FeeMath::percentOf($amount, (int) $concession->percent_bp) : min($amount, (int) $concession->amount_minor));
                }
                $total = array_sum($asks);
                foreach ($asks as $id => $ask) {
                    if (isset($schemeOf[$id]) && $total > 0) {
                        $given[$schemeOf[$id]] = ($given[$schemeOf[$id]] ?? 0) + intdiv($line->discount_minor * $ask, $total);
                    }
                }
            }
        }

        return $schemes->map(fn (Scholarship $scheme) => [
            'scholarship' => $scheme,
            'students' => $awards->where('scholarship_id', $scheme->getKey())->pluck('student_id')->unique()->count(),
            'discount_minor' => (int) ($given[$scheme->getKey()] ?? 0),
        ])->values()->all();
    }

    // ── Inside ───────────────────────────────────────────────────────────

    /** The share a scheme pays on a bill: percent of its heads' dues, or a fixed amount, never more than those dues. */
    public function share(Organization $company, Scholarship $scheme, Bill $bill): int
    {
        $base = (int) $this->office->query(BillLine::class, $company)->where('bill_id', $bill->getKey())
            ->when($scheme->head_id, fn ($query, $head) => $query->where('head_id', $head))->sum('due_minor');

        return $scheme->mode === 'percent' ? intdiv($base * (int) $scheme->percent_bp + 5000, 10000) : min((int) $scheme->amount_minor, $base);
    }

    private function activate(Organization $company, Scholarship $scheme, ScholarshipAward $award, ?string $note, User $actor): ScholarshipAward
    {
        $concessionId = null;
        if ($scheme->pays_as === 'discount') {
            $concessionId = $this->concessions->grant($company, [
                'unit_id' => $award->unit_id, 'student_id' => $award->student_id, 'head_id' => $scheme->head_id, 'mode' => $scheme->mode,
                'percent_bp' => $scheme->percent_bp, 'amount_minor' => $scheme->amount_minor, 'reason' => $scheme->name,
                'starts_on' => $award->starts_on->toDateString(), 'ends_on' => $award->ends_on?->toDateString(), 'requested_by' => $award->requested_by,
            ], $actor)->getKey();
        }
        $award->forceFill([
            'status' => 'active', 'concession_id' => $concessionId, 'decided_by' => $actor->getKey(), 'decided_at' => now(),
            'decision_note' => $note, 'version' => $award->version + 1,
        ])->save();
        $this->audit->record('education_fees.award_approved', $award, old: ['status' => 'pending'], new: ['status' => 'active'], reason: $note, actor: $actor, organizationId: $company->getKey());

        return $award;
    }

    private function payOpenBills(Organization $company, ScholarshipAward $award, ?User $actor = null): int
    {
        $scheme = $this->office->query(Scholarship::class, $company)->find($award->scholarship_id);
        if ($scheme === null || $scheme->pays_as !== 'fund') {
            return 0;
        }
        $paid = 0;
        $bills = $this->office->query(Bill::class, $company)->where('student_id', $award->student_id)->where('status', 'open')->orderBy('due_date')->orderBy('number')->pluck('id');
        foreach ($bills as $billId) {
            $paid += $this->payBill($company, $award, $billId, $actor);
        }

        return $paid;
    }

    /** @return Collection<int, ScholarshipAward> */
    private function fundAwardsOf(Organization $company, string $studentId): Collection
    {
        $awards = $this->office->query(ScholarshipAward::class, $company)->where('student_id', $studentId)->whereIn('status', ['active', 'ended'])->get();
        if ($awards->isEmpty()) {
            return $awards;
        }
        $funds = $this->office->query(Scholarship::class, $company)->whereKey($awards->pluck('scholarship_id')->unique())->where('pays_as', 'fund')->pluck('id')->all();

        return $awards->filter(fn (ScholarshipAward $award) => in_array($award->scholarship_id, $funds, true))->values();
    }

    private function needsApproval(Organization $company, Scholarship $scheme): bool
    {
        $unit = Organization::query()->find($scheme->unit_id) ?? $company;

        return (bool) $this->rules->get('education_fees.scholarship_needs_approval', $this->contexts->forOrganization($unit));
    }

    /** @param  array<string, mixed>  $data */
    private function move(Organization $company, Donor $donor, array $data): FundMove
    {
        $move = new FundMove;
        $move->fill([...$data, 'organization_id' => $company->getKey(), 'unit_id' => $donor->unit_id, 'donor_id' => $donor->getKey(), 'currency' => $this->office->currency($company)]);
        $move->save();

        return $move;
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  class-string<T>  $class
     * @return T
     */
    private function locked(string $class, Organization $company, string $id, ?int $baseVersion): mixed
    {
        $fresh = $this->office->query($class, $company)->whereKey($id)->lockForUpdate()->firstOrFail();
        if ($baseVersion !== null && $fresh->version !== $baseVersion) {
            throw FeeException::versionConflict(['version' => $fresh->version]);
        }

        return $fresh;
    }

    /** @return array<string, mixed> */
    private function auditedScheme(Scholarship $scheme): array
    {
        return [...$scheme->only(['name', 'pays_as', 'donor_id', 'mode', 'percent_bp', 'amount_minor', 'head_id', 'seats', 'status']),
            'starts_on' => $scheme->starts_on?->toDateString(), 'ends_on' => $scheme->ends_on?->toDateString()];
    }
}
