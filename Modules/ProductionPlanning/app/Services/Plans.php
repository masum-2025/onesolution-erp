<?php

namespace Modules\ProductionPlanning\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Modules\FactoryErp\Services\BuyerOrders;
use Modules\FactoryErp\Services\StyleCosting;
use Modules\ProductionPlanning\Events\PlanCancelled;
use Modules\ProductionPlanning\Events\PlanFirmed;
use Modules\ProductionPlanning\Exceptions\PlanningException;
use Modules\ProductionPlanning\Models\Plan;
use Modules\ProductionPlanning\Models\PlanDay;

/**
 * Plans: an order (or part of it) on a line, queued behind the line's other
 * plans. Its start and end are worked out (Scheduler) whenever its line
 * changes: a plan added, moved, resized, split or cancelled, a capacity row
 * or a calendar day changed. A firm plan never moves later because of
 * someone's planning: such a change is refused and says which plan is in
 * the way (unfirm it first). Changes of the line itself (capacity,
 * calendar) are facts, so they may move a firm plan too.
 *
 * A plan's order is a confirmed or running factory order (FactoryErp's
 * BuyerOrders); its minutes per piece come from the style's operations
 * (StyleCosting) unless typed. All plans of an order together never have
 * more pieces than the order. Every step is audited.
 */
class Plans
{
    /** Orders that may be planned. */
    public const OPEN_ORDERS = ['confirmed', 'in_production'];

    public function __construct(
        private Planner $planner,
        private Numbers $numbers,
        private Capacities $capacities,
        private BuyerOrders $orders,
        private StyleCosting $styles,
        private Curves $curves,
        private AuditLogger $audit,
    ) {}

