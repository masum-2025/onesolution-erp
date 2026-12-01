<?php

namespace App\Platform\Studio\Http\Requests;

use App\Platform\Studio\Services\Packages;
use App\Platform\Support\Http\StrictFormRequest;

/**
 * VB-6b: a package file's text, sent as read, so its hashes are checked on
 * exactly what was exported.
 */
class InspectPackageRequest extends StrictFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'package' => ['required', 'string', 'max:'.Packages::MAX_BYTES],
        ];
    }
}
