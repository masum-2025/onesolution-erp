<?php

namespace Modules\Projects\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** Bill a milestone: the invoice's issue day and, optionally, a VAT code from Accounting. */
class MilestoneBillRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'base_version' => ['required', 'integer', 'min:1'],
            'issue_date' => ['required', 'date_format:Y-m-d'],
            'tax_code_id' => ['nullable', 'string', 'size:26'],
        ];
    }
}
