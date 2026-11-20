<?php

namespace Modules\FactoryErp\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A box the company packs in: code, name, outer size in mm, empty weight in grams, at most how many pieces.
 */
class CartonTypeRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $need = $creating ? 'required' : 'sometimes';

        return [
            'code' => [$need, 'string', 'regex:/^[A-Za-z0-9-]{1,20}$/'],
            'name' => [$need, 'string', 'min:2', 'max:80'],
            'length_mm' => [$need, 'integer', 'min:1', 'max:5000'],
            'width_mm' => [$need, 'integer', 'min:1', 'max:5000'],
            'height_mm' => [$need, 'integer', 'min:1', 'max:5000'],
            'tare_grams' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'max_pieces' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000'],
            'is_active' => ['sometimes', 'boolean'],
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }
}
