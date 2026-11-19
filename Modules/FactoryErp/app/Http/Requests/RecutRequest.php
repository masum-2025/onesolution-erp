<?php

namespace Modules\FactoryErp\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * Damaged pieces of a bundle cut again: how many (at most the bundle), why,
 * the day (today when left out, never later); op_id for a tap sent twice.
 */
class RecutRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'reason' => ['required', 'string', 'min:3', 'max:300'],
            'cut_on' => ['sometimes', 'date_format:Y-m-d'],
            'op_id' => ['nullable', 'string', 'max:64'],
        ];
    }
}
