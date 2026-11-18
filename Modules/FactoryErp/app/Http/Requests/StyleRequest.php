<?php

namespace Modules\FactoryErp\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * Making or changing a style: the buyer (a CRM buyer), style number, name,
 * kind of product, attribute set and stage template, the values of each
 * attribute in order ({"size": ["S", "M"], "color": ["Navy"]}), a note and
 * own fields. Values never hold "|" (it joins them in variant keys). Taking
 * out a value an order uses is checked by Styles.
 */
class StyleRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');

        return [
            'buyer_id' => [$creating ? 'required' : 'sometimes', 'string', 'size:26'],
            'code' => [$creating ? 'required' : 'sometimes', 'string', 'min:1', 'max:40'],
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'min:2', 'max:150'],
            'product_type' => ['sometimes', 'nullable', 'string', 'max:40'],
            'attribute_set_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'stage_template_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'variant_values' => ['sometimes', 'array', 'max:3'],
            'variant_values.*' => ['array', 'min:1', 'max:60'],
            'variant_values.*.*' => ['required', 'string', 'max:40', 'not_regex:/\|/'],
            'finished_item_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'extra' => ['sometimes', 'array'],
            'is_active' => [$creating ? 'prohibited' : 'sometimes', 'boolean'],
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }
}
