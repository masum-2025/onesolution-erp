<?php

namespace Modules\ProductDev\Services;

use App\Platform\Tenancy\Models\Organization;
use Modules\FactoryErp\Services\StyleCosting;
use Modules\ProductDev\Exceptions\ProductDevException;
use Modules\ProductDev\Models\CostSheetLine;

/**
 * Costing against actual for one factory order: the style's approved cost
 * sheet scaled to the order's pieces, beside what the order really used so
 * far (FactoryErp: materials issued less returned, good pieces made).
 * Quantities always compare; money only when the sheet is in the currency
 * the materials were issued in (no exchange rates are guessed).
 */
class Costing
{
    public function __construct(private CostSheets $sheets, private StyleCosting $styles) {}

    /**
     * @param  array<string, mixed>  $order  BuyerOrders::summary()
     * @return array<string, mixed>
     */
    public function forOrder(Organization $company, array $order): array
    {
        $sheet = $this->sheets->approvedFor($company, $order['style_id']) ?? throw ProductDevException::noApprovedSheet();
        $actual = $this->styles->actuals($company, $order['id']) ?? throw ProductDevException::notFound('order');
        $pieces = (int) $order['pieces'];
        $per = max(1, $sheet->per_pieces);
        $comparable = $actual['currency'] === $sheet->currency_code;

        $items = [];
        foreach ($this->sheets->lines($company, $sheet)->where('kind', 'material')->whereNotNull('item_id') as $line) {
            /** @var CostSheetLine $line */
            $planned = $items[$line->item_id] ?? ['planned_milli' => 0, 'planned_minor' => 0];
            $need = intdiv($pieces * $line->consumption_milli * (10000 + $line->wastage_bp) + $per * 10000 - 1, $per * 10000);
            $items[$line->item_id] = [
                'planned_milli' => $planned['planned_milli'] + $need,
                'planned_minor' => $planned['planned_minor'] + CostSheets::divide($need * $line->unit_price_minor, 1000),
            ];
        }
        foreach (array_keys($actual['materials']) as $itemId) {
            $items[$itemId] ??= ['planned_milli' => 0, 'planned_minor' => 0];
        }
        $rows = [];
        foreach ($items as $itemId => $planned) {
            $used = $actual['materials'][$itemId] ?? ['quantity' => 0, 'cost' => 0];
            $rows[] = [
                'item_id' => $itemId, ...$planned, 'actual_milli' => $used['quantity'], 'actual_minor' => $used['cost'],
                'variance_milli' => $used['quantity'] - $planned['planned_milli'],
                'variance_minor' => $comparable ? $used['cost'] - $planned['planned_minor'] : null,
            ];
        }
        $plannedMaterial = array_sum(array_column($rows, 'planned_minor'));
        $actualMaterial = array_sum(array_column($rows, 'actual_minor'));

        return [
            'order' => ['id' => $order['id'], 'number' => $order['number'], 'pieces' => $pieces, 'currency' => $order['currency'], 'unit_price_minor' => $order['unit_price_minor']],
            'sheet' => ['id' => $sheet->getKey(), 'number' => $sheet->number, 'revision' => $sheet->revision, 'currency_code' => $sheet->currency_code,
                'per_pieces' => $sheet->per_pieces, 'piece_price_minor' => $sheet->piece_price_minor, 'smv_milli' => $sheet->smv_milli],
            'actual_currency' => $actual['currency'],
            'comparable' => $comparable,
            'materials' => $rows,
            'planned_material_minor' => $plannedMaterial,
            'actual_material_minor' => $actualMaterial,
            'material_variance_minor' => $comparable ? $actualMaterial - $plannedMaterial : null,
            'good_pieces' => $actual['good_pieces'],
            // Standard minutes: for the whole order, and earned by the good pieces made so far.
            'planned_minutes_milli' => $pieces * $sheet->smv_milli,
            'earned_minutes_milli' => $actual['good_pieces'] * $sheet->smv_milli,
            // The cost sheet's price for one piece against the price the buyer agreed (same currency only).
            'price_gap_minor' => $order['currency'] === $sheet->currency_code ? (int) $order['unit_price_minor'] - $sheet->piece_price_minor : null,
        ];
    }
}
