<?php

namespace Modules\TradeSchemes\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\DealerSales\Services\SalesFacts;
use Modules\TradeSchemes\Exceptions\TradeSchemesException;
use Modules\TradeSchemes\Models\CommissionLine;
use Modules\TradeSchemes\Models\CommissionPlan;
use Modules\TradeSchemes\Models\CommissionRun;
use Modules\TradeSchemes\Models\CommissionSlab;
use Modules\TradeSchemes\Models\Target;
use Modules\TradeSchemes\Models\TargetLine;

/**
 * DL-4a-2: a commission plan worked out for a period that has ended. Per
 * dealer the base (invoiced: delivered less returns; or paid: cleared money),
 * and with a target how much of it was reached (all the dealer's target lines
 * together), the rate of the highest slab reached and the commission (base x
 * rate). Made and sent by one person, approved by another: then each dealer's
 * commission becomes a claim. One run per plan and period, unless sent back.
 * Every step is in the audit log.
 */
class CommissionRuns
{
    public const STEPS = ['submit', 'approve', 'reject'];

    public function __construct(
        private SchemeBooks $books,
        private SalesFacts $facts,
        private DealerDirectory $directory,
        private CommissionPlans $plans,
        private Targets $targets,
        private Claims $claims,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  list<string>  $unitIds
     * @param  array{status?: ?string, plan_id?: ?string}  $filters
     * @return Builder<CommissionRun>
     */
    public function list(Organization $company, array $unitIds, array $filters): Builder
    {
        return $this->books->query(CommissionRun::class, $company)->whereIn('unit_id', $unitIds)
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['plan_id'] ?? null, fn ($query, $plan) => $query->where('plan_id', $plan))
            ->orderByDesc('period_to')->orderByDesc('number');
    }

    /** @param  list<string>  $unitIds */
    public function find(Organization $company, array $unitIds, string $id): CommissionRun
    {
        return $this->books->query(CommissionRun::class, $company)->whereIn('unit_id', $unitIds)->whereKey($id)->first()
            ?? throw TradeSchemesException::notFound('run');
    }

    /**
     * @param  list<string>|null  $dealerIds  null = every dealer
     * @return Collection<int, CommissionLine>
     */
    public function lines(Organization $company, CommissionRun $run, ?array $dealerIds = null): Collection
    {
        return $this->books->query(CommissionLine::class, $company)->where('run_id', $run->getKey())
            ->when($dealerIds !== null, fn ($query) => $query->whereIn('dealer_id', $dealerIds))->orderByDesc('amount_minor')->orderBy('id')->get();
    }

    /**
     * Works the plan out for the period (a target's plan: the target's period).
     *
     * @param  array{period_from?: ?string, period_to?: ?string, op_id?: ?string}  $data
     */
    public function create(Organization $company, CommissionPlan $plan, array $data, User $actor): CommissionRun
    {
        if (($data['op_id'] ?? null) !== null) {
            $again = $this->books->query(CommissionRun::class, $company)->where('op_id', $data['op_id'])->first();
            if ($again !== null) {
                return $again;
            }
        }
        if (! in_array($plan->status, ['active', 'ended'], true)) {
            throw TradeSchemesException::wrongStatus($plan->status);
        }
        $unit = $this->books->unit($plan->unit_id);
        if (! $this->plans->basisOn($unit, $plan->basis)) {
            throw TradeSchemesException::basisOff($plan->basis);
        }
        [$from, $to] = $plan->target_id !== null ? [$plan->starts_on, $plan->ends_on] : $this->period($plan, $data);
        if (! $to->lessThan($this->books->today($company))) {
            throw TradeSchemesException::periodOpen($to->toDateString());
        }

        return $this->books->transaction($company, function () use ($company, $plan, $unit, $from, $to, $data, $actor) {
            $key = "{$plan->getKey()}|{$from->toDateString()}|{$to->toDateString()}";
            $open = $this->books->query(CommissionRun::class, $company)->where('open_key', $key)->lockForUpdate()->first();
            if ($open !== null) {
                throw TradeSchemesException::runExists($open->number);
            }
            $run = new CommissionRun([
                'organization_id' => $company->getKey(), 'unit_id' => $unit->getKey(), 'plan_id' => $plan->getKey(), 'basis' => $plan->basis,
                'period_from' => $from->toDateString(), 'period_to' => $to->toDateString(), 'currency' => $plan->currency, 'status' => 'draft',
                'number' => $this->books->nextNumber($company, $unit, 'run', $this->books->rule('commission_prefix', $unit).'R'),
                'created_by' => $actor->getKey(), 'open_key' => $key, 'op_id' => $data['op_id'] ?? null,
            ]);
            $run->save();
            $total = 0;
            foreach ($this->work($company, $plan, $unit, $from, $to) as $row) {
                (new CommissionLine(['organization_id' => $company->getKey(), 'run_id' => $run->getKey(), ...$row]))->save();
                $total += $row['amount_minor'];
            }
            $run->total_minor = $total;
            $run->save();
            $this->audit->record('trade_schemes.run_created', $run, new: $this->values($run), actor: $actor, organizationId: $company->getKey());

            return $run;
        });
    }

