<?php

namespace Modules\DealerSales\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** A step of a price list or credit request: the version seen and, to send back or archive, a reason or note. */
class StepRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'base_version' => ['required', 'integer', 'min:1'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:300'],
        ];
    }
}
