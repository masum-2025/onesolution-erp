<?php

namespace Modules\NoCode\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** Switch an installed app off (records kept) or on again, against the install's version. */
class SwitchAppRequest extends StrictFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'on' => ['required', 'boolean'],
            'base_version' => ['required', 'integer', 'min:1'],
        ];
    }
}
