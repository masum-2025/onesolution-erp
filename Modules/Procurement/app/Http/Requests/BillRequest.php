<?php

namespace Modules\Procurement\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** The supplier's bill for a delivery (the version seen; the bill's date, default the delivery's). */
class BillRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'base_version' => ['required', 'integer', 'min:1'],
            'issue_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ];
    }
}
