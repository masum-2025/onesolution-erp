<?php

namespace Modules\DealerSales\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;
use Modules\DealerSales\Models\Deposit;

/**
 * A security deposit entry: received, refunded or forfeited, the amount
 * (more than zero, in the company's currency), the day (not later than
 * today), how it was paid and a reference. Offline safe by op_id. Undoing
 * one only needs a reason.
 */
class DepositRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        if ($this->route('deposit') !== null) {
            return ['reason' => ['required', 'string', 'min:3', 'max:300']];
        }

        return [
            'kind' => ['required', 'in:'.implode(',', Deposit::KINDS)],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:'.PriceListRequest::MAX_MINOR],
            'method' => [$this->input('kind') === 'forfeited' ? 'nullable' : 'required', 'in:'.implode(',', Deposit::METHODS)],
            'reference' => ['nullable', 'string', 'max:100'],
            'entry_on' => ['required', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:300'],
            'op_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9:_-]+$/'],
        ];
    }
}
