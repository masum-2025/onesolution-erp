<?php

namespace Modules\DealerSales\Services;

use App\Platform\Tenancy\Models\Organization;
use Modules\DealerSales\Models\Delivery;
use Modules\DealerSales\Models\DeliveryLine;
use Modules\DealerSales\Models\OrderLine;

/**
 * Public read service: what was sold to dealers, for other modules (Trade
 * schemes: scheme accruals, achievement and commission). Plain arrays,
 * never the models.
 */
class SalesFacts
{
    public function __construct(private SalesBooks $books) {}

    /**
     * A delivery with its lines and what each scheme gave per unit on them.
     *
     * @return array{id: string, number: string, unit_id: string, dealer_id: string, order_id: string, currency: string, delivered_on: string, value_minor: int,
     *     lines: list<array{item_id: string, quantity_milli: int, unit_price_minor: int, scheme_discount_minor: int, is_free: bool, schemes: list<array{id: string, kind: string, minor: int}>}>}|null
     */
    public function delivery(Organization $company, string $deliveryId): ?array
    {
        $delivery = $this->books->query(Delivery::class, $company)->whereKey($deliveryId)->first();
        if ($delivery === null) {
            return null;
        }
        $lines = $this->books->query(DeliveryLine::class, $company)->where('delivery_id', $delivery->getKey())->orderBy('id')->get();
        $orderLines = $this->books->query(OrderLine::class, $company)->whereIn('id', $lines->pluck('order_line_id')->all())->get()->keyBy(fn (OrderLine $line) => (string) $line->getKey());

        return [
            'id' => (string) $delivery->getKey(), 'number' => $delivery->number, 'unit_id' => $delivery->unit_id, 'dealer_id' => $delivery->dealer_id,
            'order_id' => $delivery->order_id, 'currency' => $delivery->currency, 'delivered_on' => $delivery->delivered_on->toDateString(),
            'value_minor' => (int) $delivery->value_minor,
            'lines' => $lines->map(function (DeliveryLine $line) use ($orderLines) {
                $of = $orderLines[$line->order_line_id] ?? null;

                return [
                    'item_id' => $line->item_id, 'quantity_milli' => (int) $line->quantity_milli, 'unit_price_minor' => (int) $line->unit_price_minor,
                    'scheme_discount_minor' => (int) ($of?->scheme_discount_minor ?? 0), 'is_free' => (bool) ($of?->is_free ?? false), 'schemes' => $of?->schemes ?? [],
                ];
            })->values()->all(),
        ];
    }
}
