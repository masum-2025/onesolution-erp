<?php

namespace Modules\Merchandising\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * An inquiry (buyer, style, pieces, target price and ship date, who handles
 * it), changed while open or quoted (the version seen), or lost (the
 * reason) or cancelled.
 */
class InquiryRequest extends StrictFormRequest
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
                'reason' => [$step === 'lose' ? 'required' : 'prohibited', 'string', 'min:3', 'max:500'],
            ];
        }
        $creating = $this->isMethod('post');
        $required = $creating ? 'required' : 'sometimes';

        return [
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
            'unit_id' => [$creating ? 'sometimes' : 'prohibited', 'nullable', 'string', 'size:26'],
            'buyer_id' => [$creating ? 'required' : 'prohibited', 'string', 'size:26'],
            'style_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'title' => [$required, 'string', 'min:2', 'max:150'],
            'season' => ['sometimes', 'nullable', 'string', 'max:40'],
            'quantity' => [$required, 'integer', 'min:1', 'max:100000000'],
            'currency_code' => ['sometimes', 'string', 'regex:/^[A-Z]{3}$/'],
            'target_price_minor' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000000'],
            'target_ship_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'received_on' => [$creating ? 'sometimes' : 'prohibited', 'date_format:Y-m-d'],
            'merchandiser_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'op_id' => [$creating ? 'sometimes' : 'prohibited', 'nullable', 'string', 'max:64'],
        ];
    }
}
