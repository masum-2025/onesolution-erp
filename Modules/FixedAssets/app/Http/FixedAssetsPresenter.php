<?php

namespace Modules\FixedAssets\Http;

use App\Platform\Tenancy\Models\Organization;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Collection;
use Modules\FixedAssets\Models\Asset;
use Modules\FixedAssets\Models\Assignment;
use Modules\FixedAssets\Models\Category;
use Modules\FixedAssets\Models\DepreciationRun;
use Modules\FixedAssets\Models\Disposal;
use Modules\FixedAssets\Models\Maintenance;
use Modules\FixedAssets\Models\Move;

/** The API shape of categories, assets and their history. Names in every language; dates as Y-m-d. */
class FixedAssetsPresenter
{
    /** @return array<string, mixed> */
    public function category(Category $category): array
    {
        return [
            'id' => $category->getKey(), 'code' => $category->code, 'name' => $category->texts('name'), 'method' => $category->method,
            'life_months' => $category->life_months, 'rate_bp' => $category->rate_bp, 'residual_bp' => $category->residual_bp,
            'cost_key' => $category->cost_key, 'is_active' => $category->is_active, 'version' => $category->version,
        ];
    }

    /**
     * @param  array<string, Category>|Collection<string, Category>  $categories  By id.
     * @return array<string, mixed>
     */
    public function asset(Asset $asset, array|Collection $categories = []): array
    {
        $category = $categories[$asset->category_id] ?? null;

        return [
            'id' => $asset->getKey(), 'tag_no' => $asset->tag_no, 'name' => $asset->texts('name'), 'serial_no' => $asset->serial_no,
            'category' => $category === null ? ['id' => $asset->category_id] : ['id' => $category->getKey(), 'code' => $category->code, 'name' => $category->texts('name')],
            'unit_id' => $asset->unit_id, 'location' => $asset->location, 'supplier' => $asset->supplier,
            'acquired_on' => $asset->acquired_on->toDateString(), 'warranty_until' => $asset->warranty_until?->toDateString(),
            'cost_minor' => $asset->cost_minor, 'residual_minor' => $asset->residual_minor, 'currency' => $asset->currency,
            'method' => $asset->method, 'life_months' => $asset->life_months, 'rate_bp' => $asset->rate_bp,
            'depreciation_from' => $asset->depreciation_from->toDateString(), 'depreciated_to' => $asset->depreciated_to?->toDateString(),
            'opening_depreciation_minor' => $asset->opening_depreciation_minor, 'accumulated_minor' => $asset->accumulated_minor, 'book_value_minor' => $asset->bookValue(),
            'paid_by' => $asset->paid_by, 'in_books' => $asset->journal_id !== null, 'status' => $asset->status, 'condition' => $asset->condition,
            'holder' => $asset->holder_type === null ? null : ['type' => $asset->holder_type, 'id' => $asset->holder_id, 'name' => $asset->holder_name],
            'has_document' => $asset->document_path !== null, 'note' => $asset->note, 'version' => $asset->version,
        ];
    }

    /** @return array<string, mixed> */
    public function assignment(Assignment $row): array
    {
        return [
            'id' => $row->getKey(), 'asset_id' => $row->asset_id,
            'holder' => ['type' => $row->holder_type, 'id' => $row->holder_id, 'name' => $row->holder_name],
            'assigned_on' => $row->assigned_on->toDateString(), 'due_on' => $row->due_on?->toDateString(), 'returned_on' => $row->returned_on?->toDateString(),
            'condition_out' => $row->condition_out, 'condition_in' => $row->condition_in, 'note' => $row->note, 'version' => $row->version,
        ];
    }

    /** @return array<string, mixed> */
    public function move(Move $row): array
    {
        return [
            'id' => $row->getKey(), 'from_unit_id' => $row->from_unit_id, 'to_unit_id' => $row->to_unit_id, 'from_location' => $row->from_location,
            'to_location' => $row->to_location, 'moved_on' => $row->moved_on->toDateString(), 'note' => $row->note,
        ];
    }

    /** @return array<string, mixed> */
    public function maintenance(Maintenance $row): array
    {
        return [
            'id' => $row->getKey(), 'done_on' => $row->done_on->toDateString(), 'kind' => $row->kind, 'description' => $row->description,
            'vendor' => $row->vendor, 'cost_minor' => $row->cost_minor, 'currency' => $row->currency, 'next_due_on' => $row->next_due_on?->toDateString(),
        ];
    }

    /** @return array<string, mixed> */
    public function run(DepreciationRun $run): array
    {
        return [
            'id' => $run->getKey(), 'period' => $run->period, 'period_end' => $run->period_end->toDateString(), 'total_minor' => $run->total_minor,
            'currency' => $run->currency, 'asset_count' => $run->asset_count, 'in_books' => $run->journal_id !== null, 'posted_at' => $run->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function disposal(Disposal $row, ?Asset $asset = null, bool $canDecide = false, ?string $viewerId = null): array
    {
        return [
            'id' => $row->getKey(), 'asset_id' => $row->asset_id,
            'asset' => $asset === null ? null : ['tag_no' => $asset->tag_no, 'name' => $asset->texts('name'), 'book_value_minor' => $asset->bookValue()],
            'kind' => $row->kind, 'disposed_on' => $row->disposed_on->toDateString(), 'proceeds_minor' => $row->proceeds_minor, 'currency' => $row->currency,
            'received_in' => $row->received_in, 'book_value_minor' => $row->book_value_minor, 'gain_minor' => $row->gain_minor, 'reason' => $row->reason,
            'status' => $row->status, 'decision_note' => $row->decision_note, 'decided_at' => $row->decided_at?->toIso8601String(), 'in_books' => $row->journal_id !== null,
            'can_decide' => $canDecide && $row->status === 'pending' && $row->requested_by !== $viewerId, 'version' => $row->version,
        ];
    }

    /** A printed tag: its QR holds "asset:{tag}" (read back by the register's scan). @return array<string, mixed> */
    public function label(Organization $company, Asset $asset): array
    {
        $qr = 'asset:'.$asset->tag_no;
        $svg = (new Writer(new ImageRenderer(new RendererStyle(160, 0), new SvgImageBackEnd)))->writeString($qr);

        return [
            'id' => $asset->getKey(), 'tag_no' => $asset->tag_no, 'name' => $asset->texts('name'), 'serial_no' => $asset->serial_no,
            'company' => $company->displayName(), 'qr' => $qr, 'qr_image' => 'data:image/svg+xml;base64,'.base64_encode($svg),
        ];
    }
}
