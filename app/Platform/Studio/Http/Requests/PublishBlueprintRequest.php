<?php

namespace App\Platform\Studio\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * VB-5a: send the draft as the editor shows it (its version) for a second
 * owner's approval, with an optional note on what changed.
 */
class PublishBlueprintRequest extends StrictFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'base_version' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }
}
