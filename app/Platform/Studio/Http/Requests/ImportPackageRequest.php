<?php

namespace App\Platform\Studio\Http\Requests;

use App\Platform\Studio\Services\Packages;

/** VB-6b: a package file's text and the keys (as in the package) of the items to import. */
class ImportPackageRequest extends InspectPackageRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'keys' => ['required', 'array', 'min:1', 'max:'.Packages::MAX_ITEMS],
            'keys.*' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{1,30}$/', 'distinct'],
        ];
    }
}
