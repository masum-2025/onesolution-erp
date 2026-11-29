<?php

namespace Modules\NoCode\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** A paper added to a no-code record: the file (type and size checked by Runtime\Files) and an optional title. */
class FileRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file'],
            'title' => ['nullable', 'string', 'max:150'],
        ];
    }
}
