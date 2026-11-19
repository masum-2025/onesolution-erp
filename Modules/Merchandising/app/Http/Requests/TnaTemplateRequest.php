<?php

namespace Modules\Merchandising\Http\Requests;

use App\Platform\Localization\LanguageRegistry;
use App\Platform\Support\Http\StrictFormRequest;

/**
 * A TNA template: code (unique in the company), name in each language, and
 * its milestones in order, each a code, a name, the date it counts from
 * (ship date or order date), the days (negative = before), a department and
 * whether it is critical. Switched off with is_active.
 */
class TnaTemplateRequest extends StrictFormRequest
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
            'code' => [$creating ? 'required' : 'sometimes', 'string', 'regex:/^[A-Za-z0-9\-_]{1,30}$/'],
            'name' => [$creating ? 'required' : 'sometimes', 'array:'.$locales],
            'name.en' => [$creating ? 'required' : 'sometimes', 'string', 'min:2', 'max:80'],
            'name.*' => ['nullable', 'string', 'max:80'],
            'is_active' => ['sometimes', 'boolean'],
            'tasks' => [$creating ? 'required' : 'sometimes', 'array', 'min:1', 'max:60'],
            'tasks.*' => ['array:code,name,anchor,offset_days,department,is_critical'],
            'tasks.*.code' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,29}$/'],
            'tasks.*.name' => ['required', 'array:'.$locales],
            'tasks.*.name.en' => ['required', 'string', 'min:2', 'max:80'],
            'tasks.*.name.*' => ['nullable', 'string', 'max:80'],
            'tasks.*.anchor' => ['required', 'in:ship_on,order_on'],
            'tasks.*.offset_days' => ['required', 'integer', 'min:-365', 'max:365'],
            'tasks.*.department' => ['nullable', 'string', 'max:60'],
            'tasks.*.is_critical' => ['sometimes', 'boolean'],
        ];
    }
}
