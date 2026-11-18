<?php

namespace Modules\FactoryErp\Http\Requests;

use App\Platform\Localization\LanguageRegistry;
use App\Platform\Support\Http\StrictFormRequest;
use Modules\FactoryErp\Models\Term;

/**
 * The words the factory screens use, by key (style, buyer, order, line), in
 * each language; null takes a word back to the standard one.
 */
class TermsRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $locales = implode(',', LanguageRegistry::codes());
        $rules = [];
        foreach (Term::KEYS as $key) {
            $rules[$key] = ['sometimes', 'nullable', 'array:'.$locales];
            $rules["{$key}.en"] = ['required_with:'.$key, 'string', 'min:2', 'max:40'];
            $rules["{$key}.*"] = ['nullable', 'string', 'max:40'];
        }

        return $rules;
    }
}
