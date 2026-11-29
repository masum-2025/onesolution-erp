<?php

namespace Modules\NoCode\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** One workflow step on a no-code record: its version (a stale screen is refused) and a note for a decision. */
class StepRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'base_version' => ['required', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }
}
