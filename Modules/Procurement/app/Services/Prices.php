<?php

namespace Modules\Procurement\Services;

use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Modules\Procurement\Models\Order;
use Modules\Procurement\Models\OrderLine;

/**
 * Procurement's public service for modules that price things before they
 * are bought (product_dev: a cost sheet's materials): the last price paid
 * per item, from purchase orders approved or later, in one currency. Empty
 * when procurement is off for the company; the caller never reads
 * procurement's tables.
 *
 *     $prices = app(Prices::class)->last($company, [$fabric, $thread], 'USD');
 *     // [$fabric => ['unit_price_minor' => 312, 'order_date' => '2026-10-02', 'order_number' => 'PO-2026-00014']]
 */
class Prices
{
    /** Orders whose prices were agreed (not drafts, not cancelled). */
    private const AGREED = ['approved', 'sent', 'partly_received', 'received', 'closed'];

    public function __construct(private Procurements $procurements, private ModuleResolver $modules) {}

    /**
     * @param  list<string>  $itemIds
     * @return array<string, array{unit_price_minor: int, order_date: string|null, order_number: string}>
     */
    public function last(Organization $company, array $itemIds, string $currency): array
    {
        $itemIds = array_values(array_unique(array_filter($itemIds)));
        if ($itemIds === [] || ! $this->modules->isEnabled('procurement', $company)) {
            return [];
        }
        $orders = $this->procurements->query(Order::class, $company)->whereIn('status', self::AGREED)->where('currency_code', $currency)
            ->orderByDesc('order_date')->orderByDesc('created_at')->limit(500)->get(['id', 'number', 'order_date'])->keyBy('id');
        $lines = $this->procurements->query(OrderLine::class, $company)->whereIn('order_id', $orders->keys()->all())->whereIn('item_id', $itemIds)
            ->get(['order_id', 'item_id', 'unit_price_minor']);

        $prices = [];
        // Orders newest first: the first line seen per item is its last price.
        foreach ($orders as $id => $order) {
            foreach ($lines->where('order_id', $id) as $line) {
                $prices[$line->item_id] ??= [
                    'unit_price_minor' => (int) $line->unit_price_minor, 'order_date' => $order->order_date?->toDateString(), 'order_number' => $order->number,
                ];
            }
        }

        return $prices;
    }
}
