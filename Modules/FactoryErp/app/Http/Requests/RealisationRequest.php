<?php

namespace Modules\FactoryErp\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * Money the bank paid for an accepted export document set, in the set's
 * currency: paid, short (with why), bank charges, the BTB L/Cs paid out of
 * it, the rate when not the company's currency, op_id against double entry.
 * Retention and net are worked out by the server.
 */
class RealisationRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $money = ['integer', 'max:999999999999'];

        return [
            'received_on' => ['required', 'date_format:Y-m-d'],
            'amount_minor' => ['required', ...$money, 'min:1'],
            'short_minor' => ['sometimes', ...$money, 'min:0'],
            'short_reason' => ['nullable', 'string', 'max:300'],
            'bank_charges_minor' => ['sometimes', ...$money, 'min:0'],
            'exchange_rate' => ['nullable', 'string', 'max:20'],
            'btbs' => ['sometimes', 'array', 'max:20'],
            'btbs.*.btb_lc_id' => ['required', 'string', 'size:26'],
            'btbs.*.amount_minor' => ['required', ...$money, 'min:1'],
            'bank_ref' => ['nullable', 'string', 'max:60'],
            'note' => ['nullable', 'string', 'max:500'],
            'op_id' => ['required', 'string', 'min:8', 'max:64'],
        ];
    }
}
