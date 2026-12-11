<?php

namespace App\Platform\Demo\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** SHOW-5f: which of the partner's own clients becomes a demo (the partner comes from the context, never from here). */
class ChooseDemoRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['organization_id' => ['required', 'string', 'ulid']];
    }
}
