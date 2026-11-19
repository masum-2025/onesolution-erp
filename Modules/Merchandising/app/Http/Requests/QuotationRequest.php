<?php

namespace Modules\Merchandising\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A quotation: the price per piece in its currency, pieces, delivery term,
 * payment terms and validity; a new revision of a sent or rejected one
 * (the same fields, the old ones kept where left out); or a step (the
 * version seen; a reason to give it back, or the buyer's reason for no).
 */
class QuotationRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $step = $this->route('step');
        if ($step !== null && $step !== 'revise') {
            return [
                'base_version' => ['required', 'integer', 'min:1'],
                'reason' => [in_array($step, ['return', 'reject'], true) ? 'required' : 'prohibited', 'string', 'min:3', 'max:500'],
            ];
        }
        $first = $this->isMethod('post') && $step === null;

        return [
            'base_version' => [$first ? 'prohibited' : 'required', 'integer', 'min:1'],
            'unit_price_minor' => [$first ? 'required' : 'sometimes', 'integer', 'min:1', 'max:100000000000'],
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:100000000'],
            'currency_code' => ['sometimes', 'string', 'regex:/^[A-Z]{3}$/'],
            'incoterm' => ['sometimes', 'string', 'regex:/^[A-Z]{3}$/'],
            'payment_terms' => ['sometimes', 'nullable', 'string', 'max:200'],
            'valid_until' => ['sometimes', 'date_format:Y-m-d'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }
}
