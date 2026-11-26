<?php

namespace Modules\DealerNetwork\Http\Requests;

use App\Platform\Localization\LanguageRegistry;
use App\Platform\Support\Http\StrictFormRequest;

/**
 * A sales territory: its level (when made), the territory one level up
 * (none at the top), a code (letters, digits, dashes), its name in each
 * language, on or off. Moving keeps the level.
 */
class TerritoryRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $locales = implode(',', LanguageRegistry::codes());

        return [
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
            'level_id' => [$creating ? 'required' : 'prohibited', 'string', 'size:26'],
            'parent_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'code' => [$creating ? 'required' : 'sometimes', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9-]{0,29}$/'],
            'name' => [$creating ? 'required' : 'sometimes', 'array:'.$locales],
            'name.en' => [$creating ? 'required' : 'sometimes', 'string', 'min:2', 'max:80'],
            'name.*' => ['nullable', 'string', 'max:80'],
            'is_active' => [$creating ? 'prohibited' : 'sometimes', 'boolean'],
        ];
    }
}
