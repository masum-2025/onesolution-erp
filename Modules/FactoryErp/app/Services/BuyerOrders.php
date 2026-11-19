<?php

namespace Modules\FactoryErp\Services;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;
use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Models\Order;
use Modules\FactoryErp\Models\OrderLine;
use Modules\FactoryErp\Models\Style;
use Modules\FactoryErp\Support\VariantKey;

/**
 * FactoryErp's public service for modules that sell for the factory
 * (merchandising): a style's summary, a buyer's order made from an agreed
 * price, changed when the buyer amends, read as a summary, and what its
 * bill of materials needs. The caller keeps only ids; the factory's own
 * rules (buyer tag, variants, statuses, numbers, audit) still apply.
 *
 *     $order = app(BuyerOrders::class)->create($company, $branch, [
 *         'style_id' => $style, 'ship_on' => '2026-12-15', 'currency' => 'USD', 'unit_price_minor' => 425,
 *         'lines' => [['variant' => ['size' => 'M', 'color' => 'Navy'], 'quantity' => 600]],
 *     ], $user);
 */
class BuyerOrders
{
    public function __construct(private Floor $floor, private Orders $orders, private Requirements $requirements) {}

    /** @return array{id: string, buyer_id: string|null, code: string, name: string, is_active: bool, variant_values: list<array{code: string, values: list<string>}>}|null */
    public function style(Organization $company, string $styleId): ?array
    {
        $style = $this->floor->query(Style::class, $company)->whereKey($styleId)->first();

        return $style === null ? null : [
            'id' => $style->getKey(), 'buyer_id' => $style->buyer_id, 'code' => $style->code, 'name' => $style->name,
            'is_active' => (bool) $style->is_active, 'variant_values' => VariantKey::axes($style),
        ];
    }

    /**
     * A buyer's styles in use, by code.
     *
     * @return list<array{id: string, buyer_id: string|null, code: string, name: string, is_active: bool, variant_values: list<array{code: string, values: list<string>}>}>
     */
    public function styles(Organization $company, string $buyerId): array
    {
        return $this->floor->query(Style::class, $company)->where('buyer_id', $buyerId)->where('is_active', true)->orderBy('code')->limit(500)->get()
            ->map(fn (Style $style) => $this->style($company, $style->getKey()))->values()->all();
    }

    /**
     * A new order (draft) at the unit; the same op id again returns the same order.
     *
     * @param  array{style_id: string, ship_on: string, currency: string, unit_price_minor: int, po_number?: string|null, note?: string|null, op_id?: string|null, lines: list<array{variant?: array<string, string>, quantity: int}>}  $data
     * @return array<string, mixed> As summary().
     */
    public function create(Organization $company, Organization $unit, array $data, User $actor): array
    {
        $order = $this->orders->save($company, $unit, null, $data, $actor);

        return $this->shape($company, $order);
    }

    /**
     * The buyer's change: any of ship date, price, currency, PO number, note
     * and pieces (lines replace the order's pieces), at the version seen.
     * Only draft and confirmed orders change.
     *
     * @param  array{ship_on?: string, currency?: string, unit_price_minor?: int, po_number?: string|null, note?: string|null, lines?: list<array{variant?: array<string, string>, quantity: int}>}  $changes
     * @return array<string, mixed> As summary().
     */
    public function amend(Organization $company, string $orderId, int $baseVersion, array $changes, User $actor): array
    {
        $order = $this->find($company, $orderId);
        $unit = Organization::query()->findOrFail($order->unit_id);
        $data = [...array_intersect_key($changes, array_flip(['ship_on', 'currency', 'unit_price_minor', 'po_number', 'note', 'lines'])), 'base_version' => $baseVersion];

        return $this->shape($company, $this->orders->save($company, $unit, $order, $data, $actor));
    }

    /**
     * @return array{id: string, number: string, unit_id: string, buyer_id: string|null, style_id: string, style_code: string|null, style_name: string|null, po_number: string|null, ship_on: string|null, order_on: string, currency: string, unit_price_minor: int, status: string, pieces: int, value_minor: int, version: int, variant_values: list<array{code: string, values: list<string>}>, lines: list<array{variant_key: string, label: string, quantity: int}>}|null
     */
    public function summary(Organization $company, string $orderId): ?array
    {
        $order = $this->floor->query(Order::class, $company)->whereKey($orderId)->first();

        return $order === null ? null : $this->shape($company, $order);
    }

    /**
     * Orders of these units, newest first, without their lines.
     *
     * @param  list<string>  $unitIds
     * @param  list<string>|null  $statuses
     * @return list<array<string, mixed>>
     */
    public function list(Organization $company, array $unitIds, ?array $statuses = null, ?array $ids = null, int $limit = 300): array
    {
        $orders = $this->floor->query(Order::class, $company)->whereIn('unit_id', $unitIds)
            ->when($statuses !== null, fn ($query) => $query->whereIn('status', $statuses))
            ->when($ids !== null, fn ($query) => $query->whereKey($ids))
            ->orderByDesc('created_at')->limit($limit)->get();
        $styles = $this->floor->query(Style::class, $company)->whereKey($orders->pluck('style_id')->unique()->all())->get()->keyBy('id');
        $pieces = $this->floor->query(OrderLine::class, $company)->whereIn('order_id', $orders->modelKeys())->get(['order_id', 'quantity'])
            ->groupBy('order_id')->map(fn ($lines) => (int) $lines->sum('quantity'));

        return $orders->map(fn (Order $order) => $this->basics($order, $styles[$order->style_id] ?? null, (int) ($pieces[$order->getKey()] ?? 0)))->values()->all();
    }

    /**
     * Thousandths of each stock item the whole order needs (its style's bill of materials).
     *
     * @return array<string, int>
     */
    public function needs(Organization $company, string $orderId): array
    {
        return array_filter($this->requirements->needs($company, $this->find($company, $orderId)), fn (int $milli) => $milli > 0);
    }

    private function find(Organization $company, string $orderId): Order
    {
        return $this->floor->query(Order::class, $company)->whereKey($orderId)->first() ?? throw FactoryException::notFound('order');
    }

    /** @return array<string, mixed> */
    private function shape(Organization $company, Order $order): array
    {
        $style = $this->floor->query(Style::class, $company)->whereKey($order->style_id)->first();
        $lines = $this->orders->lines($company, $order)->map(fn (OrderLine $line) => [
            'variant_key' => $line->variant_key, 'label' => VariantKey::label($line->variant_key), 'quantity' => (int) $line->quantity,
        ])->values()->all();

        return [
            ...$this->basics($order, $style, (int) array_sum(array_column($lines, 'quantity'))),
            'variant_values' => $style === null ? [] : VariantKey::axes($style),
            'lines' => $lines,
        ];
    }

    /** @return array<string, mixed> */
    private function basics(Order $order, ?Style $style, int $pieces): array
    {
        return [
            'id' => $order->getKey(), 'number' => $order->number, 'unit_id' => $order->unit_id, 'buyer_id' => $order->buyer_id,
            'style_id' => $order->style_id, 'style_code' => $style?->code, 'style_name' => $style?->name,
            'po_number' => $order->po_number, 'ship_on' => $order->ship_on?->toDateString(), 'order_on' => $order->created_at->toDateString(),
            'currency' => $order->currency, 'unit_price_minor' => (int) $order->unit_price_minor, 'status' => $order->status,
            'pieces' => $pieces, 'value_minor' => $pieces * (int) $order->unit_price_minor, 'version' => (int) $order->version,
        ];
    }
}
