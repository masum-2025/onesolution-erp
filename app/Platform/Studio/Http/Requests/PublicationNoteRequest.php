<?php

namespace App\Platform\Studio\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** VB-5a: rejecting or retiring a version always says why. */
class PublicationNoteRequest extends StrictFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'note' => ['required', 'string', 'min:3', 'max:500'],
        ];
    }
}
