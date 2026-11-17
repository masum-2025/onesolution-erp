<?php

namespace Modules\FixedAssets\Http\Requests;

use Modules\FixedAssets\Models\Asset;

/** Taking an asset back, with the condition it came back in. */
class ReturnRequest extends FixedAssetsRequest
{
    protected function digitFields(): array
    {
        return ['returned_on'];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'returned_on' => ['sometimes', 'date_format:Y-m-d'],
            'condition' => ['sometimes', 'in:'.implode(',', Asset::CONDITIONS)],
            'note' => ['sometimes', 'nullable', 'string', 'max:300'],
            'op_id' => ['nullable', 'string', 'max:64'],
        ];
    }
}
