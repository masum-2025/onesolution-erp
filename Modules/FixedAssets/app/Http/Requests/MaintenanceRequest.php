<?php

namespace Modules\FixedAssets\Http\Requests;

use Modules\FixedAssets\Models\Maintenance;

/** A service, repair or inspection of an asset. */
class MaintenanceRequest extends FixedAssetsRequest
{
    protected function digitFields(): array
    {
        return ['done_on', 'next_due_on', 'cost_minor'];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'kind' => ['required', 'in:'.implode(',', Maintenance::KINDS)],
            'description' => ['required', 'string', 'min:2', 'max:500'],
            'vendor' => ['sometimes', 'nullable', 'string', 'max:150'],
            'cost_minor' => ['sometimes', 'integer', 'min:0', 'max:100000000000000'],
            'done_on' => ['sometimes', 'date_format:Y-m-d', 'before_or_equal:today'],
            'next_due_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'under_repair' => ['sometimes', 'boolean'],
            'op_id' => ['nullable', 'string', 'max:64'],
        ];
    }
}
