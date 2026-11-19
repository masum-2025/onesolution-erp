<?php

namespace Modules\Procurement\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A supplier's quote for a request for quotation (the version seen): the
 * vendor, their reference, validity, lead time and a price for every line
 * (prices keyed by the request's line id).
 */
class QuoteRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'base_version' => ['required', 'integer', 'min:1'],
            'party_id' => ['required', 'string', 'size:26'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:80'],
            'valid_until' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'lead_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:3650'],
            'prices' => ['required', 'array', 'min:1', 'max:300'],
            'prices.*' => ['integer', 'min:0', 'max:999999999999'],
        ];
    }
}
