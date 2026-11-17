<?php

namespace Modules\Recognition\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Recognition\Events\AwardApproved;
use Modules\Recognition\Exceptions\RecognitionException;
use Modules\Recognition\Models\Award;
use Modules\Recognition\Models\AwardType;

/**
 * Giving awards and deciding them.
 *
 * - One giving may go to many people (a team): one row each, one batch.
 * - Cash above the rule recognition.approval_amount (minor units; 0 = any
 *   cash) waits for a second person (maker-checker); everything else is
 *   approved when given. Approval raises recognition.award_approved.
 * - Cash and the people are never changed afterwards: an award given wrong
 *   is cancelled (kept, with the reason) and given again.
 * - The website's wall of fame shows an approved award only when chosen
 *   and, by rule recognition.web_needs_consent, after the person (or a
 *   student's guardian) agreed in the portal or staff recorded how they
 *   agreed. Taking consent back takes it off the website at once.
 */
class Awards
{
    public function __construct(
        private Place $place,
        private Recipients $recipients,
        private AuditLogger $audit,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /** Awards given at the unit or below it. @return Builder<Award> */
    public function visible(Organization $company, Organization $unit): Builder
    {
        return $this->place->query(Award::class, $company)->whereIn('unit_id', $this->place->subtreeIds($unit));
    }

    /**
     * @param  array<string, mixed>  $data
     * @return Collection<int, Award>
     */
    public function give(Organization $company, Organization $unit, array $data, User $actor): Collection
    {
        if (($data['op_id'] ?? null) !== null) {
            $again = $this->place->query(Award::class, $company)->where('op_id', $data['op_id'])->orderBy('id')->get();
            if ($again->isNotEmpty()) {
                return $again;
            }
        }
        $this->checkType($company, $data['award_type_id'] ?? null);
        $units = $this->place->subtreeIds($unit);
        $people = collect($data['recipients'])->map(fn (array $person) => $this->recipients->resolve($company, $person['type'], $person['id'] ?? null, $person['name'] ?? null, $units))
            ->unique(fn (array $person) => $person['recipient_type'].':'.($person['recipient_id'] ?? mb_strtolower($person['recipient_name'])))->values();
        $cash = (int) ($data['cash_minor'] ?? 0);
        $currency = $cash > 0 ? ($this->place->currency($company) ?? throw RecognitionException::noCurrency()) : null;
        $day = CarbonImmutable::parse($data['awarded_on'] ?? $this->place->today($company)->toDateString(), 'UTC');
        if ($day->greaterThan($this->place->today($company))) {
            throw ValidationException::withMessages(['awarded_on' => __('recognition::recognition.validation.awarded_on')]);
        }
        $pending = $cash > 0 && $cash > (int) $this->rules->get('recognition.approval_amount', $this->contexts->forOrganization($unit));
        $batch = $people->count() > 1 ? (string) Str::ulid() : null;

        $rows = $this->place->transaction($company, fn () => $people->map(function (array $person) use ($company, $unit, $data, $actor, $cash, $currency, $day, $pending, $batch) {
            $row = $this->place->query(Award::class, $company)->make([
                'organization_id' => $company->getKey(), 'unit_id' => $unit->getKey(), 'award_type_id' => $data['award_type_id'] ?? null, 'batch_id' => $batch,
                ...$person, 'reason' => $this->clean($data['reason'] ?? null), 'awarded_on' => $day, 'gift' => $this->clean($data['gift'] ?? null),
                'cash_minor' => $cash, 'currency' => $currency, 'status' => $pending ? 'pending' : 'approved', 'given_by' => $actor->getKey(),
                'op_id' => $data['op_id'] ?? null, 'version' => 1,
            ]);
            $row->putTexts('title', $data['title']);
            $row->save();
            $this->audit->record('recognition.award_given', $row, new: $this->snapshot($row), actor: $actor, organizationId: $company->getKey());

            return $row;
        }));

        if (! $pending) {
            $rows->each(fn (Award $row) => AwardApproved::dispatch($company->getKey(), $row->getKey()));
        }

        return $rows;
    }

    /**
     * Words, day and kind can change; cash and the person cannot (cancel and give again).
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Organization $company, Award $award, array $data, User $actor): Award
    {
        if ((int) $data['base_version'] !== $award->version) {
            throw RecognitionException::versionConflict(['version' => $award->version]);
        }
        if (in_array($award->status, ['rejected', 'cancelled'], true)) {
            throw RecognitionException::decided();
        }
        if (array_key_exists('award_type_id', $data)) {
            $this->checkType($company, $data['award_type_id']);
        }
        if (isset($data['awarded_on']) && CarbonImmutable::parse($data['awarded_on'], 'UTC')->greaterThan($this->place->today($company))) {
            throw ValidationException::withMessages(['awarded_on' => __('recognition::recognition.validation.awarded_on')]);
        }
        $old = $this->snapshot($award);
        foreach (['reason', 'gift'] as $field) {
            if (array_key_exists($field, $data)) {
                $award->{$field} = $this->clean($data[$field]);
            }
        }
        if (array_key_exists('award_type_id', $data)) {
            $award->award_type_id = $data['award_type_id'];
        }
        if (isset($data['awarded_on'])) {
            $award->awarded_on = CarbonImmutable::parse($data['awarded_on'], 'UTC');
        }
        if (isset($data['title'])) {
            $award->putTexts('title', $data['title']);
        }
        $award->version++;
        $award->save();
        $this->audit->record('recognition.award_changed', $award, old: $old, new: $this->snapshot($award), actor: $actor, organizationId: $company->getKey());

        return $award;
    }

    public function approve(Organization $company, Award $award, User $actor, ?string $note): Award
    {
        $this->pending($award);
        if ($award->given_by === $actor->getKey()) {
            throw RecognitionException::ownAward();
        }
        $award->fill(['status' => 'approved', 'decided_by' => $actor->getKey(), 'decided_at' => now(), 'decision_note' => $this->clean($note), 'version' => $award->version + 1])->save();
        $this->audit->record('recognition.award_approved', $award, new: $this->snapshot($award), reason: $note, actor: $actor, organizationId: $company->getKey());
        AwardApproved::dispatch($company->getKey(), $award->getKey());

        return $award;
    }

    public function reject(Organization $company, Award $award, User $actor, string $note): Award
    {
        $this->pending($award);
        $award->fill(['status' => 'rejected', 'decided_by' => $actor->getKey(), 'decided_at' => now(), 'decision_note' => $note, 'show_on_web' => false, 'version' => $award->version + 1])->save();
        $this->audit->record('recognition.award_rejected', $award, new: $this->snapshot($award), reason: $note, actor: $actor, organizationId: $company->getKey());

        return $award;
    }

    /** Taking back an award given wrong (kept, with the reason); off the website at once. */
    public function cancel(Organization $company, Award $award, User $actor, string $reason): Award
    {
        if (in_array($award->status, ['rejected', 'cancelled'], true)) {
            throw RecognitionException::decided();
        }
        $award->fill(['status' => 'cancelled', 'decided_by' => $actor->getKey(), 'decided_at' => now(), 'decision_note' => $reason, 'show_on_web' => false, 'version' => $award->version + 1])->save();
        $this->audit->record('recognition.award_cancelled', $award, new: $this->snapshot($award), reason: $reason, actor: $actor, organizationId: $company->getKey());

        return $award;
    }

    /**
     * On or off the website's wall of fame. Turning it on needs an approved
     * award and, by rule, consent: given before in the portal, or recorded
     * now by staff with how it was given (consent_note).
     */
    public function web(Organization $company, Organization $unit, Award $award, bool $show, ?string $consentNote, User $actor): Award
    {
        $old = $this->snapshot($award);
        if ($show) {
            if ($award->status !== 'approved') {
                throw RecognitionException::notApproved();
            }
            $note = $this->clean($consentNote);
            if ($note !== null) {
                $award->fill(['consent_source' => 'staff', 'consent_note' => $note, 'consent_by' => $actor->getKey(), 'consent_at' => now()]);
            } elseif (! $award->hasConsent() && $this->needsConsent($unit)) {
                throw RecognitionException::needsConsent();
            }
        }
        $award->fill(['show_on_web' => $show, 'version' => $award->version + 1])->save();
        $this->audit->record('recognition.web_changed', $award, old: $old, new: $this->snapshot($award), actor: $actor, organizationId: $company->getKey());

        return $award;
    }

    /** The person (or a student's guardian) agrees in the portal, or takes it back (off the website at once). */
    public function consent(Organization $company, Award $award, bool $agree, User $user): Award
    {
        $old = $this->snapshot($award);
        $award->fill($agree
            ? ['consent_source' => 'portal', 'consent_note' => null, 'consent_by' => $user->getKey(), 'consent_at' => now(), 'version' => $award->version + 1]
            : ['consent_source' => null, 'consent_note' => null, 'consent_by' => null, 'consent_at' => null, 'show_on_web' => false, 'version' => $award->version + 1])->save();
        $this->audit->record($agree ? 'recognition.consent_given' : 'recognition.consent_withdrawn', $award, old: $old, new: $this->snapshot($award), actor: $user, organizationId: $company->getKey());

        return $award;
    }

    public function needsConsent(Organization $unit): bool
    {
        return (bool) $this->rules->get('recognition.web_needs_consent', $this->contexts->forOrganization($unit));
    }

    private function checkType(Organization $company, ?string $typeId): void
    {
        if ($typeId !== null && ! $this->place->query(AwardType::class, $company)->whereKey($typeId)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['award_type_id' => __('recognition::recognition.validation.type')]);
        }
    }

    private function pending(Award $award): void
    {
        if ($award->status !== 'pending') {
            throw RecognitionException::notPending();
        }
    }

    private function clean(?string $text): ?string
    {
        $text = trim((string) $text);

        return $text === '' ? null : $text;
    }

    /** @return array<string, mixed> */
    private function snapshot(Award $award): array
    {
        return [
            // Ids only: names stay on the award, not in the log.
            'recipient_type' => $award->recipient_type, 'recipient_id' => $award->recipient_id,
            'award_type_id' => $award->award_type_id, 'title' => $award->texts('title'), 'awarded_on' => $award->awarded_on?->toDateString(),
            'gift' => $award->gift, 'cash_minor' => $award->cash_minor, 'currency' => $award->currency, 'status' => $award->status,
            'show_on_web' => $award->show_on_web, 'consent_source' => $award->consent_source,
        ];
    }
}
