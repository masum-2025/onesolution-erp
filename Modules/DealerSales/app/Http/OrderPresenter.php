<?php

namespace Modules\DealerSales\Http;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Modules\Accounting\Services\Customers;
use Modules\DealerNetwork\Services\DealerDirectory;
use Modules\DealerSales\Models\Delivery;
use Modules\DealerSales\Models\DeliveryLine;
use Modules\DealerSales\Models\Order;
use Modules\DealerSales\Models\OrderLine;
use Modules\DealerSales\Models\ReturnLine;
use Modules\DealerSales\Models\SalesReturn;
use Modules\DealerSales\Services\Credit;
use Modules\DealerSales\Services\Deliveries;
use Modules\DealerSales\Services\Orders;
use Modules\DealerSales\Services\Returns;
use Modules\DealerSales\Services\SalesBooks;
use Modules\Inventory\Services\Stock;

/**
 * Orders, deliveries and returns as the screens and the dealer portal see
 * them: dealer, warehouse and item names, the invoice and credit note state
 * from Accounting, and what the viewer may do. The portal ($staff false)
 * gets no staff names and no actions.
 */
class OrderPresenter
{
    public function __construct(
        private SalesBooks $books,
        private Orders $orders,
        private Deliveries $deliveries,
        private Returns $returns,
        private Credit $credit,
        private DealerDirectory $directory,
        private Stock $stock,
        private Customers $customers,
        private DealerSalesPresenter $presenter,
    ) {}

    /**
     * Names for a page of orders or returns.
     *
     * @param  Collection<int, Order|SalesReturn>  $records
     * @return array{dealers: array<string, array<string, string>>, warehouses: array<string, string>, users: array<string, string>}
     */
    public function lookups(Organization $company, Collection $records, bool $staff = true): array
    {
        $users = $staff ? $records->flatMap(fn ($record) => [$record->created_by ?? $record->requested_by, $record->submitted_by ?? null, $record->approved_by ?? $record->decided_by])->filter()->unique()->values()->all() : [];

        return [
            'dealers' => $this->directory->names($company, $records->pluck('dealer_id')->unique()->values()->all()),
            'warehouses' => collect($this->stock->warehouses($company))->mapWithKeys(fn (array $warehouse) => [$warehouse['id'] => $warehouse['name']])->all(),
            'users' => $this->presenter->userNames($users),
        ];
    }

    /** @return array<string, mixed> */
    public function order(Order $order, array $lookups, ?User $viewer = null): array
    {
        $staff = $viewer !== null;
        $user = fn (?string $id) => $staff && $id !== null ? ($lookups['users'][$id] ?? null) : null;

        return [
            'id' => $order->getKey(), 'number' => $order->number, 'dealer_id' => $order->dealer_id,
            'dealer_number' => $lookups['dealers'][$order->dealer_id]['number'] ?? null, 'dealer_name' => $lookups['dealers'][$order->dealer_id]['name'] ?? null,
            'warehouse_id' => $order->warehouse_id, 'warehouse_name' => $lookups['warehouses'][$order->warehouse_id] ?? null,
            'currency' => $order->currency, 'order_on' => $order->order_on->toDateString(), 'status' => $order->status, 'total_minor' => $order->total_minor,
            // The dealer sees what it was given; budget notes and schemes left out are for staff.
            'schemes' => $staff ? ($order->schemes ?? ['applied' => [], 'skipped' => []]) : [
                'applied' => array_map(fn (array $row) => array_intersect_key($row, array_flip(['scheme_id', 'number', 'name', 'kind', 'cost_minor'])), $order->schemes['applied'] ?? []),
                'skipped' => [],
            ],
            'credit_result' => $order->credit_result, 'credit_short_minor' => $order->credit_short_minor, 'note' => $order->note, 'status_reason' => $order->status_reason,
            'created_by' => $user($order->created_by), 'submitted_by' => $user($order->submitted_by), 'submitted_at' => $order->submitted_at?->toIso8601String(),
            'approved_by' => $user($order->approved_by), 'approved_at' => $order->approved_at?->toIso8601String(), 'version' => $order->version,
            ...($staff ? ['can' => $this->orderCan($order, $viewer)] : []),
        ];
    }

