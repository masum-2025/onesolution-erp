<?php

namespace App\Platform\Studio\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** VB-4: what the module should do, in Bangla or English, for the AI to draft a blueprint from. */
class DraftBlueprintRequest extends StrictFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'description' => ['required', 'string', 'min:10', 'max:'.(int) config('ai.studio.max_chars', 4000)],
        ];
    }
}
