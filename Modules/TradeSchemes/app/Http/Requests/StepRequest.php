<?php

namespace Modules\TradeSchemes\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** A step of a scheme or a budget: the version seen and, where needed, why. */
class StepRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'base_version' => ['required', 'integer', 'min:1'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:300'],
        ];
    }
}
