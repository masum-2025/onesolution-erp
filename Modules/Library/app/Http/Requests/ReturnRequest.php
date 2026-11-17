<?php

namespace Modules\Library\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** Taking a copy back: how it came back and, when damaged, a charge. */
class ReturnRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'copy' => ['required', 'string', 'max:50'],
            'condition' => ['sometimes', 'in:good,damaged'],
            'damage_minor' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'op_id' => ['sometimes', 'nullable', 'ulid'],
        ];
    }
}
