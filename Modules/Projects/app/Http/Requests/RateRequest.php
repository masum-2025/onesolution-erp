<?php

namespace Modules\Projects\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** The project's price of one billable hour (PJ-6), in minor units of the company's currency; empty: none. */
class RateRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'base_version' => ['required', 'integer', 'min:1'],
            'hourly_rate_minor' => ['present', 'nullable', 'integer', 'min:0', 'max:999999999999'],
        ];
    }
}
