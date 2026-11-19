<?php

namespace Modules\ProductDev\Services;

use App\Platform\Modules\ModuleResolver;
use App\Platform\Tenancy\Models\Organization;

/**
 * Product development's public service for modules that price for the
 * buyer (merchandising: a quotation beside the costed price): the style's
 * cost sheet in force, as a summary. Null when the style has none or the
 * module is off for the company; the caller never reads pd_* tables.
 *
 *     $cost = app(ApprovedCosts::class)->forStyle($company, $styleId);
 *     // ['number' => 'CS-2026-00001', 'revision' => 2, 'currency_code' => 'USD', 'piece_price_minor' => 431, …]
 */
class ApprovedCosts
{
    public function __construct(private CostSheets $sheets, private ModuleResolver $modules) {}

    /** @return array{id: string, number: string, revision: int, currency_code: string, per_pieces: int, total_cost_minor: int, price_minor: int, piece_price_minor: int, approved_at: string|null}|null */
    public function forStyle(Organization $company, string $styleId): ?array
    {
        if (! $this->modules->isEnabled('product_dev', $company)) {
            return null;
        }
        $sheet = $this->sheets->approvedFor($company, $styleId);

        return $sheet === null ? null : [
            'id' => $sheet->getKey(), 'number' => $sheet->number, 'revision' => $sheet->revision, 'currency_code' => $sheet->currency_code,
            'per_pieces' => $sheet->per_pieces, 'total_cost_minor' => $sheet->total_cost_minor, 'price_minor' => $sheet->price_minor,
            'piece_price_minor' => $sheet->piece_price_minor, 'approved_at' => $sheet->approved_at?->toIso8601String(),
        ];
    }
}
