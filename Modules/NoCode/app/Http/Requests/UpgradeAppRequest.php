<?php

namespace Modules\NoCode\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** Move an installed app to the newest approved version, against the install's version. */
class UpgradeAppRequest extends StrictFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'base_version' => ['required', 'integer', 'min:1'],
        ];
    }
}
