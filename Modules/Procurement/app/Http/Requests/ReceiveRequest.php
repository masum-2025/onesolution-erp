<?php

namespace Modules\Procurement\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A delivery against a purchase order (the version seen and an op id, so a
 * phone may send it again): the day, the supplier's delivery note, and per
 * order line what was accepted and rejected (batch and expiry where the
 * item tracks batches).
 */
class ReceiveRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'base_version' => ['required', 'integer', 'min:1'],
            'op_id' => ['required', 'string', 'max:64'],
            'received_on' => ['required', 'date_format:Y-m-d'],
            'delivery_note' => ['sometimes', 'nullable', 'string', 'max:80'],
            'lines' => ['required', 'array', 'min:1', 'max:300'],
            'lines.*' => ['array:order_line_id,quantity_milli,rejected_milli,batch_number,expires_on'],
            'lines.*.order_line_id' => ['required', 'string', 'size:26', 'distinct'],
            'lines.*.quantity_milli' => ['required', 'integer', 'min:0', 'max:999999999999'],
            'lines.*.rejected_milli' => ['nullable', 'integer', 'min:0', 'max:999999999999'],
            'lines.*.batch_number' => ['nullable', 'string', 'max:60'],
            'lines.*.expires_on' => ['nullable', 'date_format:Y-m-d'],
        ];
    }
}
