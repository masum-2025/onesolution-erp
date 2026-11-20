<?php

namespace Modules\FactoryErp\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Support\MoneyText;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\FactoryErp\Events\LcAmended;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Models\BackToBackLc;
use Modules\FactoryErp\Models\LcAmendment;
use Modules\FactoryErp\Models\LetterOfCredit;
use Modules\FactoryErp\Support\LcTerms;

/**
 * Amendments of a master or BTB L/C's terms (LcTerms): one waiting at a
 * time per L/C, numbered per L/C. Where the company asks for approval
 * (rule factory_erp.lc_amend_needs_approval) another person with
 * factory_erp.manage approves or rejects it (maker-checker); else it is
 * applied at once. Approving checks that the terms did not change since,
 * and runs the same checks as making the L/C. Every step is audited.
 */
class LcAmendments
{
    public function __construct(
        private Floor $floor,
        private LettersOfCredit $lcs,
        private BackToBackLcs $btbs,
        private AuditLogger $audit,
    ) {}

    /** @return Collection<int, LcAmendment> */
    public function of(Organization $company, string $kind, string $lcId): Collection
    {
        return $this->floor->query(LcAmendment::class, $company)->where('lc_kind', $kind)->where('lc_id', $lcId)->orderByDesc('number')->get();
    }

    /** Waiting amendments at the units (for approvers). */
    public function waitingCount(Organization $company, array $units): int
    {
        return $this->floor->query(LcAmendment::class, $company)->whereIn('unit_id', $units)->where('status', 'pending')->count();
    }

    /** @return Collection<int, LcAmendment> */
    public function waiting(Organization $company, array $units): Collection
    {
        return $this->floor->query(LcAmendment::class, $company)->whereIn('unit_id', $units)->where('status', 'pending')->orderBy('created_at')->get();
    }

    /**
     * Ask for an amendment; applied at once where the company does not ask for approval.
     *
     * @param  array{changes: array<string, mixed>, reason: string, accept_over_limit?: bool}  $data
     */
    public function request(Organization $company, Organization $unit, string $kind, Model $lc, array $data, User $actor): LcAmendment
    {
        return $this->floor->transaction($company, function () use ($company, $unit, $kind, $lc, $data, $actor) {
            $lc = $this->target($company, $kind, $lc->getKey(), true);
            $this->assertAmendable($kind, $lc);
            if ($this->floor->query(LcAmendment::class, $company)->where('lc_kind', $kind)->where('lc_id', $lc->getKey())->where('status', 'pending')->exists()) {
                throw FactoryException::amendmentPending();
            }
            $unknown = array_diff(array_keys($data['changes']), LcTerms::fields($kind));
            if ($unknown !== []) {
                throw ValidationException::withMessages(['changes' => __('factory_erp::factory.validation.amend_field', ['fields' => implode(', ', $unknown)])]);
            }
            $changes = LcTerms::diff($lc, $data['changes'], LcTerms::fields($kind));
            if ($changes === []) {
                throw FactoryException::amendmentNoChange();
            }
            $acceptOver = (bool) ($data['accept_over_limit'] ?? false);
            $this->check($company, $kind, $lc, $changes, $acceptOver);

            $number = (int) $this->floor->query(LcAmendment::class, $company)->where('lc_kind', $kind)->where('lc_id', $lc->getKey())->max('number') + 1;
            $amendment = $this->floor->query(LcAmendment::class, $company)->create([
                'organization_id' => $company->getKey(), 'unit_id' => $lc->unit_id, 'lc_kind' => $kind, 'lc_id' => $lc->getKey(), 'number' => $number,
                'changes' => $changes, 'reason' => trim($data['reason']), 'status' => 'pending', 'requested_by' => $actor->getKey(),
            ]);
            $this->audit->record('factory_erp.lc_amendment_asked', $amendment, new: ['lc_kind' => $kind, 'lc' => $lc->number, 'number' => $number, 'changes' => $changes, 'reason' => $amendment->reason],
                actor: $actor, organizationId: $company->getKey());

            if (! $this->btbs->amendsOnly($unit)) {
                $this->apply($company, $amendment, $lc, $acceptOver, $actor, null);
            }

            return $amendment->refresh();
        });
    }

    /** Another person with manage approves: the terms change on the L/C. */
    public function approve(Organization $company, LcAmendment $amendment, int $baseVersion, ?string $note, User $actor): LcAmendment
    {
        return $this->floor->transaction($company, function () use ($company, $amendment, $baseVersion, $note, $actor) {
            $amendment = $this->pending($company, $amendment, $baseVersion);
            if ($amendment->requested_by === $actor->getKey()) {
                throw FactoryException::ownAmendment();
            }
            $lc = $this->target($company, $amendment->lc_kind, $amendment->lc_id, true);
            $this->assertAmendable($amendment->lc_kind, $lc);
            foreach ($amendment->changes as $field => $change) {
                if (LcTerms::normal($field, LcTerms::value($lc, $field)) !== $change['old']) {
                    throw FactoryException::amendmentStale();
                }
            }
            // Going over the BTB limit was accepted when it was asked for; a company that blocks it still refuses here.
            $this->apply($company, $amendment, $lc, true, $actor, $note);

            return $amendment->refresh();
        });
    }

    public function reject(Organization $company, LcAmendment $amendment, int $baseVersion, string $note, User $actor): LcAmendment
    {
        return $this->decide($company, $amendment, $baseVersion, 'rejected', $note, $actor, mustBeOther: true);
    }

