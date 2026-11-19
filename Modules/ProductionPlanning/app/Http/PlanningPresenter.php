<?php

namespace Modules\ProductionPlanning\Http;

use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Modules\FactoryErp\Services\BuyerOrders;
use Modules\FactoryErp\Services\PlanningFeed;
use Modules\ProductionPlanning\Models\CalendarDay;
use Modules\ProductionPlanning\Models\Capacity;
use Modules\ProductionPlanning\Models\LearningCurve;
use Modules\ProductionPlanning\Models\Plan;
use Modules\ProductionPlanning\Models\PlanDay;
use Modules\ProductionPlanning\Services\Planner;
use Modules\ProductionPlanning\Services\Plans;

/**
 * How production planning records look in the API: plans with their order,
 * line, ship state and what the person may do; curves; capacity rows and
 * calendar days.
 */
class PlanningPresenter
{
    public function __construct(private Planner $planner, private BuyerOrders $orders, private PlanningFeed $feed) {}

    /**
     * @param  Collection<int, Plan>  $plans
     * @param  Collection<string, Collection<int, PlanDay>>|null  $days  Plan days to include, by plan.
     * @return list<array<string, mixed>>
     */
    public function plans(Organization $company, Collection $plans, ?Collection $days = null): array
    {
        if ($plans->isEmpty()) {
            return [];
        }
        $orders = collect($this->orders->list($company, $this->planner->subtreeIds($company), null, $plans->pluck('order_id')->unique()->values()->all()))->keyBy('id');
        $lines = collect($this->feed->lines($company, $this->planner->subtreeIds($company), $plans->pluck('line_id')->unique()->values()->all()))->keyBy('id');
        $curves = $this->planner->query(LearningCurve::class, $company)->whereKey($plans->pluck('curve_id')->filter()->unique()->values()->all())->get()->keyBy('id');
        $buffers = [];
        $mayPlan = [];

        return $plans->map(function (Plan $plan) use ($orders, $lines, $curves, $days, &$buffers, &$mayPlan) {
            $buffers[$plan->unit_id] ??= (int) $this->planner->rule('ship_buffer_days', $this->planner->unit($plan->unit_id));
            $mayPlan[$plan->unit_id] ??= Gate::allows('production_planning.plan', $this->planner->unit($plan->unit_id));
            $order = $orders[$plan->order_id] ?? null;
            $line = $lines[$plan->line_id] ?? null;
            $may = $mayPlan[$plan->unit_id];

            return [
                'id' => $plan->getKey(), 'number' => $plan->number, 'unit_id' => $plan->unit_id, 'status' => $plan->status,
                'line_id' => $plan->line_id, 'line_code' => $line['code'] ?? null, 'line_name' => $line['name'] ?? null,
                'order_id' => $plan->order_id, 'order_number' => $order['number'] ?? null, 'po_number' => $order['po_number'] ?? null,
                'buyer_id' => $order['buyer_id'] ?? null, 'style_id' => $plan->style_id, 'style_code' => $order['style_code'] ?? null,
                'style_name' => $order['style_name'] ?? null, 'order_pieces' => $order['pieces'] ?? null, 'ship_on' => $order['ship_on'] ?? null,
                'ship_state' => Plans::shipState($plan->end_on, $order['ship_on'] ?? null, $buffers[$plan->unit_id]),
                'quantity' => $plan->quantity, 'smv_milli' => $plan->smv_milli, 'curve_id' => $plan->curve_id,
                'curve_name' => isset($curves[$plan->curve_id]) ? $curves[$plan->curve_id]->textIn('name') : null, 'curve_steps' => $plan->curve_steps,
                'earliest_on' => $plan->earliest_on->toDateString(), 'sequence' => $plan->sequence,
                'start_on' => $plan->start_on?->toDateString(), 'end_on' => $plan->end_on?->toDateString(),
                'note' => $plan->note, 'cancel_reason' => $plan->cancel_reason, 'firmed_at' => $plan->firmed_at?->toIso8601String(),
                'version' => $plan->version,
                ...($days === null ? [] : ['days' => ($days[$plan->getKey()] ?? collect())->map(fn (PlanDay $day) => [
                    'day' => $day->day->toDateString(), 'capacity_milli' => $day->capacity_milli, 'target' => $day->target,
                ])->values()->all()]),
                'can' => [
                    'edit' => $may && $plan->status === 'draft',
                    'firm' => $may && $plan->status === 'draft',
                    'unfirm' => $may && $plan->status === 'firm',
                    'done' => $may && $plan->status === 'firm',
                    'cancel' => $may && in_array($plan->status, Plan::ACTIVE, true),
                    'split' => $may && $plan->status === 'draft' && $plan->quantity > 1,
                ],
            ];
        })->values()->all();
    }

    /** @return array<string, mixed> */
    public function curve(LearningCurve $curve): array
    {
        return [
            'id' => $curve->getKey(), 'code' => $curve->code, 'name' => $curve->textIn('name'), 'names' => $curve->texts('name'),
            'steps' => $curve->steps, 'sort_order' => $curve->sort_order, 'is_active' => $curve->is_active, 'version' => $curve->version,
        ];
    }

    /** @return array<string, mixed> */
    public function capacity(Capacity $row): array
    {
        return [
            'id' => $row->getKey(), 'unit_id' => $row->unit_id, 'line_id' => $row->line_id, 'effective_from' => $row->effective_from->toDateString(),
            'operators' => $row->operators, 'minutes_per_day' => $row->minutes_per_day, 'efficiency_bp' => $row->efficiency_bp,
            'note' => $row->note, 'version' => $row->version,
        ];
    }

    /** @return array<string, mixed> */
    public function day(CalendarDay $day): array
    {
        return [
            'id' => $day->getKey(), 'unit_id' => $day->unit_id, 'line_id' => $day->line_id, 'day' => $day->day->toDateString(),
            'kind' => $day->kind, 'minutes' => $day->minutes, 'note' => $day->note, 'version' => $day->version,
        ];
    }
}
