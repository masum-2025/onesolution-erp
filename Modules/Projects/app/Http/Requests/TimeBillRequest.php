<?php

namespace Modules\Projects\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** Billing approved billable time (PJ-6): the invoice day, a tax code, and the entries (none: all not billed yet). */
class TimeBillRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'issue_date' => ['required', 'date_format:Y-m-d'],
            'tax_code_id' => ['nullable', 'string', 'size:26'],
            'entry_ids' => ['nullable', 'array', 'min:1', 'max:1000'],
            'entry_ids.*' => ['required', 'string', 'size:26', 'distinct'],
        ];
    }
}
