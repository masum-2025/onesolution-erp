<?php

namespace Modules\ProductDev\Http\Requests;

use App\Platform\Localization\LanguageRegistry;
use App\Platform\Support\Http\StrictFormRequest;

/**
 * A sample type or a cost component: code (unique in the company), name in
 * each language, order in lists, switched on or off; a component also its
 * kind (material, fixed, percent), given once when it is made.
 */
class LibraryRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $locales = implode(',', LanguageRegistry::codes());
        $component = $this->route('component') !== null || str_ends_with($this->path(), 'cost-components');

        return [
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
            'code' => [$creating ? 'required' : 'sometimes', 'string', 'regex:/^[a-z][a-z0-9_]{0,29}$/'],
            'name' => [$creating ? 'required' : 'sometimes', 'array:'.$locales],
            'name.en' => [$creating ? 'required' : 'sometimes', 'string', 'min:2', 'max:80'],
            'name.*' => ['nullable', 'string', 'max:80'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
            'is_active' => ['sometimes', 'boolean'],
            'kind' => [$creating && $component ? 'required' : 'prohibited', 'in:material,fixed,percent'],
        ];
    }
}
