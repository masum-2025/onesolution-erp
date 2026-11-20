<?php

namespace Modules\FactoryErp\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * Asking for an amendment of a master or BTB L/C: the new terms (only those
 * that change; which ones a kind has is checked by the service), the reason,
 * and the tick that accepts going over the BTB limit where allowed.
 */
class LcAmendmentRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'changes' => ['required', 'array', 'min:1'],
            'changes.amount_minor' => ['sometimes', 'integer', 'min:1', 'max:100000000000000'],
            'changes.tolerance_bp' => ['sometimes', 'integer', 'min:0', 'max:2000'],
            'changes.latest_ship_on' => ['sometimes', 'date_format:Y-m-d'],
            'changes.expires_on' => ['sometimes', 'date_format:Y-m-d'],
            'changes.partial_allowed' => ['sometimes', 'boolean'],
            'changes.transshipment_allowed' => ['sometimes', 'boolean'],
            'changes.port_loading' => ['sometimes', 'nullable', 'string', 'max:100'],
            'changes.port_discharge' => ['sometimes', 'nullable', 'string', 'max:100'],
            'changes.payment_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'changes.usance_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'accept_over_limit' => ['sometimes', 'boolean'],
        ];
    }
}
