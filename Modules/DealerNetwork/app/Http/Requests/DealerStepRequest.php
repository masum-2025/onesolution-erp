<?php

namespace Modules\DealerNetwork\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** A step of a dealer's life: the version seen and, to send back, suspend or close, a reason. */
class DealerStepRequest extends StrictFormRequest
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
