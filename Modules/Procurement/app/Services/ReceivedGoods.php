<?php

namespace Modules\Procurement\Services;

use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Illuminate\Support\Collection;
use Modules\Procurement\Models\Order;
use Modules\Procurement\Models\OrderLine;
use Modules\Procurement\Models\Receipt;
use Modules\Procurement\Models\ReceiptLine;

/**
 * Procurement's public service for modules that look at goods after they
 * came in (the factory's incoming inspection): goods receipts (GRNs) with
 * their purchase order, supplier and lines. Read only; the caller keeps the
 * receipt id and never touches procurement's tables.
 *
 *     $grns = app(ReceivedGoods::class)->recent($company, $unitIds, since: '2026-10-01', itemId: $fabric);
 *     $grn = app(ReceivedGoods::class)->find($company, $receiptId);
 */
class ReceivedGoods
{
    public function __construct(
        private Procurements $procurements,
        private ModuleResolver $modules,
    ) {}

    /** Whether the company buys through procurement now (the module on). */
    public function available(Organization $company): bool
    {
        return $this->modules->isEnabled('procurement', $company);
    }

    /**
     * Receipts on or after a day at the units (newest first), optionally only
     * those with an item, or whose GRN or PO number has the text.
     *
     * @param  list<string>  $unitIds
     * @return list<array<string, mixed>>
     */
    public function recent(Organization $company, array $unitIds, ?string $since = null, ?string $itemId = null, ?string $search = null, int $limit = 50): array
    {
        if (! $this->available($company)) {
            return [];
        }
        $orders = $this->procurements->query(Order::class, $company)->whereIn('unit_id', $unitIds)
            ->when($search !== null && trim($search) !== '', fn ($query) => $query->where(fn ($inner) => $inner->where('number', 'like', '%'.trim($search).'%')
                ->orWhereIn('id', $this->procurements->query(Receipt::class, $company)->where('grn_number', 'like', '%'.trim($search).'%')->select('order_id'))))
            ->get()->keyBy('id');
        $receipts = $this->procurements->query(Receipt::class, $company)->whereIn('order_id', $orders->keys())
            ->when($since !== null, fn ($query) => $query->where('received_on', '>=', $since))
            ->orderByDesc('received_on')->orderByDesc('id')->limit($limit * 2)->get();

        $shown = $this->shape($company, $receipts, $orders);
        if ($itemId !== null) {
            $shown = array_values(array_filter($shown, fn (array $receipt) => in_array($itemId, array_column($receipt['lines'], 'item_id'), true)));
        }

        return array_slice($shown, 0, $limit);
    }

    /**
     * One receipt of the company, or null.
     *
     * @return array<string, mixed>|null
     */
    public function find(Organization $company, string $receiptId): ?array
    {
        if (! $this->available($company)) {
            return null;
        }
        $receipt = $this->procurements->query(Receipt::class, $company)->whereKey($receiptId)->first();
        if ($receipt === null) {
            return null;
        }
        $orders = $this->procurements->query(Order::class, $company)->whereKey($receipt->order_id)->get()->keyBy('id');

        return $this->shape($company, collect([$receipt]), $orders)[0] ?? null;
    }

    /**
     * @param  Collection<int, Receipt>  $receipts
     * @param  Collection<string, Order>  $orders
     * @return list<array<string, mixed>>
     */
    private function shape(Organization $company, Collection $receipts, Collection $orders): array
    {
        $lines = $this->procurements->query(ReceiptLine::class, $company)->whereIn('receipt_id', $receipts->map(fn (Receipt $receipt) => $receipt->getKey())->values()->all())->get()->groupBy('receipt_id');
        $orderLines = $this->procurements->query(OrderLine::class, $company)->whereKey($lines->flatten()->pluck('order_line_id')->unique()->values())->get()->keyBy('id');

        return $receipts->filter(fn (Receipt $receipt) => $orders->has($receipt->order_id))->map(function (Receipt $receipt) use ($orders, $lines, $orderLines) {
            $order = $orders[$receipt->order_id];

            return [
                'id' => $receipt->getKey(), 'grn_number' => $receipt->grn_number, 'received_on' => $receipt->received_on?->format('Y-m-d'),
                'order_id' => $order->getKey(), 'order_number' => $order->number, 'unit_id' => $order->unit_id, 'party_id' => $order->party_id,
                'lines' => ($lines[$receipt->getKey()] ?? collect())->map(fn (ReceiptLine $line) => [
                    'item_id' => $orderLines[$line->order_line_id]?->item_id, 'quantity_milli' => (int) $line->quantity_milli,
                    'rejected_milli' => (int) $line->rejected_milli, 'batch_number' => $line->batch_number,
                ])->filter(fn (array $line) => $line['item_id'] !== null)->values()->all(),
            ];
        })->values()->all();
    }
}