    /**
     * The order with its lines, deliveries (with their invoice), returns and, while it can still be sent, the credit check it would meet.
     *
     * @param  array<string, mixed>  $dealer
     * @return array<string, mixed>
     */
    public function fullOrder(Organization $company, Order $order, array $dealer, ?User $viewer = null): array
    {
        $staff = $viewer !== null;
        $lines = $this->orders->lines($company, $order);
        $deliveries = $this->deliveries->ofOrder($company, $order);
        $returns = $deliveries->isEmpty() ? collect() : $this->returns->list($company, [(string) $order->unit_id], null, [])->whereIn('delivery_id', $deliveries->map(fn (Delivery $delivery) => (string) $delivery->getKey())->all())->get();
        $items = $this->items($company, $lines->pluck('item_id')->all());
        $lookups = $this->lookups($company, collect([$order, ...$returns->all()]), $staff);
        $preview = $staff && in_array($order->status, ['draft', 'rejected'], true)
            ? array_intersect_key($this->credit->check($company, $dealer, $order->total_minor + $this->orders->committed($company, $dealer['id'], (string) $order->getKey())),
                array_flip(['currency', 'limit_minor', 'owed_minor', 'available_minor', 'on_hold', 'hold_reason', 'check_mode', 'amount_minor', 'short_minor', 'result', 'because']))
            : null;

        return [
            ...$this->order($order, $lookups, $viewer),
            'lines' => $lines->map(fn (OrderLine $line) => [
                'id' => $line->getKey(), 'item_id' => $line->item_id, 'sku' => $items[$line->item_id]['sku'] ?? null, 'item_name' => $items[$line->item_id]['name'] ?? null,
                'quantity_milli' => $line->quantity_milli, 'list_price_minor' => $line->list_price_minor, 'unit_price_minor' => $line->unit_price_minor,
                'scheme_discount_minor' => $line->scheme_discount_minor, 'is_free' => $line->is_free, 'schemes' => $line->schemes ?? [],
                'amount_minor' => $line->amount_minor, 'delivered_milli' => $line->delivered_milli, 'remaining_milli' => $line->remainingMilli(),
            ])->values()->all(),
            'deliveries' => $this->deliveryRows($company, $deliveries, $staff),
            'returns' => $returns->map(fn (SalesReturn $return) => $this->salesReturn($return, $lookups, $viewer))->values()->all(),
            'credit' => $preview,
        ];
    }

    /**
     * @param  Collection<int, Delivery>  $deliveries
     * @return list<array<string, mixed>>
     */
    public function deliveryRows(Organization $company, Collection $deliveries, bool $staff = true): array
    {
        $lines = $this->deliveries->lines($company, $deliveries->map(fn (Delivery $delivery) => (string) $delivery->getKey())->values()->all())->groupBy('delivery_id');
        $items = $this->items($company, $lines->flatten()->pluck('item_id')->unique()->values()->all());
        $invoices = $this->customers->invoices($company, $deliveries->pluck('invoice_id')->filter()->values()->all());
        $users = $staff ? $this->presenter->userNames($deliveries->pluck('delivered_by')->unique()->values()->all()) : [];

        return $deliveries->map(fn (Delivery $delivery) => [
            'id' => $delivery->getKey(), 'number' => $delivery->number, 'order_id' => $delivery->order_id, 'delivered_on' => $delivery->delivered_on->toDateString(),
            'currency' => $delivery->currency, 'value_minor' => $delivery->value_minor, 'note' => $delivery->note,
            'invoice' => $delivery->invoice_id === null ? null : array_intersect_key($invoices[$delivery->invoice_id] ?? ['id' => $delivery->invoice_id], array_flip(['id', 'number', 'status', 'total_minor', 'balance_minor', 'due_date'])),
            ...($staff ? ['cost_minor' => $delivery->cost_minor, 'delivered_by' => $users[$delivery->delivered_by] ?? null] : []),
            'lines' => ($lines[$delivery->getKey()] ?? collect())->map(fn (DeliveryLine $line) => [
                'id' => $line->getKey(), 'item_id' => $line->item_id, 'sku' => $items[$line->item_id]['sku'] ?? null, 'item_name' => $items[$line->item_id]['name'] ?? null,
                'quantity_milli' => $line->quantity_milli, 'unit_price_minor' => $line->unit_price_minor, 'amount_minor' => $line->amount_minor,
            ])->values()->all(),
        ])->values()->all();
    }

