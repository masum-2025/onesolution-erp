<?php

namespace Modules\NoCode\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** Install one offered app by its key (the version is always the newest approved). */
class InstallAppRequest extends StrictFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'key' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{1,30}$/'],
        ];
    }
}
