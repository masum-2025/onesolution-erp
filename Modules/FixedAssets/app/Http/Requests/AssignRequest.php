<?php

namespace Modules\FixedAssets\Http\Requests;

use Modules\FixedAssets\Models\Asset;
use Modules\FixedAssets\Models\Assignment;

/** Handing an asset to a person: an employee or student by id, anyone else by name. */
class AssignRequest extends FixedAssetsRequest
{
    protected function digitFields(): array
    {
        return ['assigned_on', 'due_on'];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'holder_type' => ['required', 'in:'.implode(',', Assignment::HOLDER_TYPES)],
            'holder_id' => ['nullable', 'string', 'size:26', 'required_unless:holder_type,other'],
            'holder_name' => ['nullable', 'string', 'min:2', 'max:150', 'required_if:holder_type,other'],
            'assigned_on' => ['sometimes', 'date_format:Y-m-d'],
            'due_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'condition' => ['sometimes', 'in:'.implode(',', Asset::CONDITIONS)],
            'note' => ['sometimes', 'nullable', 'string', 'max:300'],
            'op_id' => ['nullable', 'string', 'max:64'],
        ];
    }
}