    /**
     * @param  list<string>  $unitIds
     * @param  array{status?: string|null, line_id?: string|null, order_id?: string|null}  $filters
     * @return Collection<int, Plan>
     */
    public function list(Organization $company, array $unitIds, array $filters = []): Collection
    {
        return $this->planner->query(Plan::class, $company)->whereIn('unit_id', $unitIds)
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['line_id'] ?? null, fn ($query, $line) => $query->where('line_id', $line))
            ->when($filters['order_id'] ?? null, fn ($query, $order) => $query->where('order_id', $order))
            ->orderBy('line_id')->orderBy('sequence')->limit(500)->get();
    }

    /**
     * Pieces already planned per order (plans not cancelled).
     *
     * @param  list<string>  $orderIds
     * @return array<string, int>
     */
    public function planned(Organization $company, array $orderIds, ?string $exceptPlanId = null): array
    {
        return $this->planner->query(Plan::class, $company)->whereIn('order_id', $orderIds)->where('status', '!=', 'cancelled')
            ->when($exceptPlanId !== null, fn ($query) => $query->whereKeyNot($exceptPlanId))
            ->get(['order_id', 'quantity'])->groupBy('order_id')->map(fn ($plans) => (int) $plans->sum('quantity'))->all();
    }

    /**
     * @param  list<string>  $planIds
     * @return Collection<string, Collection<int, PlanDay>>
     */
    public function days(Organization $company, array $planIds): Collection
    {
        return $this->planner->query(PlanDay::class, $company)->whereIn('plan_id', $planIds)->orderBy('day')->get()->groupBy('plan_id');
    }

    /** ok, tight (ends within the buffer days before shipping) or late (ends after the ship date). */
    public static function shipState(?CarbonImmutable $end, ?string $shipOn, int $bufferDays): string
    {
        if ($end === null || $shipOn === null) {
            return 'ok';
        }
        $ship = CarbonImmutable::parse($shipOn, 'UTC');
        if ($end->gt($ship)) {
            return 'late';
        }

        return $end->gt($ship->subDays($bufferDays)) ? 'tight' : 'ok';
    }

    /**
     * A plan of an order on a line; the same op id again returns it.
     *
     * @param  array{id: string, unit_id: string, code: string, is_active: bool}  $line
     * @param  array<string, mixed>  $data  Validated by PlanRequest.
     */
    public function create(Organization $company, array $line, array $data, User $actor): Plan
    {
        if (! empty($data['op_id']) && ($done = $this->planner->query(Plan::class, $company)->where('op_id', $data['op_id'])->first()) !== null) {
            return $done;
        }
        $this->activeLine($line);
        $order = $this->openOrder($company, $data['order_id']);
        $this->checkQuantity($company, $order, (int) $data['quantity'], null);
        $smv = (int) ($data['smv_milli'] ?? 0) ?: (int) ($this->styles->costing($company, $order['style_id'])['smv_milli'] ?? 0);
        if ($smv <= 0) {
            throw PlanningException::noMinutes();
        }
        $curve = $this->curves->active($company, $data['curve_id'] ?? null);

        return $this->planner->transaction($company, function () use ($company, $line, $data, $actor, $order, $smv, $curve) {
            $today = $this->planner->today($company);
            $plan = new Plan;
            $plan->fill([
                'organization_id' => $company->getKey(), 'unit_id' => $line['unit_id'], 'number' => $this->numbers->next($company, $today),
                'line_id' => $line['id'], 'order_id' => $order['id'], 'style_id' => $order['style_id'], 'quantity' => (int) $data['quantity'],
                'smv_milli' => $smv, 'curve_id' => $curve?->getKey(), 'curve_steps' => $curve?->steps,
                'earliest_on' => $data['earliest_on'] ?? $today->toDateString(), 'sequence' => 0, 'status' => 'draft',
                'note' => $data['note'] ?? null, 'created_by' => $actor->getKey(), 'op_id' => $data['op_id'] ?? null, 'version' => 1,
            ])->save();
            $this->place($company, $plan, $data['position'] ?? null);
            $this->reflow($company, $line['id'], true);
            $plan->refresh();
            $this->audit->record('production_planning.plan_created', $plan, new: $this->values($plan), actor: $actor, organizationId: $company->getKey());

            return $plan;
        });
    }

    /**
     * A draft plan changed: another line, day, place in the queue, pieces, minutes, curve or note.
     *
     * @param  array<string, mixed>  $data  Validated by PlanRequest.
     * @param  array{id: string, unit_id: string, code: string, is_active: bool}|null  $toLine
     */
    public function update(Organization $company, Plan $plan, int $baseVersion, array $data, ?array $toLine, User $actor): Plan
    {
        if ($toLine !== null) {
            $this->activeLine($toLine);
        }
        if (isset($data['quantity'])) {
            $this->checkQuantity($company, $this->openOrder($company, $plan->order_id), (int) $data['quantity'], $plan->getKey());
        }
        $curve = array_key_exists('curve_id', $data) ? $this->curves->active($company, $data['curve_id']) : false;

        return $this->planner->transaction($company, function () use ($company, $plan, $baseVersion, $data, $toLine, $actor, $curve) {
            $plan = $this->planner->locked($company, $plan, $baseVersion, ['draft']);
            $old = $this->values($plan);
            $fromLine = $plan->line_id;
            $plan->fill(array_intersect_key($data, array_flip(['quantity', 'smv_milli', 'earliest_on', 'note'])));
            if ($curve !== false) {
                $plan->fill(['curve_id' => $curve?->getKey(), 'curve_steps' => $curve?->steps]);
            }
            if ($toLine !== null) {
                $plan->fill(['line_id' => $toLine['id'], 'unit_id' => $toLine['unit_id']]);
            }
            $plan->version++;
            $plan->save();
            if ($plan->line_id !== $fromLine || isset($data['earliest_on']) || isset($data['position'])) {
                $this->place($company, $plan, $data['position'] ?? null);
            }
            if ($plan->line_id !== $fromLine) {
                $this->renumber($company, $fromLine);
                $this->reflow($company, $fromLine, true);
            }
            $this->reflow($company, $plan->line_id, true);
            $plan->refresh();
            $this->audit->record('production_planning.plan_updated', $plan, old: $old, new: $this->values($plan), actor: $actor, organizationId: $company->getKey());

            return $plan;
        });
    }

    /** Draft -> firm: its start becomes its earliest day, so no other plan pushes it later. */
    public function firm(Organization $company, Plan $plan, int $baseVersion, User $actor): Plan
    {
        $plan = $this->planner->transaction($company, function () use ($company, $plan, $baseVersion, $actor) {
            $plan = $this->planner->locked($company, $plan, $baseVersion, ['draft']);
            $plan->fill(['status' => 'firm', 'earliest_on' => $plan->start_on?->toDateString() ?? $plan->earliest_on->toDateString(), 'firmed_by' => $actor->getKey(), 'firmed_at' => now()]);
            $plan->version++;
            $plan->save();
            $this->audit->record('production_planning.plan_firmed', $plan, new: $this->values($plan), actor: $actor, organizationId: $company->getKey());

            return $plan;
        });
        PlanFirmed::dispatch($company->getKey(), $plan->getKey(), $plan->order_id, $plan->line_id);

        return $plan;
    }

    public function unfirm(Organization $company, Plan $plan, int $baseVersion, User $actor): Plan
    {
        return $this->planner->transaction($company, function () use ($company, $plan, $baseVersion, $actor) {
            $plan = $this->planner->locked($company, $plan, $baseVersion, ['firm']);
            $plan->fill(['status' => 'draft', 'firmed_by' => null, 'firmed_at' => null]);
            $plan->version++;
            $plan->save();
            $this->audit->record('production_planning.plan_unfirmed', $plan, new: $this->values($plan), actor: $actor, organizationId: $company->getKey());

            return $plan;
        });
    }

    /** Firm -> done: made. Its days from tomorrow are given back to the line. */
    public function done(Organization $company, Plan $plan, int $baseVersion, User $actor): Plan
    {
        return $this->planner->transaction($company, function () use ($company, $plan, $baseVersion, $actor) {
            $plan = $this->planner->locked($company, $plan, $baseVersion, ['firm']);
            $plan->status = 'done';
            $plan->version++;
            $plan->save();
            $this->planner->query(PlanDay::class, $company)->where('plan_id', $plan->getKey())
                ->where('day', '>', $this->planner->today($company)->toDateString())->delete();
            $this->renumber($company, $plan->line_id);
            $this->reflow($company, $plan->line_id, true);
            $this->audit->record('production_planning.plan_done', $plan, new: $this->values($plan), actor: $actor, organizationId: $company->getKey());

            return $plan;
        });
    }

    public function cancel(Organization $company, Plan $plan, int $baseVersion, string $reason, User $actor): Plan
    {
        $plan = $this->planner->transaction($company, function () use ($company, $plan, $baseVersion, $reason, $actor) {
            $plan = $this->planner->locked($company, $plan, $baseVersion, Plan::ACTIVE);
            $plan->fill(['status' => 'cancelled', 'cancel_reason' => $reason]);
            $plan->version++;
            $plan->save();
            $this->planner->query(PlanDay::class, $company)->where('plan_id', $plan->getKey())->delete();
            $this->renumber($company, $plan->line_id);
            $this->reflow($company, $plan->line_id, true);
            $this->audit->record('production_planning.plan_cancelled', $plan, new: [...$this->values($plan), 'reason' => $reason], actor: $actor, organizationId: $company->getKey());

            return $plan;
        });
        PlanCancelled::dispatch($company->getKey(), $plan->getKey(), $plan->order_id, $plan->line_id);

        return $plan;
    }

    /**
     * A draft plan in two: it keeps the pieces given, the rest becomes a new
     * draft plan (on another line or from another day if given) right after it.
     *
     * @param  array<string, mixed>  $data  quantity (kept), line_id?, earliest_on?
     * @param  array{id: string, unit_id: string, code: string, is_active: bool}|null  $toLine
     */
    public function split(Organization $company, Plan $plan, int $baseVersion, array $data, ?array $toLine, User $actor): Plan
    {
        if ($toLine !== null) {
            $this->activeLine($toLine);
        }

        return $this->planner->transaction($company, function () use ($company, $plan, $baseVersion, $data, $toLine, $actor) {
            $plan = $this->planner->locked($company, $plan, $baseVersion, ['draft']);
            $keep = (int) $data['quantity'];
            if ($keep >= $plan->quantity) {
                throw PlanningException::overPlanned($plan->quantity - 1);
            }
            $rest = $plan->replicate(['number', 'op_id', 'start_on', 'end_on', 'sequence']);
            $rest->fill([
                'number' => $this->numbers->next($company, $this->planner->today($company)), 'quantity' => $plan->quantity - $keep,
                'line_id' => $toLine['id'] ?? $plan->line_id, 'unit_id' => $toLine['unit_id'] ?? $plan->unit_id,
                'earliest_on' => $data['earliest_on'] ?? $plan->earliest_on->toDateString(), 'sequence' => 0, 'created_by' => $actor->getKey(), 'version' => 1,
            ]);
            $rest->save();
            $plan->quantity = $keep;
            $plan->version++;
            $plan->save();
            $this->place($company, $rest, $rest->line_id === $plan->line_id ? $plan->sequence + 1 : null);
            $this->reflow($company, $plan->line_id, true);
            if ($rest->line_id !== $plan->line_id) {
                $this->reflow($company, $rest->line_id, true);
            }
            $plan->refresh();
            $this->audit->record('production_planning.plan_split', $plan, new: [...$this->values($plan), 'new_plan' => $rest->number, 'new_quantity' => $rest->quantity], actor: $actor, organizationId: $company->getKey());

            return $plan;
        });
    }

    /**
     * Works the line's draft and firm plans out again, in queue order, and
     * keeps their days. Strict (someone's planning): a firm plan that would
     * start or end later is refused.
     *
     * @return list<string> Numbers of the plans whose start or end changed.
     */
    public function reflow(Organization $company, string $lineId, bool $strict): array
    {
        $plans = $this->planner->query(Plan::class, $company)->where('line_id', $lineId)->whereIn('status', Plan::ACTIVE)
            ->orderBy('sequence')->lockForUpdate()->get();
        if ($plans->isEmpty()) {
            return [];
        }
        $line = $this->capacities->line($company, $lineId);
        $result = Scheduler::run($plans->map(fn (Plan $plan) => [
            'key' => $plan->getKey(), 'earliest' => $plan->earliest_on, 'quantity' => $plan->quantity,
            'smv_milli' => $plan->smv_milli, 'steps' => $plan->curve_steps,
        ])->all(), $this->capacities->forLine($company, $line), $line['code']);
        $existing = $this->days($company, $plans->modelKeys());
        $moved = [];

        foreach ($plans as $plan) {
            $new = $result[$plan->getKey()];
            if ($strict && $plan->status === 'firm' && $plan->start_on !== null
                && ($new['start']->gt($plan->start_on) || $new['end']->gt($plan->end_on))) {
                throw PlanningException::firmWouldMove($plan->number);
            }
            $had = ($existing[$plan->getKey()] ?? collect())->map(fn (PlanDay $day) => [
                'day' => $day->day->toDateString(), 'capacity_milli' => $day->capacity_milli, 'target' => $day->target,
            ])->values()->all();
            if ($had !== $new['days']) {
                $this->planner->query(PlanDay::class, $company)->where('plan_id', $plan->getKey())->delete();
                $this->planner->query(PlanDay::class, $company)->insert(array_map(fn (array $day) => [
                    'id' => (string) Str::ulid(), 'organization_id' => $company->getKey(), 'plan_id' => $plan->getKey(), 'line_id' => $lineId, ...$day,
                ], $new['days']));
            }
            $changed = $plan->start_on?->toDateString() !== $new['start']->toDateString() || $plan->end_on?->toDateString() !== $new['end']->toDateString();
            if ($changed) {
                if ($plan->start_on !== null) {
                    $moved[] = $plan->number;
                    $plan->version++;
                }
                $plan->start_on = $new['start']->toDateString();
                $plan->end_on = $new['end']->toDateString();
                $plan->save();
            }
        }

        return $moved;
    }

    /** @param  array{is_active: bool, code: string}  $line */
    private function activeLine(array $line): void
    {
        if (! $line['is_active']) {
            throw PlanningException::inactive($line['code']);
        }
    }

    /** @return array<string, mixed> A confirmed or running order of the company. */
    private function openOrder(Organization $company, string $orderId): array
    {
        $order = $this->orders->summary($company, $orderId) ?? throw PlanningException::notFound('order');
        if (! in_array($order['status'], self::OPEN_ORDERS, true)) {
            throw PlanningException::orderNotOpen((string) $order['number']);
        }

        return $order;
    }

    /** @param  array<string, mixed>  $order */
    private function checkQuantity(Organization $company, array $order, int $quantity, ?string $exceptPlanId): void
    {
        $open = (int) $order['pieces'] - ($this->planned($company, [$order['id']], $exceptPlanId)[$order['id']] ?? 0);
        if ($quantity > $open) {
            throw PlanningException::overPlanned(max(0, $open));
        }
    }

    /**
     * Puts the plan in its line's queue: at the position given (1 = first),
     * else before the first plan that starts after its earliest day.
     */
    private function place(Organization $company, Plan $plan, ?int $position): void
    {
        $others = $this->planner->query(Plan::class, $company)->where('line_id', $plan->line_id)->whereIn('status', Plan::ACTIVE)
            ->whereKeyNot($plan->getKey())->orderBy('sequence')->get()->values();
        $index = $position !== null
            ? max(0, min($others->count(), $position - 1))
            : $others->search(fn (Plan $other) => $other->start_on !== null && $other->start_on->gt($plan->earliest_on));
        if ($index === false) {
            $index = $others->count();
        }
        $queue = $others->all();
        array_splice($queue, $index, 0, [$plan]);
        foreach ($queue as $i => $queued) {
            if ($queued->sequence !== $i + 1) {
                $this->planner->query(Plan::class, $company)->whereKey($queued->getKey())->update(['sequence' => $i + 1]);
            }
        }
    }

    /** Numbers the line's queue 1, 2, … again (a plan left it). */
    private function renumber(Organization $company, string $lineId): void
    {
        $this->planner->query(Plan::class, $company)->where('line_id', $lineId)->whereIn('status', Plan::ACTIVE)->orderBy('sequence')->get()
            ->values()->each(function (Plan $plan, int $i) use ($company) {
                if ($plan->sequence !== $i + 1) {
                    $this->planner->query(Plan::class, $company)->whereKey($plan->getKey())->update(['sequence' => $i + 1]);
                }
            });
    }

    /** @return array<string, mixed> */
    private function values(Plan $plan): array
    {
        return [
            'number' => $plan->number, 'status' => $plan->status, 'line_id' => $plan->line_id, 'order_id' => $plan->order_id,
            'quantity' => $plan->quantity, 'smv_milli' => $plan->smv_milli, 'curve_steps' => $plan->curve_steps,
            'earliest_on' => $plan->earliest_on?->toDateString(), 'sequence' => $plan->sequence,
            'start_on' => $plan->start_on?->toDateString(), 'end_on' => $plan->end_on?->toDateString(),
        ];
    }
}
