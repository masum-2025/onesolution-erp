<?php

namespace Modules\DealerSales\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A delivery against an order: the order's version seen, the day (not later
 * than today), and the quantity of each order line to send (left out = all
 * still owed). The op_id makes sending twice one delivery.
 */
class DeliveryRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'base_version' => ['required', 'integer', 'min:1'],
            'op_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9:_-]+$/'],
            'delivered_on' => ['sometimes', 'date_format:Y-m-d'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'lines' => ['sometimes', 'array', 'min:1', 'max:500'],
            'lines.*' => ['array:order_line_id,quantity_milli'],
            'lines.*.order_line_id' => ['required', 'string', 'size:26', 'distinct'],
            'lines.*.quantity_milli' => ['required', 'integer', 'min:0', 'max:'.OrderRequest::MAX_MILLI],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [];
    }
}
