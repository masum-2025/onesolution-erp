<?php

namespace Modules\TradeSchemes\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * DL-5a-1: a claim on a flash offer: how much (thousandths) and an op_id so
 * a claim sent twice (slow network) is made once. Staff name the dealer;
 * in the portal the dealer is the portal record (?record=) the member is
 * linked to, never one from the body.
 */
class FlashClaimRequest extends StrictFormRequest
{
    public const MAX = 999_999_999_999;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $portal = $this->is('api/portal/*');

        return [
            'dealer_id' => [$portal ? 'prohibited' : 'required', 'string', 'size:26'],
            'record' => [$portal ? 'required' : 'prohibited', 'string', 'size:26'],
            'quantity_milli' => ['required', 'integer', 'min:1', 'max:'.self::MAX],
            'op_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9:_-]+$/'],
        ];
    }
}
