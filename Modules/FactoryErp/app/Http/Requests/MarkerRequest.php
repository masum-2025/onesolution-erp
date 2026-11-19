<?php

namespace Modules\FactoryErp\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A marker of an order: code (M1, M2… when left out), the material item
 * (from the style's bill of materials), length and width in thousandths of
 * its unit, efficiency in basis points, pieces per ply of each variant
 * ({"variant": {"size": "M", "color": "Navy"}, "ratio": 2}), a note.
 */
class MarkerRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');

        return [
            'code' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9\-\.\/]{1,30}$/'],
            'item_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'length_milli' => [$creating ? 'required' : 'sometimes', 'integer', 'min:1', 'max:100000000'],
            'width_milli' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000000'],
            'efficiency_bp' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10000'],
            'ratios' => [$creating ? 'required' : 'sometimes', 'array', 'min:1', 'max:300'],
            'ratios.*.variant' => ['sometimes', 'array', 'max:3'],
            'ratios.*.variant.*' => ['required', 'string', 'max:40'],
            'ratios.*.ratio' => ['required', 'integer', 'min:0', 'max:100'],
            'note' => ['sometimes', 'nullable', 'string', 'max:300'],
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }
}
