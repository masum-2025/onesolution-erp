<?php

namespace App\Platform\Studio\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A new blueprint in the Studio: one of an empty start (key and name), an
 * uploaded JSON blueprint, a module already in the code, or a sector template.
 */
class CreateBlueprintRequest extends StrictFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'key' => ['required_without_all:blueprint,from_module,from_template', 'prohibits:blueprint,from_module,from_template', 'string', 'regex:/^[a-z][a-z0-9_]{1,30}$/'],
            // VB-6a: a sector template (resources/studio-templates).
            'from_template' => ['sometimes', 'prohibits:blueprint,from_module', 'string', 'regex:/^[a-z][a-z0-9-]{1,40}$/'],
            'name' => ['required_with:key', 'array'],
            'name.en' => ['required_with:key', 'string', 'max:100'],
            'name.bn' => ['required_with:key', 'string', 'max:100'],
            'from_module' => ['sometimes', 'prohibits:blueprint', 'string', 'regex:/^[a-z][a-z0-9_]{1,49}$/'],
            ...SaveBlueprintRequest::blueprintRules(false),
        ];
    }
}
