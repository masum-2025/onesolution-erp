<?php

namespace Modules\FactoryErp\Http\Requests;

use App\Platform\Localization\LanguageRegistry;
use App\Platform\Support\Http\StrictFormRequest;
use Modules\FactoryErp\Models\Stage;

/**
 * A stage template: code (unique in the company), name in each language,
 * and its stages in order, each a code, a name, the existing step that
 * reports into it (at most once per template) and whether QC checks there.
 * Switched off with is_active.
 */
class StageTemplateRequest extends StrictFormRequest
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
            'stages' => [$creating ? 'required' : 'sometimes', 'array', 'min:1', 'max:20'],
            'stages.*.code' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,19}$/'],
            'stages.*.name' => ['required', 'array:'.$locales],
            'stages.*.name.en' => ['required', 'string', 'min:2', 'max:60'],
            'stages.*.name.*' => ['nullable', 'string', 'max:60'],
            'stages.*.counts_as' => ['nullable', 'in:'.implode(',', Stage::COUNTS_AS)],
            'stages.*.is_qc_point' => ['sometimes', 'boolean'],
            'is_active' => [$creating ? 'prohibited' : 'sometimes', 'boolean'],
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }
}
