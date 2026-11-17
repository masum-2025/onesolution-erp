<?php

namespace Modules\FixedAssets\Http\Requests;

use Modules\FixedAssets\Models\Asset;

/**
 * Registering or changing an asset. Money in minor units; how it loses value
 * comes from its category unless given; an old asset may bring the value it
 * had already lost (opening_depreciation_minor) up to a month (opening_to).
 */
class AssetRequest extends FixedAssetsRequest
{
    protected function digitFields(): array
    {
        return ['cost_minor', 'residual_minor', 'opening_depreciation_minor', 'opening_to', 'acquired_on', 'warranty_until', 'life_months', 'rate_bp', 'tag_no', 'serial_no'];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $need = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$need, 'array:'.$this->locales()],
            'name.en' => ['nullable', 'string', 'min:2', 'max:150', $creating ? 'required_without:name.bn' : 'nullable'],
            'name.*' => ['nullable', 'string', 'max:150'],
            'category_id' => [$need, 'string', 'size:26'],
            'unit_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'tag_no' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9\/_.-]+$/'],
            'serial_no' => ['sometimes', 'nullable', 'string', 'max:80'],
            'location' => ['sometimes', 'nullable', 'string', 'max:100'],
            'supplier' => ['sometimes', 'nullable', 'string', 'max:150'],
            'acquired_on' => [$need, 'date_format:Y-m-d', 'before_or_equal:today'],
            'warranty_until' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'cost_minor' => [$need, 'integer', 'min:1', 'max:100000000000000'],
            'residual_minor' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000000000'],
            'method' => ['sometimes', 'in:straight_line,reducing_balance'],
            'life_months' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1200'],
            'rate_bp' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10000'],
            'opening_depreciation_minor' => ['sometimes', 'integer', 'min:0', 'required_with:opening_to'],
            'opening_to' => ['sometimes', 'date_format:Y-m', 'required_with:opening_depreciation_minor'],
            'paid_by' => ['sometimes', 'in:'.implode(',', Asset::PAID_BY)],
            'condition' => ['sometimes', 'in:'.implode(',', Asset::CONDITIONS)],
            'status' => [$creating ? 'prohibited' : 'sometimes', 'in:in_use,in_store,under_repair'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'op_id' => [$creating ? 'nullable' : 'prohibited', 'string', 'max:64'],
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }
}
