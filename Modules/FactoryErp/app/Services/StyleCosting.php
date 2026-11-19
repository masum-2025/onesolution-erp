<?php

namespace Modules\FactoryErp\Services;

use App\Platform\Tenancy\Models\Organization;
use Modules\FactoryErp\Models\BomLine;
use Modules\FactoryErp\Models\Issue;
use Modules\FactoryErp\Models\Order;
use Modules\FactoryErp\Models\Output;
use Modules\FactoryErp\Models\Style;
use Modules\FactoryErp\Support\VariantKey;

/**
 * FactoryErp's public service for modules that develop and cost products
 * (product_dev): a company's styles, what one style is made of (bill of
 * materials, standard minutes, the consumption basis) and what an order
 * really used (materials issued less returned, good pieces made). The
 * caller keeps only ids and never reads the factory's tables.
 *
 *     $style = app(StyleCosting::class)->costing($company, $styleId);
 *     // ['per' => 12, 'smv_milli' => 14250, 'bom' => [['item_id' => …, 'consumption_milli' => 2400, 'wastage_bp' => 500], …]]
 */
class StyleCosting
{
    public function __construct(private Floor $floor, private Styles $styles, private Requirements $requirements) {}

    /**
     * Styles of the company in use, by code; a search matches the code or name.
     *
     * @return list<array{id: string, buyer_id: string|null, code: string, name: string, consumption_basis: string, variant_values: list<array{code: string, values: list<string>}>}>
     */
    public function styles(Organization $company, ?string $search = null, ?array $ids = null, int $limit = 300): array
    {
        $needle = trim((string) $search);

        return $this->floor->query(Style::class, $company)
            ->when($ids === null, fn ($query) => $query->where('is_active', true))
            ->when($ids !== null, fn ($query) => $query->whereKey($ids))
            ->when($needle !== '', fn ($query) => $query->where(fn ($inner) => $inner->where('code', 'like', "%{$needle}%")->orWhere('name', 'like', "%{$needle}%")))
            ->orderBy('code')->limit($limit)->get()
            ->map(fn (Style $style) => $this->basics($style))->values()->all();
    }

    /** @return array{id: string, buyer_id: string|null, code: string, name: string, consumption_basis: string, variant_values: list<array{code: string, values: list<string>}>}|null */
    public function style(Organization $company, string $styleId): ?array
    {
        $style = $this->floor->query(Style::class, $company)->whereKey($styleId)->first();

        return $style === null ? null : $this->basics($style);
    }

    /**
     * What one style is made of, for a cost sheet: pieces the consumption is
     * written for (12 = per dozen), standard minutes of one piece
     * (thousandths) and its bill of materials in order.
     *
     * @return array{per: int, smv_milli: int, bom: list<array{item_id: string, consumption_milli: int, wastage_bp: int, variant_key: string|null, note: string|null}>}|null
     */
    public function costing(Organization $company, string $styleId): ?array
    {
        $style = $this->floor->query(Style::class, $company)->whereKey($styleId)->first();
        if ($style === null) {
            return null;
        }

        return [
            'per' => $style->consumption_basis === 'dozen' ? 12 : 1,
            'smv_milli' => (int) ($this->styles->smv($company, [$style->getKey()])[$style->getKey()] ?? 0),
            'bom' => $this->styles->bom($company, $style)->map(fn (BomLine $line) => [
                'item_id' => $line->item_id, 'consumption_milli' => (int) $line->consumption_milli, 'wastage_bp' => (int) $line->wastage_bp,
                'variant_key' => $line->variant_key, 'note' => $line->note,
            ])->values()->all(),
        ];
    }

    /**
     * The key of some or all of a style's attributes ({"size": "M"}), null
     * when none are named; a value the style does not have is refused (422).
     *
     * @param  array<string, mixed>  $variant
     */
    public function variantKey(Organization $company, string $styleId, array $variant): ?string
    {
        $style = $this->floor->query(Style::class, $company)->whereKey($styleId)->firstOrFail();

        return $variant === [] ? null : VariantKey::pattern($style, $variant);
    }

    /** How people read a variant key: "M / Navy". */
    public static function variantLabel(?string $key): ?string
    {
        return $key === null ? null : VariantKey::label($key);
    }

    /**
     * What an order really used so far: per item the thousandths issued
     * less returned and their cost (in the issues' currency, the company's),
     * and the good pieces made (outputs not voided).
     *
     * @return array{order_id: string, style_id: string, currency: string|null, materials: array<string, array{quantity: int, cost: int}>, good_pieces: int}|null
     */
    public function actuals(Organization $company, string $orderId): ?array
    {
        $order = $this->floor->query(Order::class, $company)->whereKey($orderId)->first();
        if ($order === null) {
            return null;
        }
        $currency = $this->floor->query(Issue::class, $company)->where('order_id', $order->getKey())->value('currency');

        return [
            'order_id' => $order->getKey(), 'style_id' => $order->style_id,
            'currency' => $currency ?? $this->floor->currency($company),
            'materials' => $this->requirements->issued($company, $order),
            'good_pieces' => (int) $this->floor->query(Output::class, $company)->where('order_id', $order->getKey())->whereNull('voided_at')->sum('good'),
        ];
    }

    /** @return array{id: string, buyer_id: string|null, code: string, name: string, consumption_basis: string, variant_values: list<array{code: string, values: list<string>}>} */
    private function basics(Style $style): array
    {
        return [
            'id' => $style->getKey(), 'buyer_id' => $style->buyer_id, 'code' => $style->code, 'name' => $style->name,
            'consumption_basis' => (string) $style->consumption_basis, 'variant_values' => VariantKey::axes($style),
        ];
    }
}
