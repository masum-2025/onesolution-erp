<?php

namespace Modules\FactoryErp\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A packing list's plan (made, previewed, or a draft changed): the order,
 * the method and its plan (solid: lines of a quantity and pieces per
 * carton; ratio: the mix in every carton and how many, or as many as fit;
 * assorted: boxes by hand, each repeated), the box and net grams per
 * piece. On a change without a method only the note changes.
 */
class PackingListRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $preview = str_ends_with($this->path(), '/preview');
        $planned = $creating || $this->has('method');

        return [
            'order_id' => [$creating ? 'required' : 'prohibited', 'string', 'size:26'],
            'method' => [$creating ? 'required' : 'sometimes', 'in:solid,ratio,assorted'],
            'carton_type_id' => [$planned ? 'sometimes' : 'prohibited', 'nullable', 'string', 'size:26'],
            'net_grams_each' => [$planned ? 'sometimes' : 'prohibited', 'integer', 'min:0', 'max:100000'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'lines' => ['required_if:method,solid', 'prohibited_unless:method,solid', 'array', 'min:1', 'max:200'],
            'lines.*.variant_key' => ['required', 'string', 'max:191', 'distinct'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'lines.*.per_carton' => ['required', 'integer', 'min:1', 'max:10000'],
            'ratio' => ['required_if:method,ratio', 'prohibited_unless:method,ratio', 'array', 'min:1', 'max:60'],
            'ratio.*.variant_key' => ['required', 'string', 'max:191', 'distinct'],
            'ratio.*.pieces' => ['required', 'integer', 'min:1', 'max:10000'],
            'cartons' => ['prohibited_unless:method,ratio', 'integer', 'min:1', 'max:5000'],
            'boxes' => ['required_if:method,assorted', 'prohibited_unless:method,assorted', 'array', 'min:1', 'max:300'],
            'boxes.*.count' => ['required', 'integer', 'min:1', 'max:5000'],
            'boxes.*.lines' => ['required', 'array', 'min:1', 'max:60'],
            'boxes.*.lines.*.variant_key' => ['required', 'string', 'max:191'],
            'boxes.*.lines.*.pieces' => ['required', 'integer', 'min:1', 'max:10000'],
            'op_id' => [$creating && ! $preview ? 'nullable' : 'prohibited', 'string', 'max:64'],
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }
}
