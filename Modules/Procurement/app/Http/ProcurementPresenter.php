<?php

namespace Modules\Procurement\Http;

use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Modules\Procurement\Models\Order;
use Modules\Procurement\Models\OrderLine;
use Modules\Procurement\Models\Quote;
use Modules\Procurement\Models\Receipt;
use Modules\Procurement\Models\ReceiptLine;
use Modules\Procurement\Models\Requisition;
use Modules\Procurement\Models\RequisitionLine;
use Modules\Procurement\Models\Rfq;
use Modules\Procurement\Models\RfqLine;
use Modules\Procurement\Projects\ProjectLinks;
use Modules\Procurement\Services\Lookups;
use Modules\Procurement\Services\Procurements;

/**
 * API shapes of procurement. Quantities are integer thousandths
 * (quantity_milli); money integer minor units of the company's currency.
 * Item and supplier names come from Inventory and Accounting (by id).
 */
class ProcurementPresenter
{
    public function __construct(private Lookups $lookups) {}

    /**
     * @param  Collection<int, RequisitionLine>|null  $lines
     * @param  array<string, bool>  $can
     * @return array<string, mixed>
     */
    public function requisition(Organization $company, Requisition $requisition, ?Collection $lines = null, array $can = []): array
    {
        $shape = [
            'id' => $requisition->getKey(), 'number' => $requisition->number, 'status' => $requisition->status, 'unit_id' => $requisition->unit_id,
            'needed_by' => $requisition->needed_by?->toDateString(), 'purpose' => $requisition->purpose,
            'source' => $requisition->source_module === null ? null : ['module' => $requisition->source_module, 'type' => $requisition->source_type, 'id' => $requisition->source_id],
            'requested_by' => $requisition->requested_by, 'approved_by' => $requisition->approved_by, 'approved_at' => $requisition->approved_at?->toIso8601String(),
            'reject_reason' => $requisition->reject_reason, 'version' => $requisition->version, 'created_at' => $requisition->created_at?->toIso8601String(),
        ];
        if ($lines !== null) {
            $items = $this->lookups->items($company, $lines->pluck('item_id')->all());
            $shape['lines'] = $lines->map(fn (RequisitionLine $line) => [
                'id' => $line->getKey(), 'line_no' => $line->line_no, ...$this->item($items, $line->item_id),
                'quantity_milli' => $line->quantity_milli, 'ordered_milli' => $line->ordered_milli, 'open_milli' => max(0, $line->quantity_milli - $line->ordered_milli),
                'est_unit_cost_minor' => $line->est_unit_cost_minor, 'note' => $line->note,
            ])->values()->all();
            $shape['can'] = $can;
        }

        return $shape;
    }

    /**
     * @param  Collection<int, RfqLine>|null  $lines
     * @param  Collection<int, Quote>|null  $quotes
     * @param  array<string, bool>  $can
     * @return array<string, mixed>
     */
    public function rfq(Organization $company, Rfq $rfq, ?Collection $lines = null, ?Collection $quotes = null, array $can = []): array
    {
        $shape = [
            'id' => $rfq->getKey(), 'number' => $rfq->number, 'status' => $rfq->status, 'unit_id' => $rfq->unit_id, 'requisition_id' => $rfq->requisition_id,
            'due_date' => $rfq->due_date?->toDateString(), 'note' => $rfq->note, 'version' => $rfq->version, 'created_at' => $rfq->created_at?->toIso8601String(),
        ];
        if ($lines !== null) {
            $items = $this->lookups->items($company, $lines->pluck('item_id')->all());
            $vendors = $this->lookups->vendors($company, $quotes?->pluck('party_id')->all() ?? []);
            $shape['lines'] = $lines->map(fn (RfqLine $line) => [
                'id' => $line->getKey(), 'line_no' => $line->line_no, ...$this->item($items, $line->item_id),
                'requisition_line_id' => $line->requisition_line_id, 'quantity_milli' => $line->quantity_milli,
            ])->values()->all();
            $shape['quotes'] = ($quotes ?? collect())->map(fn (Quote $quote) => [
                'id' => $quote->getKey(), 'party_id' => $quote->party_id, 'supplier' => $vendors[$quote->party_id]['name'] ?? null, 'reference' => $quote->reference,
                'valid_until' => $quote->valid_until?->toDateString(), 'lead_days' => $quote->lead_days, 'total_minor' => $quote->total_minor, 'chosen' => $quote->chosen,
            ])->values()->all();
            $shape['can'] = $can;
        }

        return $shape;
    }

