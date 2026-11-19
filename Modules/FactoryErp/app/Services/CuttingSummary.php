<?php

namespace Modules\FactoryErp\Services;

use App\Platform\Rules\RuleContextFactory;
use App\Platform\Rules\RuleResolver;
use App\Platform\Tenancy\Models\Organization;
use Modules\FactoryErp\Models\Cutting;
use Modules\FactoryErp\Models\CuttingLine;
use Modules\FactoryErp\Models\Marker;
use Modules\FactoryErp\Models\OrderLine;
use Modules\FactoryErp\Models\Order;
use Modules\FactoryErp\Models\Style;
use Modules\FactoryErp\Support\VariantKey;

/**
 * The cutting room's view of an order. Per variant: ordered, the most that
 * may be cut (rule factory_erp.over_cut_bp), cut, left, cut again. Per
 * material of the markers (thousandths of its own unit): what the marker
 * lays should have used (plies × marker length + the end allowance, rule
 * factory_erp.lay_end_allowance_bp), what they did use, what the bill of
 * materials allows for those pieces, and what the store gave the order;
 * flagged above rule factory_erp.fabric_variance_warn_bp.
 */
class CuttingSummary
{
    public function __construct(
        private Floor $floor,
        private Cuttings $cuttings,
        private Bundles $bundles,
        private Styles $styles,
        private Requirements $requirements,
        private RuleResolver $rules,
        private RuleContextFactory $contexts,
    ) {}

    /** @return array{variants: list<array<string, mixed>>, materials: list<array<string, mixed>>} */
    public function of(Organization $company, Organization $unit, Order $order): array
    {
        $context = $this->contexts->forOrganization($unit);
        $allowanceBp = (int) $this->rules->get('factory_erp.over_cut_bp', $context);
        $endBp = (int) $this->rules->get('factory_erp.lay_end_allowance_bp', $context);
        $warnBp = (int) $this->rules->get('factory_erp.fabric_variance_warn_bp', $context);

        $cut = $this->cuttings->cut($company, $order);
        $recut = $this->bundles->recutByVariant($company, $order);
        $style = $this->floor->query(Style::class, $company)->whereKey($order->style_id)->firstOrFail();
        $orderLines = $this->floor->query(OrderLine::class, $company)->where('order_id', $order->getKey())->get()->keyBy('variant_key');
        // In the style's order (S, M, L, XL).
        $variants = collect(VariantKey::sort($style, array_map('strval', $orderLines->keys()->all())))->map(fn (string $key) => $orderLines[$key])
            ->map(function (OrderLine $line) use ($cut, $recut, $allowanceBp) {
                $allowed = intdiv($line->quantity * (10000 + $allowanceBp), 10000);
                $done = $cut[$line->variant_key] ?? 0;

                return [
                    'variant_key' => $line->variant_key, 'label' => VariantKey::label($line->variant_key), 'ordered' => $line->quantity,
                    'allowed' => $allowed, 'cut' => $done, 'left' => max(0, $line->quantity - $done), 'recut' => $recut[$line->variant_key] ?? 0,
                ];
            })->values()->all();

        // Live marker lays and the material each used.
        $lays = $this->floor->query(Cutting::class, $company)->where('order_id', $order->getKey())->whereNull('voided_at')->whereNotNull('marker_id')->get();
        $markers = $this->floor->query(Marker::class, $company)->whereIn('id', $lays->pluck('marker_id')->unique()->all())->get()->keyBy('id');
        $lines = $this->floor->query(CuttingLine::class, $company)->whereIn('cutting_id', $lays->modelKeys())->get()->groupBy('cutting_id');
        $bom = $this->styles->bom($company, $style);
        $per = $style->consumption_basis === 'dozen' ? 12 : 1;
        $issued = $this->requirements->issued($company, $order);

        $materials = [];
        foreach ($lays as $lay) {
            $marker = $markers[$lay->marker_id] ?? null;
            if ($marker === null || $marker->item_id === null) {
                continue;
            }
            $item = $marker->item_id;
            $row = $materials[$item] ?? ['item_id' => $item, 'lays' => 0, 'plies' => 0, 'pieces' => 0, 'planned_milli' => 0, 'used_milli' => 0, 'unrecorded_lays' => 0, 'bom_milli' => 0, 'compare_milli' => 0];
            $row['lays']++;
            $row['plies'] += (int) $lay->plies;
            $row['pieces'] += $lay->pieces;
            $planned = intdiv((int) $lay->plies * $marker->length_milli * (10000 + $endBp) + 9999, 10000);
            $row['planned_milli'] += $planned;
            if ($lay->used_milli === null) {
                $row['unrecorded_lays']++;
            } else {
                // Used is compared only with the lays that recorded it.
                $row['used_milli'] += $lay->used_milli;
                $row['compare_milli'] += $planned;
            }
            foreach ($lines[$lay->getKey()] ?? [] as $line) {
                foreach ($bom->where('item_id', $item) as $bomLine) {
                    if (VariantKey::matches($bomLine->variant_key, $line->variant_key)) {
                        $row['bom_milli'] += Requirements::need($line->quantity, $bomLine->consumption_milli, $bomLine->wastage_bp, $per);
                    }
                }
            }
            $materials[$item] = $row;
        }

        $materials = array_map(function (array $row) use ($issued, $warnBp) {
            $compare = $row['compare_milli'];
            unset($row['compare_milli']);
            $variance = $compare > 0 ? intdiv(($row['used_milli'] - $compare) * 10000, $compare) : null;

            return [
                ...$row,
                'issued_milli' => $issued[$row['item_id']]['quantity'] ?? 0,
                'variance_bp' => $variance,
                'over' => $variance !== null && $variance > $warnBp,
                'per_piece_milli' => $row['pieces'] > 0 && $row['unrecorded_lays'] === 0 ? intdiv($row['used_milli'], $row['pieces']) : null,
            ];
        }, array_values($materials));

        return ['variants' => $variants, 'materials' => $materials];
    }
}
