<?php

namespace Modules\ProductionPlanning\Services;

use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Modules\FactoryErp\Services\BuyerOrders;
use Modules\FactoryErp\Services\PlanningFeed;
use Modules\ProductionPlanning\Models\Plan;
use Modules\ProductionPlanning\Models\PlanDay;

/**
 * What the planner looks at: the plan board (each active line's capacity and
 * load per day, and the plans on those days), orders still to plan, plans
 * that end after (or close to) their ship date, and a plan's daily target
 * against what the line really made (FactoryErp output).
 */
class Board
{
    public function __construct(
        private Planner $planner,
        private Capacities $capacities,
        private Plans $plans,
        private PlanningFeed $feed,
        private BuyerOrders $orders,
    ) {}

    /**
     * @param  list<string>  $unitIds
     * @return array{lines: list<array<string, mixed>>, plans: Collection<int, Plan>, days: Collection<string, Collection<int, PlanDay>>}
     */
    public function of(Organization $company, array $unitIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $lines = $this->feed->lines($company, $unitIds, null, true);
        $days = $this->planner->query(PlanDay::class, $company)->whereIn('line_id', array_column($lines, 'id'))
            ->whereBetween('day', [$from->toDateString(), $to->toDateString()])->orderBy('day')->get();
        $used = $days->groupBy(fn (PlanDay $day) => $day->line_id.'|'.$day->day->toDateString())->map(fn ($rows) => (int) $rows->sum('capacity_milli'));
        $plans = $this->planner->query(Plan::class, $company)->whereKey($days->pluck('plan_id')->unique()->values()->all())->orderBy('sequence')->get();

        return [
            'lines' => array_map(function (array $line) use ($company, $from, $to, $used) {
                $capacity = $this->capacities->forLine($company, $line);
                $row = [];
                for ($day = $from; $day->lte($to); $day = $day->addDay()) {
                    $cap = $capacity($day);
                    $taken = $used[$line['id'].'|'.$day->toDateString()] ?? 0;
                    $row[] = ['day' => $day->toDateString(), 'capacity_milli' => $cap, 'used_milli' => $taken, 'load_bp' => $cap > 0 ? intdiv($taken * 10000, $cap) : null];
                }

                return [...$line, 'days' => $row];
            }, $lines),
            'plans' => $plans,
            'days' => $days->groupBy('plan_id'),
        ];
    }

    /**
     * Confirmed or running orders with pieces not planned yet.
     *
     * @param  list<string>  $unitIds
     * @return list<array<string, mixed>>
     */
    public function unplanned(Organization $company, array $unitIds): array
    {
        $orders = $this->orders->list($company, $unitIds, Plans::OPEN_ORDERS);
        $planned = $this->plans->planned($company, array_column($orders, 'id'));

        return collect($orders)->map(fn (array $order) => [...$order, 'planned' => $planned[$order['id']] ?? 0, 'open' => $order['pieces'] - ($planned[$order['id']] ?? 0)])
            ->where('open', '>', 0)->sortBy(fn (array $order) => $order['ship_on'] ?? '9999-12-31')->values()->all();
    }

    /**
     * Draft and firm plans ending after their ship date (late) or within the
     * buffer days before it (tight; rule production_planning.ship_buffer_days).
     *
     * @param  list<string>  $unitIds
     * @return list<array{plan: Plan, state: string, ship_on: string|null}>
     */
    public function late(Organization $company, array $unitIds, bool $tightToo = true): array
    {
        $plans = $this->planner->query(Plan::class, $company)->whereIn('unit_id', $unitIds)->whereIn('status', Plan::ACTIVE)->whereNotNull('end_on')->get();
        if ($plans->isEmpty()) {
            return [];
        }
        $ships = collect($this->orders->list($company, $this->planner->subtreeIds($company), null, $plans->pluck('order_id')->unique()->values()->all()))->pluck('ship_on', 'id');
        $buffers = [];

        return $plans->map(function (Plan $plan) use ($ships, &$buffers) {
            $buffers[$plan->unit_id] ??= (int) $this->planner->rule('ship_buffer_days', $this->planner->unit($plan->unit_id));
            $ship = $ships[$plan->order_id] ?? null;

            return ['plan' => $plan, 'state' => Plans::shipState($plan->end_on, $ship, $buffers[$plan->unit_id]), 'ship_on' => $ship];
        })->filter(fn (array $row) => $row['state'] === 'late' || ($tightToo && $row['state'] === 'tight'))
            ->sortBy(fn (array $row) => $row['plan']->end_on->toDateString())->values()->all();
    }

    /**
     * A plan's days: target and what its line made for its order, with running totals.
     *
     * @return list<array{day: string, target: int, actual: int, target_total: int, actual_total: int}>
     */
    public function versusActual(Organization $company, Plan $plan): array
    {
        $days = $this->plans->days($company, [$plan->getKey()])[$plan->getKey()] ?? collect();
        if ($days->isEmpty()) {
            return [];
        }
        $from = $days->first()->day;
        $to = $days->last()->day;
        $made = collect($this->feed->produced($company, [$plan->line_id], [$plan->order_id], $from, $to))->pluck('good', 'day');
        $targetTotal = 0;
        $actualTotal = 0;

        return $days->map(function (PlanDay $day) use ($made, &$targetTotal, &$actualTotal) {
            $actual = (int) ($made[$day->day->toDateString()] ?? 0);
            $targetTotal += $day->target;
            $actualTotal += $actual;

            return ['day' => $day->day->toDateString(), 'target' => $day->target, 'actual' => $actual, 'target_total' => $targetTotal, 'actual_total' => $actualTotal];
        })->values()->all();
    }
}
