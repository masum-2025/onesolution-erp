<?php

namespace Modules\DealerSales\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;
use Illuminate\Validation\Rule;
use Modules\DealerSales\Models\DealerCollection;

/**
 * Money collected from a dealer (DL-3a-1): the dealer, how it was paid, the
 * amount (more than zero, in the company's currency), the day (not later
 * than today). A cheque needs its bank, number and date; a wallet payment
 * its provider and transaction id; a bank deposit its slip number. Offline
 * safe by op_id.
 */
class CollectionRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'dealer_id' => ['required', 'string', 'size:26'],
            'method' => ['required', Rule::in(DealerCollection::METHODS)],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:'.PriceListRequest::MAX_MINOR],
            'collected_on' => ['required', 'date_format:Y-m-d'],
            'reference' => ['required_if:method,mfs,bank_deposit', 'nullable', 'string', 'max:100'],
            'bank_name' => ['required_if:method,cheque', 'nullable', 'string', 'max:100'],
            'cheque_no' => ['required_if:method,cheque', 'nullable', 'string', 'max:40'],
            'cheque_date' => ['required_if:method,cheque', 'nullable', 'date_format:Y-m-d'],
            'mfs_provider' => ['required_if:method,mfs', 'nullable', 'string', 'max:30'],
            'note' => ['nullable', 'string', 'max:300'],
            'op_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9:_-]+$/'],
        ];
    }
}
