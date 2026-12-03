<?php

namespace Modules\TradeSchemes\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\TradeSchemes\Exceptions\TradeSchemesException;
use Modules\TradeSchemes\Models\CommissionPlan;
use Modules\TradeSchemes\Models\CommissionSlab;
use Modules\TradeSchemes\Models\Target;

/**
 * DL-4a-2: commission plans for dealers. On what they were invoiced
 * (delivered less returns) or what they paid (cleared money), each basis
 * only while its rule (trade_schemes.commission_on_invoice /
 * commission_on_collection) is active at the plan's unit. Tied to an
 * approved target, the rate follows how much of the target each dealer
 * reached (slabs from an achievement %); without one, every dealer of the
 * unit (a tier and / or territory, if named) gets one flat rate. Made as a
 * draft, approved by someone other than the maker or sender, ended when no
 * longer used. Every step is in the audit log.
 */
class CommissionPlans
{
    public const STEPS = ['submit', 'approve', 'reject', 'end'];

    public function __construct(
        private SchemeBooks $books,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  list<string>  $unitIds
     * @param  array{status?: ?string, basis?: ?string, q?: ?string}  $filters
     * @return Builder<CommissionPlan>
     */
    public function list(Organization $company, array $unitIds, array $filters): Builder
    {
        $term = trim((string) ($filters['q'] ?? ''));

        return $this->books->query(CommissionPlan::class, $company)->whereIn('unit_id', $unitIds)
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['basis'] ?? null, fn ($query, $basis) => $query->where('basis', $basis))
            ->when($term !== '', fn ($query) => $query->where('number', 'like', '%'.addcslashes($term, '%_\\').'%'))
            ->orderByDesc('starts_on')->orderByDesc('number');
    }

    /** @param  list<string>  $unitIds */
    public function find(Organization $company, array $unitIds, string $id): CommissionPlan
    {
        return $this->books->query(CommissionPlan::class, $company)->whereIn('unit_id', $unitIds)->whereKey($id)->first()
            ?? throw TradeSchemesException::notFound('plan');
    }

    /** @return Collection<int, CommissionSlab> */
    public function slabs(Organization $company, CommissionPlan $plan): Collection
    {
        return $this->books->query(CommissionSlab::class, $company)->where('plan_id', $plan->getKey())->orderBy('min_achievement_pct')->get();
    }

