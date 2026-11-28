<?php

namespace App\Platform\Studio\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A new blueprint in the Studio: one of an empty start (key and name), an
 * uploaded JSON blueprint, or a module already in the code.
 */
class CreateBlueprintRequest extends StrictFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'key' => ['required_without_all:blueprint,from_module', 'prohibits:blueprint,from_module', 'string', 'regex:/^[a-z][a-z0-9_]{1,30}$/'],
            'name' => ['required_with:key', 'array'],
            'name.en' => ['required_with:key', 'string', 'max:100'],
            'name.bn' => ['required_with:key', 'string', 'max:100'],
            'from_module' => ['sometimes', 'prohibits:blueprint', 'string', 'regex:/^[a-z][a-z0-9_]{1,49}$/'],
            ...SaveBlueprintRequest::blueprintRules(false),
        ];
    }
}
