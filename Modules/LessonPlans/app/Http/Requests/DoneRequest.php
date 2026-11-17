<?php

namespace Modules\LessonPlans\Http\Requests;

use App\Platform\Support\Digits;
use App\Platform\Support\Http\StrictFormRequest;

/** A topic taught in a section: the day (today when left out), a note, the lecture or homework it links to. */
class DoneRequest extends StrictFormRequest
{
    /** Days typed with Bangla digits read as 0-9 before the checks. */
    protected function prepareForValidation(): void
    {
        foreach (['done_on'] as $field) {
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
            'done_on' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:1000'],
            'lecture_id' => ['nullable', 'string', 'size:26'],
            'homework_id' => ['nullable', 'string', 'size:26'],
            'op_id' => ['nullable', 'string', 'max:64'],
            'base_version' => ['required', 'integer', 'min:0'],
        ];
    }
}