    /** @return array<string, mixed> */
    public function salesReturn(SalesReturn $return, array $lookups, ?User $viewer = null): array
    {
        $staff = $viewer !== null;

        return [
            'id' => $return->getKey(), 'number' => $return->number, 'kind' => $return->kind, 'status' => $return->status, 'delivery_id' => $return->delivery_id,
            'dealer_id' => $return->dealer_id, 'dealer_name' => $lookups['dealers'][$return->dealer_id]['name'] ?? null,
            'reason' => $return->reason, 'currency' => $return->currency, 'value_minor' => $return->value_minor, 'credit_note_id' => $return->credit_note_id,
            'decision_note' => $return->decision_note, 'decided_at' => $return->decided_at?->toIso8601String(), 'created_at' => $return->created_at?->toIso8601String(),
            'version' => $return->version,
            ...($staff ? [
                'cost_minor' => $return->cost_minor, 'requested_by' => $lookups['users'][$return->requested_by] ?? null,
                'decided_by' => $return->decided_by === null ? null : ($lookups['users'][$return->decided_by] ?? null),
                'can' => $this->returnCan($return, $viewer),
            ] : []),
        ];
    }

    /** @return array<string, mixed> */
    public function fullReturn(Organization $company, SalesReturn $return, User $viewer): array
    {
        $lines = $this->returns->lines($company, [(string) $return->getKey()]);
        $items = $this->items($company, $lines->pluck('item_id')->all());

        return [
            ...$this->salesReturn($return, $this->lookups($company, collect([$return])), $viewer),
            'lines' => $lines->map(fn (ReturnLine $line) => [
                'id' => $line->getKey(), 'delivery_line_id' => $line->delivery_line_id, 'item_id' => $line->item_id, 'sku' => $items[$line->item_id]['sku'] ?? null,
                'item_name' => $items[$line->item_id]['name'] ?? null, 'quantity_milli' => $line->quantity_milli, 'unit_price_minor' => $line->unit_price_minor, 'amount_minor' => $line->amount_minor,
            ])->values()->all(),
        ];
    }

    /** @return Collection<string, array<string, mixed>> */
    public function items(Organization $company, array $ids): Collection
    {
        $ids = array_values(array_unique($ids));

        return $ids === [] ? collect() : collect($this->stock->items($company, $ids, null, count($ids)))->keyBy('id');
    }

    /** @return array<string, bool> */
    private function orderCan(Order $order, User $viewer): array
    {
        $unit = $this->books->unit($order->unit_id);
        $edit = Gate::forUser($viewer)->allows('dealer_sales.edit', $unit);
        $approve = Gate::forUser($viewer)->allows('dealer_sales.approve', $unit);
        $open = in_array($order->status, ['draft', 'rejected'], true);

        return [
            'edit' => $edit && $open,
            'submit' => $edit && $open,
            'approve' => $approve && $order->status === 'pending_approval' && $order->submitted_by !== $viewer->getKey(),
            'reject' => $approve && $order->status === 'pending_approval',
            'cancel' => $edit && in_array($order->status, ['draft', 'rejected', 'pending_approval', 'confirmed'], true),
            'deliver' => Gate::forUser($viewer)->allows('dealer_sales.deliver', $unit) && in_array($order->status, ['confirmed', 'partly_delivered'], true),
            'return' => $edit && in_array($order->status, ['partly_delivered', 'delivered'], true),
        ];
    }

    /** @return array<string, bool> */
    private function returnCan(SalesReturn $return, User $viewer): array
    {
        $approve = $return->status === 'pending' && Gate::forUser($viewer)->allows('dealer_sales.approve', $this->books->unit($return->unit_id));

        return ['approve' => $approve && $return->requested_by !== $viewer->getKey(), 'reject' => $approve];
    }
}
