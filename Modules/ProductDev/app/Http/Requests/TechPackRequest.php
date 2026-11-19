<?php

namespace Modules\ProductDev\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A tech pack version: its spec sheet (the unit of measure and up to 100
 * measurement points, each a code, a name, a tolerance and a value per
 * size) and a note; a new version may name the unit it belongs to and an
 * op id. A step (release) needs only the version seen.
 */
class TechPackRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        if ($this->route('techPack') !== null && $this->isMethod('post')) {
            return ['base_version' => ['required', 'integer', 'min:1']];
        }
        $creating = $this->isMethod('post');

        return [
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
            'unit_id' => [$creating ? 'sometimes' : 'prohibited', 'string', 'size:26'],
            'op_id' => [$creating ? 'sometimes' : 'prohibited', 'nullable', 'string', 'max:64'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'specs' => ['sometimes', 'nullable', 'array:unit,points'],
            'specs.unit' => ['required_with:specs', 'in:cm,mm,inch'],
            'specs.points' => ['required_with:specs', 'array', 'max:100'],
            'specs.points.*' => ['array:code,name,tolerance,values'],
            'specs.points.*.code' => ['required', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9_\-]{0,19}$/', 'distinct'],
            'specs.points.*.name' => ['required', 'string', 'max:80'],
            'specs.points.*.tolerance' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'specs.points.*.values' => ['present', 'array', 'max:60'],
            'specs.points.*.values.*' => ['nullable', 'numeric', 'min:0', 'max:100000'],
        ];
    }
}
