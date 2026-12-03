<?php

namespace Modules\TradeSchemes\Http;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\Inventory\Services\Stock;
use Modules\TradeSchemes\Models\Claim;
use Modules\TradeSchemes\Models\CommissionLine;
use Modules\TradeSchemes\Models\CommissionPlan;
use Modules\TradeSchemes\Models\CommissionRun;
use Modules\TradeSchemes\Models\CommissionSlab;
use Modules\TradeSchemes\Models\Scheme;
use Modules\TradeSchemes\Models\Target;
use Modules\TradeSchemes\Models\TargetLine;
use Modules\TradeSchemes\Services\CommissionPlans;
use Modules\TradeSchemes\Services\CommissionRuns;
use Modules\TradeSchemes\Services\SchemeBooks;
use Modules\TradeSchemes\Services\Targets;

/**
 * DL-4a-2: targets (with achievement), commission plans, runs and claims as
 * the API shows them: names of dealers, items, categories and people, and
 * what the viewer may do next. Lines of dealers the viewer does not look
 * after are left out.
 */
class CommissionPresenter
{
    public function __construct(
        private DealerDirectory $directory,
        private Stock $stock,
        private SchemeBooks $books,
        private Targets $targets,
        private CommissionPlans $plans,
        private CommissionRuns $runs,
        private SchemesPresenter $schemes,
    ) {}

    /** @return array<string, mixed> */
    public function target(Target $target, ?User $viewer, array $users = []): array
    {
        $by = fn (?string $id) => $id === null ? null : ($users[$id] ?? null);
        $unit = $viewer === null ? null : Organization::query()->find($target->unit_id);

        return [
            'id' => $target->getKey(), 'unit_id' => $target->unit_id, 'number' => $target->number, 'name' => $target->textIn('name'), 'names' => $target->texts('name'),
            'basis' => $target->basis, 'period' => $target->period, 'starts_on' => $target->starts_on->toDateString(), 'ends_on' => $target->ends_on->toDateString(),
            'currency' => $target->currency, 'status' => $target->status, 'status_reason' => $target->status_reason, 'note' => $target->note,
            'created_by' => $by($target->created_by), 'submitted_by' => $by($target->submitted_by), 'approved_by' => $by($target->approved_by),
            'approved_at' => $target->approved_at?->toIso8601String(), 'version' => $target->version,
            'can' => $viewer === null ? null : $this->can($target->status, $unit, $viewer, [$target->created_by, $target->submitted_by], 'close'),
        ];
    }

    /**
     * @param  Collection<int, Target>  $targets
     * @return list<array<string, mixed>>
     */
    public function targets(Collection $targets, User $viewer): array
    {
        $users = $this->schemes->userNames($targets->flatMap(fn (Target $target) => [$target->created_by, $target->submitted_by, $target->approved_by])->filter()->values()->all());

        return $targets->map(fn (Target $target) => $this->target($target, $viewer, $users))->values()->all();
    }

    /**
     * The target with its lines and how far each has got.
     *
     * @param  list<string>|null  $dealerIds  the dealers the viewer looks after (null = all)
     * @return array<string, mixed>
     */
    public function fullTarget(Organization $company, Target $target, ?User $viewer, ?array $dealerIds): array
    {
        $lines = $this->targets->lines($company, $target)->when($dealerIds !== null, fn (Collection $lines) => $lines->whereIn('dealer_id', $dealerIds)->values());
        $reached = $this->targets->achievement($company, $target, $lines);
        $users = $this->schemes->userNames(array_values(array_filter([$target->created_by, $target->submitted_by, $target->approved_by])));

        return [
            ...$this->target($target, $viewer, $users),
            'lines' => $this->targetLines($company, $lines, $reached),
        ];
    }

    /**
     * @param  Collection<int, TargetLine>  $lines
     * @param  array<string, array{amount: int, achieved: int, achievement_bp: int}>  $reached
     * @return list<array<string, mixed>>
     */
    public function targetLines(Organization $company, Collection $lines, array $reached): array
    {
        $dealers = $this->directory->names($company, $lines->pluck('dealer_id')->all());
        $items = collect($this->stock->items($company, $lines->pluck('item_id')->filter()->unique()->values()->all() ?: ['-'], null, 2000))->keyBy('id');
        $categories = $lines->pluck('category_id')->filter()->isEmpty() ? [] : $this->stock->categories($company);

        return $lines->map(fn (TargetLine $line) => [
            'id' => $line->getKey(), 'dealer_id' => $line->dealer_id, 'dealer_number' => $dealers[$line->dealer_id]['number'] ?? null, 'dealer_name' => $dealers[$line->dealer_id]['name'] ?? null,
            'item_id' => $line->item_id, 'sku' => $items[$line->item_id]['sku'] ?? null, 'item_name' => $items[$line->item_id]['name'] ?? null,
            'category_id' => $line->category_id, 'category_name' => $line->category_id === null ? null : ($categories[$line->category_id] ?? null),
            'amount' => $line->amount, 'achieved' => $reached[(string) $line->getKey()]['achieved'] ?? 0,
            'achievement_bp' => $reached[(string) $line->getKey()]['achievement_bp'] ?? 0,
        ])->values()->all();
    }

