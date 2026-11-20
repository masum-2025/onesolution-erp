<?php

namespace Modules\FactoryErp\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * Adding a permit to an L/C (UD, UP …): its type (one the company uses,
 * checked by the service), number, date, value (minor units, the L/C's
 * currency), a note and a scan (PDF, JPG, PNG; size by rule).
 */
class LcPermitRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', 'string', 'max:30'],
            'number' => ['required', 'string', 'min:1', 'max:60'],
            'issued_on' => ['required', 'date_format:Y-m-d'],
            'value_minor' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000000000'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            // Kind and size are checked against the rules by the service.
            'file' => ['sometimes', 'nullable', 'file', 'max:20480'],
        ];
    }
}