    /**
     * @param  Collection<int, OrderLine>|null  $lines
     * @param  list<array<string, mixed>>|null  $receipts
     * @param  array<string, bool>  $can
     * @return array<string, mixed>
     */
    public function order(Organization $company, Order $order, ?Collection $lines = null, ?array $receipts = null, array $can = [], ?string $supplier = null): array
    {
        $shape = [
            'id' => $order->getKey(), 'number' => $order->number, 'status' => $order->status, 'unit_id' => $order->unit_id,
            'party_id' => $order->party_id, 'supplier' => $supplier, 'warehouse_id' => $order->warehouse_id, 'currency_code' => $order->currency_code,
            'order_date' => $order->order_date->toDateString(), 'expected_date' => $order->expected_date?->toDateString(), 'terms' => $order->terms,
            'total_minor' => $order->total_minor, 'quote_id' => $order->quote_id, 'created_by' => $order->created_by, 'submitted_by' => $order->submitted_by,
            'approved_by' => $order->approved_by, 'approved_at' => $order->approved_at?->toIso8601String(), 'sent_at' => $order->sent_at?->toIso8601String(),
            'reject_reason' => $order->reject_reason, 'version' => $order->version, 'created_at' => $order->created_at?->toIso8601String(),
            'project_id' => $order->project_id,
        ];
        if ($lines !== null) {
            $items = $this->lookups->items($company, $lines->pluck('item_id')->all());
            $shape['lines'] = $lines->map(fn (OrderLine $line) => [
                'id' => $line->getKey(), 'line_no' => $line->line_no, ...$this->item($items, $line->item_id), 'requisition_line_id' => $line->requisition_line_id,
                'quantity_milli' => $line->quantity_milli, 'unit_price_minor' => $line->unit_price_minor,
                'value_minor' => Procurements::value($line->quantity_milli, $line->unit_price_minor),
                'received_milli' => $line->received_milli, 'rejected_milli' => $line->rejected_milli, 'open_milli' => max(0, $line->quantity_milli - $line->received_milli),
                'note' => $line->note,
            ])->values()->all();
            $shape['receipts'] = $receipts ?? [];
            $shape['can'] = $can;
            $shape['project'] = $order->project_id === null ? null : (app(ProjectLinks::class)->named($company, [$order->project_id])[$order->project_id] ?? null);
        }

        return $shape;
    }

    /**
     * @param  Collection<int, ReceiptLine>  $lines
     * @param  array<string, bool>  $can
     * @return array<string, mixed>
     */
    public function receipt(Receipt $receipt, Collection $lines, array $can = []): array
    {
        return [
            'id' => $receipt->getKey(), 'order_id' => $receipt->order_id, 'grn_number' => $receipt->grn_number, 'inventory_document_id' => $receipt->inventory_document_id,
            'received_on' => $receipt->received_on->toDateString(), 'delivery_note' => $receipt->delivery_note, 'value_minor' => $receipt->value_minor,
            'bill_id' => $receipt->bill_id, 'billed_at' => $receipt->billed_at?->toIso8601String(), 'received_by' => $receipt->received_by,
            'version' => $receipt->version,
            'lines' => $lines->map(fn (ReceiptLine $line) => [
                'order_line_id' => $line->order_line_id, 'quantity_milli' => $line->quantity_milli, 'rejected_milli' => $line->rejected_milli,
                'batch_number' => $line->batch_number, 'expires_on' => $line->expires_on?->toDateString(),
            ])->values()->all(),
            'can' => $can,
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $items
     * @return array{item_id: string, sku: string|null, item: string|null, unit_id: string|null}
     */
    private function item(array $items, string $id): array
    {
        return ['item_id' => $id, 'sku' => $items[$id]['sku'] ?? null, 'item' => $items[$id]['name'] ?? null, 'unit_id' => $items[$id]['unit_id'] ?? null];
    }
}
