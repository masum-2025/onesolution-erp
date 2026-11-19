<?php

namespace Modules\FactoryErp\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * What happens to an inspected lot: accept, reject, hold or use with
 * deviation. Rejecting, holding or using with deviation keeps a reason.
 */
class IncomingDecisionRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'base_version' => ['required', 'integer', 'min:1'],
            'decision' => ['required', 'in:accept,reject,hold,deviation'],
            'note' => [$this->input('decision') === 'accept' ? 'nullable' : 'required', 'string', 'min:3', 'max:300'],
        ];
    }
}
