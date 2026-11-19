<?php

namespace Modules\Procurement\Services;

use App\Platform\Tenancy\Models\Organization;
use Modules\Procurement\Models\Order;
use Modules\Procurement\Models\OrderLine;
use Modules\Procurement\Models\Requisition;
use Modules\Procurement\Models\RequisitionLine;

/**
 * What is waiting, for the units a person sees: approved requisition lines
 * still to order, orders still to receive, and of those the late ones
 * (expected before today at the company).
 */
class Pending
{
    public function __construct(private Procurements $procurements, private Lookups $lookups) {}

    /**
     * @param  list<string>  $unitIds
     * @return array{to_order: list<array<string, mixed>>, to_receive: list<array<string, mixed>>, late: list<string>}
     */
    public function for(Organization $company, array $unitIds): array
    {
        $requisitions = $this->procurements->query(Requisition::class, $company)->whereIn('unit_id', $unitIds)->where('status', 'approved')->get()->keyBy('id');
        $open = $this->procurements->query(RequisitionLine::class, $company)->whereIn('requisition_id', $requisitions->keys()->all())
            ->whereColumn('ordered_milli', '<', 'quantity_milli')->orderBy('line_no')->get();
        $orders = $this->procurements->query(Order::class, $company)->whereIn('unit_id', $unitIds)->whereIn('status', Order::RECEIVABLE)->orderBy('expected_date')->get();
        $lines = $this->procurements->query(OrderLine::class, $company)->whereIn('order_id', $orders->pluck('id')->all())->get()->groupBy('order_id');
        $items = $this->lookups->items($company, $open->pluck('item_id')->all());
        $vendors = $this->lookups->vendors($company, $orders->pluck('party_id')->all());
        $today = $this->procurements->today($company)->toDateString();

        $toReceive = $orders->map(fn (Order $order) => [
            'order_id' => $order->getKey(), 'number' => $order->number, 'status' => $order->status, 'party_id' => $order->party_id,
            'supplier' => $vendors[$order->party_id]['name'] ?? null, 'expected_date' => $order->expected_date?->toDateString(),
            'open_milli' => ($lines[$order->getKey()] ?? collect())->sum(fn (OrderLine $line) => max(0, $line->quantity_milli - $line->received_milli)),
            'late' => $order->expected_date !== null && $order->expected_date->toDateString() < $today,
        ])->values();

        return [
            'to_order' => $open->map(fn (RequisitionLine $line) => [
                'requisition_id' => $line->requisition_id, 'number' => $requisitions[$line->requisition_id]->number, 'requisition_line_id' => $line->getKey(),
                'item_id' => $line->item_id, 'item' => $items[$line->item_id]['name'] ?? null, 'open_milli' => $line->quantity_milli - $line->ordered_milli,
                'needed_by' => $requisitions[$line->requisition_id]->needed_by?->toDateString(),
            ])->values()->all(),
            'to_receive' => $toReceive->all(),
            'late' => $toReceive->where('late', true)->pluck('order_id')->values()->all(),
        ];
    }
}
