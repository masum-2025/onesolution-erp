<?php

namespace Modules\DealerSales\Services;

use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Modules\DealerSales\Models\DealerCollection;
use Modules\DealerSales\Models\Delivery;
use Modules\DealerSales\Models\DeliveryLine;
use Modules\DealerSales\Models\OrderLine;
use Modules\DealerSales\Models\ReturnLine;
use Modules\DealerSales\Models\SalesReturn;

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

    /**
     * DL-4a-2: an approved return or damage claim with what each scheme gave
     * per unit on the lines it takes back (to reverse what the schemes cost).
     *
     * @return array{id: string, number: string, dealer_id: string, delivery_id: string, kind: string, currency: string, decided_on: string,
     *     lines: list<array{item_id: string, quantity_milli: int, schemes: list<array{id: string, kind: string, minor: int}>}>}|null
     */
    public function salesReturn(Organization $company, string $returnId): ?array
    {
        $return = $this->books->query(SalesReturn::class, $company)->whereKey($returnId)->where('status', 'approved')->first();
        if ($return === null) {
            return null;
        }
        $lines = $this->books->query(ReturnLine::class, $company)->where('return_id', $return->getKey())->orderBy('id')->get();
        $delivered = $this->books->query(DeliveryLine::class, $company)->whereIn('id', $lines->pluck('delivery_line_id')->all())->pluck('order_line_id', 'id');
        $orderLines = $this->books->query(OrderLine::class, $company)->whereIn('id', $delivered->values()->all())->get()->keyBy(fn (OrderLine $line) => (string) $line->getKey());

        return [
            'id' => (string) $return->getKey(), 'number' => $return->number, 'dealer_id' => $return->dealer_id, 'delivery_id' => $return->delivery_id,
            'kind' => $return->kind, 'currency' => $return->currency, 'decided_on' => ($return->decided_at ?? now())->toDateString(),
            'lines' => $lines->map(fn (ReturnLine $line) => [
                'item_id' => $line->item_id, 'quantity_milli' => (int) $line->quantity_milli,
                'schemes' => $orderLines->get((string) $delivered->get($line->delivery_line_id))?->schemes ?? [],
            ])->values()->all(),
        ];
    }

    /**
     * DL-4a-2: what each dealer bought between two days (delivered, less
     * approved returns and damage claims decided in those days), per item;
     * free goods do not count. For targets and commission on invoice.
     *
     * @param  list<string>|null  $dealerIds  null = every dealer
     * @return array<string, array{value_minor: int, items: array<string, array{quantity_milli: int, value_minor: int}>}>
     */
    public function dealerTotals(Organization $company, string $from, string $to, ?array $dealerIds = null): array
    {
        $deliveries = $this->books->query(Delivery::class, $company)->whereBetween('delivered_on', [$from, $to])
            ->when($dealerIds !== null, fn ($query) => $query->whereIn('dealer_id', $dealerIds))->pluck('dealer_id', 'id');
        $lines = $deliveries->isEmpty() ? collect() : $this->books->query(DeliveryLine::class, $company)->whereIn('delivery_id', $deliveries->keys()->all())->get();
        $returns = $this->books->query(SalesReturn::class, $company)->where('status', 'approved')
            ->whereBetween('decided_at', [CarbonImmutable::parse($from)->startOfDay(), CarbonImmutable::parse($to)->endOfDay()])
            ->when($dealerIds !== null, fn ($query) => $query->whereIn('dealer_id', $dealerIds))->pluck('dealer_id', 'id');
        $returned = $returns->isEmpty() ? collect() : $this->books->query(ReturnLine::class, $company)->whereIn('return_id', $returns->keys()->all())->get();
        $orderLineOf = $this->books->query(DeliveryLine::class, $company)->whereIn('id', $returned->pluck('delivery_line_id')->all())->pluck('order_line_id', 'id');
        $free = $this->books->query(OrderLine::class, $company)->where('is_free', true)
            ->whereIn('id', $lines->pluck('order_line_id')->merge($orderLineOf->values())->unique()->values()->all())->pluck('id')->map(fn ($id) => (string) $id)->flip();

        $totals = [];
        $add = function (string $dealer, string $item, int $quantity, int $value) use (&$totals): void {
            $totals[$dealer] ??= ['value_minor' => 0, 'items' => []];
            $totals[$dealer]['value_minor'] += $value;
            $totals[$dealer]['items'][$item] ??= ['quantity_milli' => 0, 'value_minor' => 0];
            $totals[$dealer]['items'][$item]['quantity_milli'] += $quantity;
            $totals[$dealer]['items'][$item]['value_minor'] += $value;
        };
        foreach ($lines as $line) {
            if (! isset($free[(string) $line->order_line_id])) {
                $add((string) $deliveries->get($line->delivery_id), $line->item_id, (int) $line->quantity_milli, (int) $line->amount_minor);
            }
        }
        foreach ($returned as $line) {
            if (! isset($free[(string) $orderLineOf->get($line->delivery_line_id)])) {
                $add((string) $returns->get($line->return_id), $line->item_id, -(int) $line->quantity_milli, -(int) $line->amount_minor);
            }
        }

        return $totals;
    }

    /**
     * DL-4a-2: money each dealer paid that cleared between two days (cash,
     * wallet and bank deposits at once, cheques when they cleared; bounced
     * cheques are not cleared). For commission on collection.
     *
     * @param  list<string>|null  $dealerIds  null = every dealer
     * @return array<string, int>
     */
    public function collected(Organization $company, string $from, string $to, ?array $dealerIds = null): array
    {
        return $this->books->query(DealerCollection::class, $company)->where('status', 'cleared')->whereBetween('cleared_on', [$from, $to])
            ->when($dealerIds !== null, fn ($query) => $query->whereIn('dealer_id', $dealerIds))
            ->groupBy('dealer_id')->selectRaw('dealer_id, SUM(amount_minor) as paid')->pluck('paid', 'dealer_id')
            ->mapWithKeys(fn ($paid, $dealer) => [(string) $dealer => (int) $paid])->all();
    }
}
