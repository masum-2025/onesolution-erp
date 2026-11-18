<?php

namespace Modules\FactoryErp\Http\Requests;

use App\Platform\Localization\LanguageRegistry;
use App\Platform\Support\Http\StrictFormRequest;
use Modules\FactoryErp\Support\VariantKey;

/**
 * An attribute set: code (unique in the company), name in each language,
 * and its attributes in order (at most three), each a code, a name and
 * values to pick from. Switched off with is_active.
 */
class AttributeSetRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $locales = implode(',', LanguageRegistry::codes());

        return [
            'code' => [$creating ? 'required' : 'sometimes', 'string', 'regex:/^[A-Za-z0-9\-_]{1,30}$/'],
            'name' => [$creating ? 'required' : 'sometimes', 'array:'.$locales],
            'name.en' => [$creating ? 'required' : 'sometimes', 'string', 'min:2', 'max:80'],
            'name.*' => ['nullable', 'string', 'max:80'],
            'attributes' => [$creating ? 'present' : 'sometimes', 'array', 'max:'.VariantKey::MAX_ATTRIBUTES],
            'attributes.*.code' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,19}$/'],
            'attributes.*.name' => ['required', 'array:'.$locales],
            'attributes.*.name.en' => ['required', 'string', 'min:1', 'max:40'],
            'attributes.*.name.*' => ['nullable', 'string', 'max:40'],
            'attributes.*.suggestions' => ['sometimes', 'array', 'max:60'],
            'attributes.*.suggestions.*' => ['string', 'max:40', 'not_regex:/\|/'],
            'is_active' => [$creating ? 'prohibited' : 'sometimes', 'boolean'],
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }
}
