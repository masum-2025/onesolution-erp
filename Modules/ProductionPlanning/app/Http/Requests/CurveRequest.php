<?php

namespace Modules\ProductionPlanning\Http\Requests;

use App\Platform\Localization\LanguageRegistry;
use App\Platform\Support\Http\StrictFormRequest;

/**
 * A learning curve: a code (lowercase), its name in each language, percent
 * of full speed for working day 1, 2, … (up to 30 days, 1–100 each), order
 * in lists, switched on or off.
 */
class CurveRequest extends StrictFormRequest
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
            'code' => [$creating ? 'required' : 'sometimes', 'string', 'regex:/^[a-z][a-z0-9_]{0,29}$/'],
            'name' => [$creating ? 'required' : 'sometimes', 'array:'.$locales],
            'name.en' => [$creating ? 'required' : 'sometimes', 'string', 'min:2', 'max:80'],
            'name.*' => ['nullable', 'string', 'max:80'],
            'steps' => [$creating ? 'required' : 'sometimes', 'array', 'list', 'min:1', 'max:30'],
            'steps.*' => ['integer', 'min:1', 'max:100'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:9999'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