    /** @param  array<string, mixed>  $data  Validated by CommissionPlanRequest; tier and territory checked by the caller. */
    public function create(Organization $company, Organization $unit, array $data, User $actor): CommissionPlan
    {
        if (($data['op_id'] ?? null) !== null) {
            $again = $this->books->query(CommissionPlan::class, $company)->where('op_id', $data['op_id'])->first();
            if ($again !== null) {
                return $again;
            }
        }

        return $this->books->transaction($company, function () use ($company, $unit, $data, $actor) {
            $plan = new CommissionPlan(['organization_id' => $company->getKey(), 'unit_id' => $unit->getKey(), 'currency' => $this->books->currency($company),
                ...array_intersect_key($data, array_flip(['basis', 'target_id', 'tier_id', 'territory_id', 'starts_on', 'ends_on', 'note']))]);
            $plan->putTexts('name', $data['name']);
            $plan->fill(['number' => $this->books->nextNumber($company, $unit, 'plan', (string) $this->books->rule('commission_prefix', $unit)),
                'status' => 'draft', 'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null]);
            $this->check($company, $unit, $plan);
            $plan->save();
            $this->putSlabs($company, $plan, $data['slabs'] ?? []);
            $this->audit->record('trade_schemes.plan_created', $plan, new: $this->values($company, $plan), actor: $actor, organizationId: $company->getKey());

            return $plan;
        });
    }

    /** A draft or sent-back plan; sent back, it becomes a draft again. @param  array<string, mixed>  $data */
    public function update(Organization $company, CommissionPlan $plan, array $data, User $actor): CommissionPlan
    {
        return $this->books->transaction($company, function () use ($company, $plan, $data, $actor) {
            $plan = $this->books->locked($company, $plan, (int) $data['base_version'], ['draft', 'rejected']);
            $old = $this->values($company, $plan);
            $plan->fill(array_intersect_key($data, array_flip(['basis', 'target_id', 'tier_id', 'territory_id', 'starts_on', 'ends_on', 'note'])));
            if (isset($data['name'])) {
                $plan->putTexts('name', $data['name']);
            }
            $this->check($company, $this->books->unit($plan->unit_id), $plan);
            $plan->fill(['status' => 'draft', 'status_reason' => null]);
            $plan->version++;
            $plan->save();
            if (array_key_exists('slabs', $data) || array_key_exists('target_id', $data)) {
                $this->putSlabs($company, $plan, $data['slabs'] ?? $this->slabs($company, $plan)->map(fn (CommissionSlab $slab) => $slab->only(['min_achievement_pct', 'rate_bp']))->all());
            }
            $this->audit->record('trade_schemes.plan_updated', $plan, old: $old, new: $this->values($company, $plan), actor: $actor, organizationId: $company->getKey());

            return $plan;
        });
    }

    /** A step of the plan's life; the caller has checked the permission for it. */
    public function step(Organization $company, CommissionPlan $plan, string $step, int $baseVersion, ?string $reason, User $actor): CommissionPlan
    {
        if ($step === 'reject' && trim((string) $reason) === '') {
            throw ValidationException::withMessages(['reason' => __('trade_schemes::trade_schemes.validation.reason_needed')]);
        }

        return $this->books->transaction($company, function () use ($company, $plan, $step, $baseVersion, $reason, $actor) {
            $from = ['submit' => ['draft', 'rejected'], 'approve' => ['pending'], 'reject' => ['pending'], 'end' => ['draft', 'rejected', 'active']][$step];
            $plan = $this->books->locked($company, $plan, $baseVersion, $from);
            $old = $this->values($company, $plan);
            if (in_array($step, ['submit', 'approve'], true)) {
                // The rule and the target again: either may have changed since the draft was saved.
                $this->check($company, $this->books->unit($plan->unit_id), $plan);
                if (! $this->books->query(CommissionSlab::class, $company)->where('plan_id', $plan->getKey())->exists()) {
                    throw TradeSchemesException::noSlabs();
                }
            }
            if ($step === 'approve' && in_array($actor->getKey(), [$plan->created_by, $plan->submitted_by], true)) {
                throw TradeSchemesException::ownApproval();
            }
            match ($step) {
                'submit' => $plan->fill(['status' => 'pending', 'submitted_by' => $actor->getKey(), 'status_reason' => null]),
                'approve' => $plan->fill(['status' => 'active', 'approved_by' => $actor->getKey(), 'approved_at' => now(), 'status_reason' => null]),
                'reject' => $plan->fill(['status' => 'rejected', 'status_reason' => $reason]),
                'end' => $plan->fill(['status' => 'ended', 'status_reason' => $reason]),
            };
            $plan->version++;
            $plan->save();
            $this->audit->record("trade_schemes.plan_{$step}", $plan, old: $old, new: $this->values($company, $plan), actor: $actor, organizationId: $company->getKey());

            return $plan;
        });
    }

    /** Whether commission on the basis is on at the unit. */
    public function basisOn(Organization $unit, string $basis): bool
    {
        return $this->books->rule("commission_on_{$basis}", $unit) === 'active';
    }

    /** The basis switched on by rule; a target approved, of this unit or above, giving the plan its dates; otherwise dates in order. */
    private function check(Organization $company, Organization $unit, CommissionPlan $plan): void
    {
        if (! $this->basisOn($unit, $plan->basis)) {
            throw TradeSchemesException::basisOff($plan->basis);
        }
        if ($plan->target_id !== null) {
            $target = $this->books->query(Target::class, $company)->whereKey($plan->target_id)->whereIn('unit_id', $this->books->upwardIds($company, $unit))
                ->whereIn('status', ['active', 'closed'])->first() ?? throw TradeSchemesException::notFound('target');
            $plan->fill(['starts_on' => $target->starts_on->toDateString(), 'ends_on' => $target->ends_on->toDateString(), 'tier_id' => null, 'territory_id' => null]);

            return;
        }
        if ($plan->starts_on === null || $plan->ends_on === null) {
            throw ValidationException::withMessages(['starts_on' => __('trade_schemes::trade_schemes.validation.dates_needed')]);
        }
        if ($plan->ends_on->lessThan($plan->starts_on)) {
            throw ValidationException::withMessages(['ends_on' => __('trade_schemes::trade_schemes.validation.ends_before_start')]);
        }
    }

    /**
     * The plan's slabs replaced by these. Without a target there is one flat rate (from 0%).
     *
     * @param  list<array{min_achievement_pct: int, rate_bp: int}>  $rows
     */
    private function putSlabs(Organization $company, CommissionPlan $plan, array $rows): void
    {
        if ($plan->target_id === null && $rows !== [] && (count($rows) !== 1 || (int) $rows[0]['min_achievement_pct'] !== 0)) {
            throw ValidationException::withMessages(['slabs' => __('trade_schemes::trade_schemes.validation.flat_rate')]);
        }
        $this->books->query(CommissionSlab::class, $company)->where('plan_id', $plan->getKey())->delete();
        foreach ($rows as $row) {
            (new CommissionSlab(['organization_id' => $company->getKey(), 'plan_id' => $plan->getKey(),
                'min_achievement_pct' => (int) $row['min_achievement_pct'], 'rate_bp' => (int) $row['rate_bp']]))->save();
        }
    }

    /** @return array<string, mixed> What the audit log keeps of a plan (with its slabs). */
    private function values(Organization $company, CommissionPlan $plan): array
    {
        return [
            'number' => $plan->number, 'name' => $plan->texts('name'), 'status' => $plan->status, 'basis' => $plan->basis, 'target_id' => $plan->target_id,
            'tier_id' => $plan->tier_id, 'territory_id' => $plan->territory_id, 'starts_on' => $plan->starts_on?->toDateString(), 'ends_on' => $plan->ends_on?->toDateString(),
            'slabs' => $this->slabs($company, $plan)->map(fn (CommissionSlab $slab) => [$slab->min_achievement_pct, $slab->rate_bp])->values()->all(),
        ];
    }
}