    /** @return array<string, mixed> */
    public function plan(Organization $company, CommissionPlan $plan, ?User $viewer, bool $full = false): array
    {
        $users = $this->schemes->userNames(array_values(array_filter([$plan->created_by, $plan->submitted_by, $plan->approved_by])));
        $by = fn (?string $id) => $id === null ? null : ($users[$id] ?? null);
        $labels = $this->directory->labels($company, array_filter([$plan->tier_id]), array_filter([$plan->territory_id]));
        $unit = $viewer === null ? null : Organization::query()->find($plan->unit_id);
        $data = [
            'id' => $plan->getKey(), 'unit_id' => $plan->unit_id, 'number' => $plan->number, 'name' => $plan->textIn('name'), 'names' => $plan->texts('name'),
            'basis' => $plan->basis, 'target_id' => $plan->target_id,
            'target_number' => $plan->target_id === null ? null : $this->books->query(Target::class, $company)->whereKey($plan->target_id)->value('number'),
            'tier_id' => $plan->tier_id, 'tier_name' => $plan->tier_id === null ? null : ($labels['tiers'][$plan->tier_id] ?? null),
            'territory_id' => $plan->territory_id, 'territory_name' => $plan->territory_id === null ? null : ($labels['territories'][$plan->territory_id] ?? null),
            'starts_on' => $plan->starts_on->toDateString(), 'ends_on' => $plan->ends_on->toDateString(), 'currency' => $plan->currency,
            'status' => $plan->status, 'status_reason' => $plan->status_reason, 'note' => $plan->note,
            'created_by' => $by($plan->created_by), 'submitted_by' => $by($plan->submitted_by), 'approved_by' => $by($plan->approved_by),
            'approved_at' => $plan->approved_at?->toIso8601String(), 'version' => $plan->version,
            'can' => $viewer === null ? null : [
                ...$this->can($plan->status, $unit, $viewer, [$plan->created_by, $plan->submitted_by], 'end'),
                'run' => $unit !== null && Gate::forUser($viewer)->allows('trade_schemes.settle', $unit) && in_array($plan->status, ['active', 'ended'], true),
            ],
        ];

        return ! $full ? $data : [...$data, 'slabs' => $this->plans->slabs($company, $plan)
            ->map(fn (CommissionSlab $slab) => ['min_achievement_pct' => $slab->min_achievement_pct, 'rate_bp' => $slab->rate_bp])->values()->all()];
    }

    /**
     * @param  list<string>|null  $dealerIds  with lines: the dealers the viewer looks after (null = all)
     * @return array<string, mixed>
     */
    public function run(Organization $company, CommissionRun $run, ?User $viewer, bool $full = false, ?array $dealerIds = null): array
    {
        $users = $this->schemes->userNames(array_values(array_filter([$run->created_by, $run->submitted_by, $run->approved_by])));
        $by = fn (?string $id) => $id === null ? null : ($users[$id] ?? null);
        $unit = $viewer === null ? null : Organization::query()->find($run->unit_id);
        $settle = $unit !== null && Gate::forUser($viewer)->allows('trade_schemes.settle', $unit);
        $approve = $unit !== null && Gate::forUser($viewer)->allows('trade_schemes.approve', $unit);
        $plan = $this->books->query(CommissionPlan::class, $company)->whereKey($run->plan_id)->first();
        $data = [
            'id' => $run->getKey(), 'unit_id' => $run->unit_id, 'number' => $run->number, 'plan_id' => $run->plan_id,
            'plan_number' => $plan?->number, 'plan_name' => $plan?->textIn('name'), 'basis' => $run->basis,
            'period_from' => $run->period_from->toDateString(), 'period_to' => $run->period_to->toDateString(), 'currency' => $run->currency,
            'total_minor' => $run->total_minor, 'status' => $run->status, 'status_reason' => $run->status_reason,
            'created_by' => $by($run->created_by), 'submitted_by' => $by($run->submitted_by), 'approved_by' => $by($run->approved_by),
            'approved_at' => $run->approved_at?->toIso8601String(), 'version' => $run->version,
            'can' => $viewer === null ? null : [
                'submit' => $settle && $run->status === 'draft',
                'approve' => $approve && $run->status === 'pending' && ! in_array($viewer->getKey(), [$run->created_by, $run->submitted_by], true),
                'reject' => ($run->status === 'pending' && $approve) || ($run->status === 'draft' && $settle),
            ],
        ];
        if (! $full) {
            return $data;
        }
        $lines = $this->runs->lines($company, $run, $dealerIds);
        $dealers = $this->directory->names($company, $lines->pluck('dealer_id')->all());

        return [...$data, 'lines' => $lines->map(fn (CommissionLine $line) => [
            'dealer_id' => $line->dealer_id, 'dealer_number' => $dealers[$line->dealer_id]['number'] ?? null, 'dealer_name' => $dealers[$line->dealer_id]['name'] ?? null,
            'base_minor' => $line->base_minor, 'target_amount' => $line->target_amount, 'achieved' => $line->achieved, 'achievement_bp' => $line->achievement_bp,
            'rate_bp' => $line->rate_bp, 'amount_minor' => $line->amount_minor,
        ])->values()->all()];
    }

