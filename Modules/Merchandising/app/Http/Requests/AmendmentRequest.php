<?php

namespace Modules\Merchandising\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A buyer's change to an order (the order's version seen, the reason, and
 * any of ship date, price, currency, PO number, pieces per variant), or a
 * decision on it (its version; a reason to reject).
 */
class AmendmentRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $step = $this->route('step');
        if ($step !== null) {
            return [
                'base_version' => ['required', 'integer', 'min:1'],
                'reason' => [$step === 'reject' ? 'required' : 'prohibited', 'string', 'min:3', 'max:500'],
            ];
        }

        return [
            'base_version' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'ship_on' => ['sometimes', 'date_format:Y-m-d'],
            'unit_price_minor' => ['sometimes', 'integer', 'min:0', 'max:100000000000'],
            'currency' => ['sometimes', 'string', 'regex:/^[A-Z]{3}$/'],
            'po_number' => ['sometimes', 'nullable', 'string', 'max:60'],
            'op_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'lines' => ['sometimes', 'array', 'min:1', 'max:1200'],
            ...ConvertRequest::lineRules(),
        ];
    }
}
