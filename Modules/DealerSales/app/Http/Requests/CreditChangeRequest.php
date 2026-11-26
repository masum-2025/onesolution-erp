<?php

namespace Modules\DealerSales\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;
use Modules\DealerSales\Models\CreditRequest;

/**
 * A change of a dealer's credit: new terms (limit and / or credit days),
 * putting on hold, or lifting a hold; always with a reason (the dealer and
 * the approver read it). Offline safe by op_id.
 */
class CreditChangeRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $terms = $this->input('kind') === 'terms';

        return [
            'kind' => ['required', 'in:'.implode(',', CreditRequest::KINDS)],
            'new_limit_minor' => [$terms ? 'required_without:new_credit_days' : 'prohibited', 'integer', 'min:0', 'max:'.PriceListRequest::MAX_MINOR],
            'new_credit_days' => [$terms ? 'required_without:new_limit_minor' : 'prohibited', 'integer', 'min:0', 'max:365'],
            'reason' => ['required', 'string', 'min:3', 'max:300'],
            'op_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9:_-]+$/'],
        ];
    }
}
