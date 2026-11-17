<?php

namespace Modules\Library\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** Lending a copy: the copy's accession number or barcode, the member's card (or id), an optional due date. */
class IssueRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'copy' => ['required', 'string', 'max:50'],
            'member' => ['required', 'string', 'max:30'],
            'due_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'op_id' => ['sometimes', 'nullable', 'ulid'],
        ];
    }
}