    /** A step of the run's life; the caller has checked the permission for it. */
    public function step(Organization $company, CommissionRun $run, string $step, int $baseVersion, ?string $reason, User $actor): CommissionRun
    {
        if ($step === 'reject' && trim((string) $reason) === '') {
            throw ValidationException::withMessages(['reason' => __('trade_schemes::trade_schemes.validation.reason_needed')]);
        }

        return $this->books->transaction($company, function () use ($company, $run, $step, $baseVersion, $reason, $actor) {
            $run = $this->books->locked($company, $run, $baseVersion, ['submit' => ['draft'], 'approve' => ['pending'], 'reject' => ['draft', 'pending']][$step]);
            $old = $this->values($run);
            if ($step === 'approve' && in_array($actor->getKey(), [$run->created_by, $run->submitted_by], true)) {
                throw TradeSchemesException::ownApproval();
            }
            match ($step) {
                'submit' => $run->fill(['status' => 'pending', 'submitted_by' => $actor->getKey()]),
                'approve' => $run->fill(['status' => 'approved', 'approved_by' => $actor->getKey(), 'approved_at' => now()]),
                // Sent back, the period is free for a new run.
                'reject' => $run->fill(['status' => 'rejected', 'status_reason' => $reason, 'open_key' => null]),
            };
            $run->version++;
            $run->save();
            if ($step === 'approve') {
                $this->claims->fromRun($company, $run);
            }
            $this->audit->record("trade_schemes.run_{$step}", $run, old: $old, new: $this->values($run), actor: $actor, organizationId: $company->getKey());

            return $run;
        });
    }

    /**
     * The period asked for, inside the plan's dates.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function period(CommissionPlan $plan, array $data): array
    {
        if (($data['period_from'] ?? null) === null || ($data['period_to'] ?? null) === null) {
            throw ValidationException::withMessages(['period_from' => __('trade_schemes::trade_schemes.validation.dates_needed')]);
        }
        $from = CarbonImmutable::parse($data['period_from']);
        $to = CarbonImmutable::parse($data['period_to']);
        if ($to->lessThan($from) || $from->lessThan($plan->starts_on) || $to->greaterThan($plan->ends_on)) {
            throw ValidationException::withMessages(['period_from' => __('trade_schemes::trade_schemes.validation.inside_plan', ['from' => $plan->starts_on->toDateString(), 'to' => $plan->ends_on->toDateString()])]);
        }

        return [$from, $to];
    }

    /**
     * Each dealer's line: with a target its dealers; otherwise the dealers of
     * the plan's unit (and tier / territory) that bought or paid in the period.
     *
     * @return list<array{dealer_id: string, base_minor: int, target_amount: ?int, achieved: ?int, achievement_bp: ?int, rate_bp: int, amount_minor: int}>
     */
    private function work(Organization $company, CommissionPlan $plan, Organization $unit, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $slabs = $this->books->query(CommissionSlab::class, $company)->where('plan_id', $plan->getKey())->orderByDesc('min_achievement_pct')->get();
        $target = $plan->target_id === null ? null : $this->books->query(Target::class, $company)->whereKey($plan->target_id)->first();
        $targetLines = $target === null ? collect() : $this->targets->lines($company, $target);
        $dealerIds = $target === null ? null : $targetLines->pluck('dealer_id')->unique()->values()->all();
        $base = $plan->basis === 'invoice'
            ? collect($this->facts->dealerTotals($company, $from->toDateString(), $to->toDateString(), $dealerIds))->map(fn (array $row) => $row['value_minor'])->all()
            : $this->facts->collected($company, $from->toDateString(), $to->toDateString(), $dealerIds);
        if ($dealerIds === null) {
            $units = $this->books->subtreeIds($unit);
            $dealerIds = collect(array_keys($base))->map(fn ($id) => (string) $id)->filter(function (string $id) use ($company, $plan, $units) {
                $dealer = $this->directory->find($company, $id);

                return $dealer !== null && in_array($dealer['unit_id'], $units, true)
                    && ($plan->tier_id === null || $dealer['tier_id'] === $plan->tier_id)
                    && ($plan->territory_id === null || in_array($plan->territory_id, $dealer['territory_path'], true));
            })->values()->all();
        }
        $reached = $target === null ? [] : $this->targets->achievement($company, $target, $targetLines);
        $rows = [];
        foreach ($dealerIds as $dealer) {
            $amount = $achieved = null;
            $bp = null;
            if ($target !== null) {
                $mine = $targetLines->where('dealer_id', $dealer);
                $amount = (int) $mine->sum('amount');
                $achieved = (int) $mine->sum(fn (TargetLine $line) => $reached[(string) $line->getKey()]['achieved'] ?? 0);
                $bp = $amount <= 0 ? 0 : max(0, intdiv($achieved * 10000, $amount));
            }
            $slab = $slabs->first(fn (CommissionSlab $slab) => $bp === null || $slab->min_achievement_pct * 100 <= $bp);
            $rate = $slab?->rate_bp ?? 0;
            $paid = max(0, (int) ($base[$dealer] ?? 0));
            $rows[] = ['dealer_id' => $dealer, 'base_minor' => $paid, 'target_amount' => $amount, 'achieved' => $achieved, 'achievement_bp' => $bp,
                'rate_bp' => $rate, 'amount_minor' => intdiv($paid * $rate + 5000, 10000)];
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private function values(CommissionRun $run): array
    {
        return [
            'number' => $run->number, 'plan_id' => $run->plan_id, 'basis' => $run->basis, 'status' => $run->status, 'status_reason' => $run->status_reason,
            'period_from' => $run->period_from?->toDateString(), 'period_to' => $run->period_to?->toDateString(), 'total_minor' => $run->total_minor,
        ];
    }
}
