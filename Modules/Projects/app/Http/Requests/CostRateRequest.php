<?php

namespace Modules\Projects\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** What one hour of a person costs the company from a day on (PJ-7), in minor units of its currency. */
class CostRateRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'user_id' => ['required', 'string', 'size:26'],
            'valid_from' => ['required', 'date_format:Y-m-d'],
            'rate_minor' => ['required', 'integer', 'min:1', 'max:999999999999'],
        ];
    }
}
