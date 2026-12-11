<?php

namespace App\Platform\Demo\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** SHOW-5h: the demo login, optionally as one of the demo's people (an id from its own list, nothing else). */
class EnterDemoRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            '_token' => ['sometimes', 'string'],
            'person' => ['sometimes', 'nullable', 'string', 'ulid'],
        ];
    }
}
