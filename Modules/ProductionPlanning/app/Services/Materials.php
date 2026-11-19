<?php

namespace Modules\ProductionPlanning\Services;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Modules\FactoryErp\Services\BuyerOrders;
use Modules\FactoryErp\Services\StyleCosting;
use Modules\Inventory\Services\Stock;
use Modules\Procurement\Services\Pending;
use Modules\Procurement\Services\PurchaseRequests;
use Modules\ProductionPlanning\Exceptions\PlanningException;
use Modules\ProductionPlanning\Models\Plan;

/**
 * Material shortages of planned orders (MRP), for the plans that run
 * between two days. Per order: what its whole bill of materials needs
 * (FactoryErp) less what was already issued to it. What the company has —
 * on hand in every warehouse (Inventory) plus still coming on purchase
 * orders and requisitions (Procurement, only when on) — goes to the orders
 * in the order they start; what is left uncovered is short. Needed by =
 * the order's first plan start less rule production_planning.material_lead_days.
 *
 * A requisition can be raised for one order's shortage (Procurement's
 * PurchaseRequests: once per order; asking again returns the same one).
 */
class Materials
{
    public function __construct(
        private Planner $planner,
        private BuyerOrders $orders,
        private StyleCosting $styles,
        private Stock $stock,
        private Pending $pending,
        private PurchaseRequests $requests,
        private AuditLogger $audit,
    ) {}

    public function procurementOn(Organization $company): bool
    {
        return $this->requests->available($company);
    }

    /**
     * @param  list<string>  $unitIds
     * @return array{procurement: bool, orders: list<array<string, mixed>>, items: list<array<string, mixed>>}
     */
    public function shortages(Organization $company, array $unitIds, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $plans = $this->planner->query(Plan::class, $company)->whereIn('unit_id', $unitIds)->whereIn('status', Plan::ACTIVE)
            ->whereNotNull('start_on')->where('start_on', '<=', $to->toDateString())->where('end_on', '>=', $from->toDateString())
            ->orderBy('start_on')->get();
        $procurement = $this->procurementOn($company);
        if ($plans->isEmpty()) {
            return ['procurement' => $procurement, 'orders' => [], 'items' => []];
        }
        $firstPlans = $plans->groupBy('order_id')->map(fn ($orderPlans) => $orderPlans->sortBy('start_on')->first())->sortBy(fn (Plan $plan) => $plan->start_on->toDateString());
        $orders = collect($this->orders->list($company, $this->planner->subtreeIds($company), null, $firstPlans->keys()->all()))->keyBy('id');

        $needs = [];
        foreach ($firstPlans as $orderId => $plan) {
            $issued = $this->styles->actuals($company, $orderId)['materials'] ?? [];
            foreach ($this->orders->needs($company, $orderId) as $itemId => $milli) {
                $needs[$orderId][$itemId] = ['need' => $milli, 'issued' => (int) ($issued[$itemId]['quantity'] ?? 0)];
            }
        }
        $itemIds = array_values(array_unique(array_merge([], ...array_map('array_keys', array_values($needs)))));
        $onHand = $this->stock->onHandAll($company, $itemIds);
        $incoming = $procurement ? $this->pending->incoming($company, $itemIds) : ['ordered' => [], 'requested' => []];
        $items = collect($this->stock->items($company, $itemIds, null, max(1, count($itemIds))))->keyBy('id');
        $pool = [];
        foreach ($itemIds as $itemId) {
            $pool[$itemId] = ($onHand[$itemId] ?? 0) + ($incoming['ordered'][$itemId] ?? 0) + ($incoming['requested'][$itemId] ?? 0);
        }
        $raised = $procurement ? $this->requests->raisedFor($company, 'production_planning', 'order', $firstPlans->keys()->all()) : [];
        $today = $this->planner->today($company);

        $rows = [];
        $totals = [];
        foreach ($firstPlans as $orderId => $plan) {
            $lines = [];
            foreach ($needs[$orderId] ?? [] as $itemId => $row) {
                $remaining = max(0, $row['need'] - $row['issued']);
                $covered = min($remaining, $pool[$itemId]);
                $pool[$itemId] -= $covered;
                $short = $remaining - $covered;
                $lines[] = [
                    'item_id' => $itemId, 'item_sku' => $items[$itemId]['sku'] ?? null, 'item_name' => $items[$itemId]['name'] ?? null,
                    'need_milli' => $row['need'], 'issued_milli' => $row['issued'], 'remaining_milli' => $remaining,
                    'covered_milli' => $covered, 'short_milli' => $short,
                ];
                $totals[$itemId] = ($totals[$itemId] ?? 0) + $short;
            }
            $lead = (int) $this->planner->rule('material_lead_days', $this->planner->unit($plan->unit_id));
            $neededBy = $plan->start_on->subDays($lead);
            $order = $orders[$orderId] ?? [];
            $rows[] = [
                'order_id' => $orderId, 'order_number' => $order['number'] ?? null, 'unit_id' => $order['unit_id'] ?? null,
                'style_code' => $order['style_code'] ?? null, 'ship_on' => $order['ship_on'] ?? null,
                'first_start' => $plan->start_on->toDateString(), 'needed_by' => $neededBy->toDateString(),
                'overdue' => $neededBy->lt($today) && collect($lines)->sum('short_milli') > 0,
                'short' => collect($lines)->sum('short_milli') > 0, 'lines' => $lines, 'requisition' => $raised[$orderId] ?? null,
            ];
        }

        return [
            'procurement' => $procurement,
            'orders' => $rows,
            'items' => collect($totals)->filter()->map(fn (int $short, string $itemId) => [
                'item_id' => $itemId, 'item_sku' => $items[$itemId]['sku'] ?? null, 'item_name' => $items[$itemId]['name'] ?? null,
                'on_hand_milli' => (int) ($onHand[$itemId] ?? 0), 'ordered_milli' => (int) ($incoming['ordered'][$itemId] ?? 0),
                'requested_milli' => (int) ($incoming['requested'][$itemId] ?? 0), 'short_milli' => $short,
            ])->values()->all(),
        ];
    }

