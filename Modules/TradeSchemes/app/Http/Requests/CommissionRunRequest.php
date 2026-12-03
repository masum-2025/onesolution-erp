<?php

namespace Modules\TradeSchemes\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** DL-4a-2: a commission run of a plan: the finished period (a target's plan takes the target's). */
class CommissionRunRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'plan_id' => ['required', 'string', 'size:26'],
            'period_from' => ['nullable', 'date_format:Y-m-d'],
            'period_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:period_from'],
            'op_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9:_-]+$/'],
        ];
    }
}
