<?php

namespace Modules\Projects\Http\Requests;

use App\Platform\Localization\LanguageRegistry;
use App\Platform\Support\Http\StrictFormRequest;

/**
 * "Save this project as a template" (PJ-4): the new template's name per
 * language. "Keep this task in a template": the template and the version seen.
 */
class SaveAsTemplateRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        if ($this->route('task') !== null) {
            return [
                'template_id' => ['required', 'string', 'size:26'],
                'base_version' => ['required', 'integer', 'min:1'],
            ];
        }

        return [
            'name' => ['required', 'array:'.implode(',', LanguageRegistry::codes())],
            'name.en' => ['required', 'string', 'max:120'],
            'name.*' => ['nullable', 'string', 'max:120'],
        ];
    }
}
