<?php

namespace Modules\FixedAssets\Http\Requests;

/** Moving an asset to another unit and/or room. */
class MoveRequest extends FixedAssetsRequest
{
    protected function digitFields(): array
    {
        return ['moved_on'];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'to_unit_id' => ['required_without:to_location', 'nullable', 'string', 'size:26'],
            'to_location' => ['required_without:to_unit_id', 'nullable', 'string', 'max:100'],
            'moved_on' => ['sometimes', 'date_format:Y-m-d'],
            'note' => ['sometimes', 'nullable', 'string', 'max:300'],
        ];
    }
}