    /** Taken back by the person who asked (or a manager). */
    public function cancel(Organization $company, LcAmendment $amendment, int $baseVersion, User $actor): LcAmendment
    {
        return $this->decide($company, $amendment, $baseVersion, 'cancelled', null, $actor, mustBeOther: false);
    }

    public function target(Organization $company, string $kind, string $id, bool $lock = false): LetterOfCredit|BackToBackLc
    {
        $query = $this->floor->query($kind === 'btb' ? BackToBackLc::class : LetterOfCredit::class, $company)->whereKey($id);

        return ($lock ? $query->lockForUpdate() : $query)->first() ?? throw FactoryException::notFound($kind === 'btb' ? 'btb_lc' : 'lc');
    }

    private function assertAmendable(string $kind, Model $lc): void
    {
        $allowed = $kind === 'btb' ? ['open', 'accepted'] : ['open'];
        if (! in_array($lc->status, $allowed, true)) {
            throw FactoryException::wrongStatus();
        }
    }

    /** The same checks as saving the L/C with the new terms; nothing is saved. */
    private function check(Organization $company, string $kind, Model $lc, array $changes, bool $acceptOver): void
    {
        if ($kind === 'btb') {
            $this->btbs->checkTerms($company, $lc, $changes, $acceptOver);

            return;
        }
        $copy = $lc->replicate();
        $copy->setRawAttributes($lc->getAttributes());
        $copy->exists = true;
        $this->checkMaster($company, $copy, $changes);
    }

    /** @param  array<string, array{old: mixed, new: mixed}>  $changes */
    private function checkMaster(Organization $company, LetterOfCredit $lc, array $changes): void
    {
        foreach ($changes as $field => $change) {
            $lc->setAttribute($field, $change['new']);
        }
        if ($lc->latest_ship_on->greaterThan($lc->expires_on) || $lc->issued_on->greaterThan($lc->latest_ship_on)) {
            throw ValidationException::withMessages(['changes.latest_ship_on' => __('factory_erp::factory.validation.lc_dates')]);
        }
        $shipped = $this->lcs->usage($company, $lc)['shipped'];
        if ($lc->ceiling() < $shipped) {
            throw ValidationException::withMessages(['changes.amount_minor' => __('factory_erp::factory.validation.lc_amount_below_used', [
                'used' => MoneyText::shown($shipped, $lc->currency, app()->getLocale())])]);
        }
        if (array_key_exists('amount_minor', $changes)) {
            $position = $this->btbs->position($company, $lc);
            $limit = intdiv($lc->amount_minor * $position['percent'], 100);
            if ($position['used_minor'] > $limit && $this->btbs->rule('btb_over_limit', Organization::query()->find($lc->unit_id) ?? $company) === 'block') {
                throw FactoryException::btbOverLimit($limit, $position['used_minor'], $lc->currency, true);
            }
        }
    }

    private function apply(Organization $company, LcAmendment $amendment, Model $lc, bool $acceptOver, User $actor, ?string $note): void
    {
        if ($amendment->lc_kind === 'btb') {
            $this->btbs->applyTerms($company, $lc, $amendment->changes, $acceptOver);
        } else {
            $this->checkMaster($company, $lc, $amendment->changes);
            $lc->version++;
            $lc->save();
        }
        $amendment->forceFill(['status' => 'approved', 'decided_by' => $actor->getKey(), 'decided_at' => now(), 'decision_note' => $note, 'version' => $amendment->version + 1])->save();
        $this->audit->record('factory_erp.lc_amendment_approved', $amendment, old: ['status' => 'pending'],
            new: ['status' => 'approved', 'lc_kind' => $amendment->lc_kind, 'lc' => $lc->number, 'number' => $amendment->number, 'changes' => $amendment->changes,
                'same_person' => $amendment->requested_by === $actor->getKey()], actor: $actor, organizationId: $company->getKey());
        LcAmended::dispatch($company->getKey(), $amendment->getKey(), $amendment->lc_kind, $lc->getKey(), array_keys($amendment->changes));
    }

    private function decide(Organization $company, LcAmendment $amendment, int $baseVersion, string $to, ?string $note, User $actor, bool $mustBeOther): LcAmendment
    {
        return $this->floor->transaction($company, function () use ($company, $amendment, $baseVersion, $to, $note, $actor, $mustBeOther) {
            $amendment = $this->pending($company, $amendment, $baseVersion);
            if ($mustBeOther && $amendment->requested_by === $actor->getKey()) {
                throw FactoryException::ownAmendment();
            }
            $amendment->forceFill(['status' => $to, 'decided_by' => $actor->getKey(), 'decided_at' => now(), 'decision_note' => $note, 'version' => $amendment->version + 1])->save();
            $this->audit->record("factory_erp.lc_amendment_{$to}", $amendment, old: ['status' => 'pending'], new: ['status' => $to, 'note' => $note],
                actor: $actor, organizationId: $company->getKey());

            return $amendment;
        });
    }

    private function pending(Organization $company, LcAmendment $amendment, int $baseVersion): LcAmendment
    {
        $amendment = $this->floor->query(LcAmendment::class, $company)->whereKey($amendment->getKey())->lockForUpdate()->firstOrFail();
        if ($amendment->version !== $baseVersion) {
            throw FactoryException::versionConflict(['version' => $amendment->version]);
        }
        if ($amendment->status !== 'pending') {
            throw FactoryException::wrongStatus();
        }

        return $amendment;
    }
}
