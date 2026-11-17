<?php

namespace Modules\LessonPlans\Http\Requests;

use App\Platform\Support\Digits;
use App\Platform\Support\Http\StrictFormRequest;

/** A topic's planned days in a section (both empty: no plan). base_version 0 before its first change. */
class DatesRequest extends StrictFormRequest
{
    /** Days typed with Bangla digits read as 0-9 before the checks. */
    protected function prepareForValidation(): void
    {
        foreach (['planned_start', 'planned_end'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => Digits::latin($this->input($field))]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'section_id' => ['required', 'string', 'size:26'],
            'planned_start' => ['nullable', 'date_format:Y-m-d', 'required_with:planned_end'],
            'planned_end' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:planned_start'],
            'base_version' => ['required', 'integer', 'min:0'],
        ];
    }
}
