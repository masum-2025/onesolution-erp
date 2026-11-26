<?php

namespace Modules\DealerSales\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;
use Illuminate\Validation\Rule;
use Modules\DealerSales\Models\SalesReturn;

/**
 * Goods back from a delivery: return (back into stock) or damage (a claim),
 * why, and the quantity of each delivery line (each once).
 */
class ReturnRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'op_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9:_-]+$/'],
            'kind' => ['required', Rule::in(SalesReturn::KINDS)],
            'reason' => ['required', 'string', 'min:3', 'max:300'],
            'lines' => ['required', 'array', 'min:1', 'max:500'],
            'lines.*' => ['array:delivery_line_id,quantity_milli'],
            'lines.*.delivery_line_id' => ['required', 'string', 'size:26', 'distinct'],
            'lines.*.quantity_milli' => ['required', 'integer', 'min:1', 'max:'.OrderRequest::MAX_MILLI],
        ];
    }
}
