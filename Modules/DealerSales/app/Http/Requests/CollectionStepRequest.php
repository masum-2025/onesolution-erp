<?php

namespace Modules\DealerSales\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** A step of a cheque's life: the version seen, the day (default today) and a note (a reason for bounce and cancel). */
class CollectionStepRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'base_version' => ['required', 'integer', 'min:1'],
            'on' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:300'],
        ];
    }
}