    /**
     * @param  Collection<int, Claim>  $claims
     * @param  bool  $staff  false for the dealer in the portal: no people, no next steps
     * @return list<array<string, mixed>>
     */
    public function claims(Organization $company, Collection $claims, ?User $viewer, bool $staff = true): array
    {
        $dealers = $this->directory->names($company, $claims->pluck('dealer_id')->all());
        $schemes = $this->books->query(Scheme::class, $company)->whereKey($claims->pluck('scheme_id')->filter()->unique()->values()->all())->get()->keyBy(fn (Scheme $scheme) => (string) $scheme->getKey());
        $runs = $this->books->query(CommissionRun::class, $company)->whereKey($claims->pluck('run_id')->filter()->unique()->values()->all())->pluck('number', 'id');
        $users = $staff ? $this->schemes->userNames($claims->flatMap(fn (Claim $claim) => [$claim->created_by, $claim->approved_by, $claim->settled_by])->filter()->values()->all()) : [];
        $by = fn (?string $id) => $id === null ? null : ($users[$id] ?? null);

        return $claims->map(function (Claim $claim) use ($dealers, $schemes, $runs, $by, $staff, $viewer) {
            $scheme = $claim->scheme_id === null ? null : ($schemes[$claim->scheme_id] ?? null);
            $data = [
                'id' => $claim->getKey(), 'number' => $claim->number, 'kind' => $claim->kind, 'dealer_id' => $claim->dealer_id,
                'dealer_number' => $dealers[$claim->dealer_id]['number'] ?? null, 'dealer_name' => $dealers[$claim->dealer_id]['name'] ?? null,
                'scheme_id' => $claim->scheme_id, 'scheme_number' => $scheme?->number, 'scheme_name' => $scheme?->textIn('name'),
                'run_id' => $claim->run_id, 'run_number' => $claim->run_id === null ? null : ($runs[$claim->run_id] ?? null),
                'amount_minor' => $claim->amount_minor, 'currency' => $claim->currency, 'status' => $claim->status, 'status_reason' => $claim->status_reason,
                'created_at' => $claim->created_at?->toIso8601String(), 'settled_at' => $claim->settled_at?->toIso8601String(),
            ];
            if (! $staff) {
                return $data;
            }
            $unit = $viewer === null ? null : Organization::query()->find($claim->unit_id);
            $approve = $unit !== null && Gate::forUser($viewer)->allows('trade_schemes.approve', $unit);
            $settle = $unit !== null && Gate::forUser($viewer)->allows('trade_schemes.settle', $unit);

            return [...$data, 'unit_id' => $claim->unit_id, 'credit_note_id' => $claim->credit_note_id,
                'created_by' => $by($claim->created_by), 'approved_by' => $by($claim->approved_by), 'settled_by' => $by($claim->settled_by),
                'approved_at' => $claim->approved_at?->toIso8601String(), 'version' => $claim->version,
                'can' => $viewer === null ? null : [
                    'approve' => $approve && $claim->status === 'pending' && $claim->created_by !== $viewer->getKey(),
                    'reject' => $approve && $claim->status === 'pending',
                    'settle' => $settle && $claim->status === 'approved' && $claim->approved_by !== $viewer->getKey(),
                ]];
        })->values()->all();
    }

    /**
     * What the viewer may do with a target or a plan.
     *
     * @param  list<?string>  $own  maker and sender
     * @return array<string, bool>
     */
    private function can(string $status, ?Organization $unit, User $viewer, array $own, string $finish): array
    {
        $edit = $unit !== null && Gate::forUser($viewer)->allows('trade_schemes.edit', $unit);
        $approve = $unit !== null && Gate::forUser($viewer)->allows('trade_schemes.approve', $unit);
        $open = in_array($status, ['draft', 'rejected'], true);

        return [
            'edit' => $edit && $open,
            'submit' => $edit && $open,
            'approve' => $approve && $status === 'pending' && ! in_array($viewer->getKey(), $own, true),
            'reject' => $approve && $status === 'pending',
            $finish => $status === 'active' ? $approve : ($edit && $open),
        ];
    }
}
