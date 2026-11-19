<?php

namespace Modules\ProductDev\Http;

use App\Models\User;
use App\Platform\Tenancy\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Modules\Crm\Services\Organizations;
use Modules\FactoryErp\Services\StyleCosting;
use Modules\Inventory\Services\Stock;
use Modules\ProductDev\Models\CostComponent;
use Modules\ProductDev\Models\CostSheet;
use Modules\ProductDev\Models\CostSheetLine;
use Modules\ProductDev\Models\Sample;
use Modules\ProductDev\Models\SampleType;
use Modules\ProductDev\Models\TechPack;
use Modules\ProductDev\Models\TechPackFile;
use Modules\ProductDev\Services\Samples;

/**
 * What the screens get: records with dates as Y-m-d, money as minor units
 * with the currency, names in the reader's language, and "can" flags for
 * the buttons (the API checks again). Styles come from FactoryErp, buyers
 * from CRM, stock items from Inventory, people's names from their accounts
 * (all by id, through those modules' public services).
 */
class ProductDevPresenter
{
    public function __construct(private Organizations $buyers, private StyleCosting $styles, private Stock $stock) {}

    /** @return array<string, array<string, mixed>> Styles by id. */
    public function styles(Organization $company, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));

        return $ids === [] ? [] : collect($this->styles->styles($company, ids: $ids))->keyBy('id')->all();
    }

    /** @return array<string, array{id: string, name: string}> Buyers by id. */
    public function buyers(Organization $company, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));

        return $ids === [] ? [] : $this->buyers->many($company, $ids);
    }

    /** @return array<string, array<string, mixed>> Stock items by id. */
    public function items(Organization $company, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));

        return $ids === [] ? [] : collect($this->stock->items($company, $ids))->keyBy('id')->all();
    }

    /** @return array<string, string> People's names by id. */
    public function people(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));

        return $ids === [] ? [] : User::query()->whereKey($ids)->pluck('name', 'id')->map(fn ($name) => (string) $name)->all();
    }

    /** @return array<string, mixed> */
    public function sampleType(SampleType $type): array
    {
        return [
            'id' => $type->getKey(), 'code' => $type->code, 'name' => $type->textIn('name'), 'names' => $type->texts('name'),
            'sort_order' => $type->sort_order, 'is_active' => $type->is_active, 'version' => $type->version,
        ];
    }

    /** @return array<string, mixed> */
    public function component(CostComponent $component): array
    {
        return [
            'id' => $component->getKey(), 'code' => $component->code, 'kind' => $component->kind, 'name' => $component->textIn('name'),
            'names' => $component->texts('name'), 'sort_order' => $component->sort_order, 'is_active' => $component->is_active, 'version' => $component->version,
        ];
    }

    /**
     * @param  Collection<int, TechPackFile>  $files
     * @param  array<string, string>  $people
     * @param  array<string, bool>  $can
     * @return array<string, mixed>
     */
    public function techPack(TechPack $pack, Collection $files, array $people, array $can = []): array
    {
        return [
            'id' => $pack->getKey(), 'unit_id' => $pack->unit_id, 'style_id' => $pack->style_id, 'version_no' => $pack->version_no,
            'status' => $pack->status, 'specs' => $pack->specs, 'note' => $pack->note,
            'created_by' => $people[$pack->created_by] ?? null, 'released_by' => $people[$pack->released_by] ?? null,
            'released_at' => $pack->released_at?->toIso8601String(), 'version' => $pack->version,
            'files' => $files->where('tech_pack_id', $pack->getKey())->map(fn (TechPackFile $file) => [
                'id' => $file->getKey(), 'kind' => $file->kind, 'title' => $file->title, 'mime' => $file->mime, 'size_bytes' => $file->size_bytes,
                'uploaded_by' => $people[$file->uploaded_by] ?? null, 'uploaded_at' => $file->created_at?->toIso8601String(),
            ])->values()->all(),
            'can' => $can,
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $styles
     * @param  array<string, array<string, mixed>>  $buyers
     * @param  array<string, SampleType>  $types
     * @param  array<string, string>  $people
     * @param  array<string, bool>  $can
     * @return array<string, mixed>
     */
    public function sample(Sample $sample, array $styles, array $buyers, array $types, array $people, CarbonImmutable $today, int $warningDays, array $can = []): array
    {
        $style = $styles[$sample->style_id] ?? null;
        $type = $types[$sample->sample_type_id] ?? null;

        return [
            'id' => $sample->getKey(), 'number' => $sample->number, 'round' => $sample->round, 'unit_id' => $sample->unit_id,
            'status' => $sample->status, 'state' => Samples::state($sample, $today, $warningDays),
            'style_id' => $sample->style_id, 'style_code' => $style['code'] ?? null, 'style_name' => $style['name'] ?? null,
            'buyer_id' => $sample->buyer_id, 'buyer' => $buyers[$sample->buyer_id]['name'] ?? null,
            'sample_type_id' => $sample->sample_type_id, 'sample_type' => $type?->textIn('name'), 'sample_type_code' => $type?->code,
            'tech_pack_id' => $sample->tech_pack_id, 'quantity' => $sample->quantity,
            'variant_key' => $sample->variant_key, 'variant' => StyleCosting::variantLabel($sample->variant_key),
            'requested_on' => $sample->requested_on->toDateString(), 'due_on' => $sample->due_on->toDateString(),
            'sent_on' => $sample->sent_on?->toDateString(), 'courier_ref' => $sample->courier_ref,
            'buyer_comment' => $sample->buyer_comment, 'decided_on' => $sample->decided_on?->toDateString(), 'cancel_reason' => $sample->cancel_reason,
            'owner_id' => $sample->owner_id, 'owner' => $people[$sample->owner_id] ?? null, 'note' => $sample->note,
            'version' => $sample->version, 'can' => $can,
        ];
    }

    /**
     * @param  Collection<int, CostSheetLine>|null  $lines
     * @param  array<string, array<string, mixed>>  $styles
     * @param  array<string, CostComponent>  $components
     * @param  array<string, array<string, mixed>>  $items
     * @param  array<string, string>  $people
     * @param  array<string, bool>  $can
     * @return array<string, mixed>
     */
    public function costSheet(CostSheet $sheet, array $styles, array $people, ?Collection $lines = null, array $components = [], array $items = [], array $can = []): array
    {
        $style = $styles[$sheet->style_id] ?? null;

        return [
            'id' => $sheet->getKey(), 'number' => $sheet->number, 'revision' => $sheet->revision, 'unit_id' => $sheet->unit_id, 'status' => $sheet->status,
            'style_id' => $sheet->style_id, 'style_code' => $style['code'] ?? null, 'style_name' => $style['name'] ?? null,
            'currency_code' => $sheet->currency_code, 'per_pieces' => $sheet->per_pieces, 'smv_milli' => $sheet->smv_milli,
            'cost_per_minute_milli' => $sheet->cost_per_minute_milli, 'overhead_bp' => $sheet->overhead_bp, 'profit_bp' => $sheet->profit_bp,
            'material_minor' => $sheet->material_minor, 'labour_minor' => $sheet->labour_minor, 'other_minor' => $sheet->other_minor,
            'overhead_minor' => $sheet->overhead_minor, 'total_cost_minor' => $sheet->total_cost_minor, 'profit_minor' => $sheet->profit_minor,
            'price_minor' => $sheet->price_minor, 'piece_price_minor' => $sheet->piece_price_minor,
            'return_reason' => $sheet->return_reason, 'note' => $sheet->note,
            'created_by_id' => $sheet->created_by, 'created_by' => $people[$sheet->created_by] ?? null,
            'approved_by' => $people[$sheet->approved_by] ?? null, 'approved_at' => $sheet->approved_at?->toIso8601String(),
            'created_at' => $sheet->created_at?->toIso8601String(), 'version' => $sheet->version,
            ...($lines === null ? [] : ['lines' => $lines->map(fn (CostSheetLine $line) => [
                'id' => $line->getKey(), 'component_id' => $line->component_id, 'component' => isset($components[$line->component_id]) ? $components[$line->component_id]->textIn('name') : null,
                'kind' => $line->kind, 'item_id' => $line->item_id, 'item_sku' => $items[$line->item_id]['sku'] ?? null, 'item_name' => $items[$line->item_id]['name'] ?? null,
                'description' => $line->description, 'consumption_milli' => $line->consumption_milli, 'wastage_bp' => $line->wastage_bp,
                'unit_price_minor' => $line->unit_price_minor, 'rate_bp' => $line->rate_bp, 'amount_minor' => $line->amount_minor,
            ])->values()->all()]),
            'can' => $can,
        ];
    }
}
