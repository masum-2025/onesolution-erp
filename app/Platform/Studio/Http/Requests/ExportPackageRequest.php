<?php

namespace App\Platform\Studio\Http\Requests;

use App\Platform\Studio\Services\Packages;
use App\Platform\Support\Http\StrictFormRequest;

/** VB-6b: the drafts to put in one package. */
class ExportPackageRequest extends StrictFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'ids' => ['required', 'array', 'min:1', 'max:'.Packages::MAX_ITEMS],
            'ids.*' => ['required', 'string', 'ulid', 'distinct'],
        ];
    }
}