    /**
     * A requisition for what one planned order is short of (submitted at once).
     *
     * @param  list<string>  $unitIds
     * @return array{id: string, number: string|null, status: string}
     */
    public function raise(Organization $company, array $unitIds, string $orderId, User $actor): array
    {
        if (! $this->procurementOn($company)) {
            throw PlanningException::procurementOff();
        }
        $today = $this->planner->today($company);
        $horizon = (int) $this->planner->rule('horizon_days', $company);
        $row = collect($this->shortages($company, $unitIds, $today, $today->addDays($horizon))['orders'])->firstWhere('order_id', $orderId)
            ?? throw PlanningException::notFound('order');
        if ($row['requisition'] !== null) {
            return $row['requisition'];
        }
        $lines = collect($row['lines'])->where('short_milli', '>', 0)
            ->map(fn (array $line) => ['item_id' => $line['item_id'], 'quantity_milli' => $line['short_milli']])->values()->all();
        if ($lines === []) {
            throw PlanningException::nothingShort();
        }
        $unit = $row['unit_id'] !== null && in_array($row['unit_id'], $this->planner->subtreeIds($company), true) ? $this->planner->unit($row['unit_id']) : $company;
        $id = $this->requests->raise($company, ['module' => 'production_planning', 'type' => 'order', 'id' => $orderId], $lines, $actor,
            $unit, max($row['needed_by'], $today->toDateString()), __('production_planning::production_planning.requisition_purpose', ['number' => $row['order_number']]));
        $raised = $this->requests->raisedFor($company, 'production_planning', 'order', [$orderId])[$orderId] ?? ['id' => $id, 'number' => null, 'status' => 'submitted'];
        $this->audit->record('production_planning.requisition_raised', $company, new: ['order_id' => $orderId, 'requisition_id' => $id, 'lines' => $lines],
            actor: $actor, organizationId: $company->getKey());

        return $raised;
    }
}
