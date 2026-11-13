<?php

namespace Modules\EducationLectures\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * Giving or changing homework. The section and subject are fixed once
 * given; who may give it and the subject being taught there are checked by
 * Homeworks. The due day is never before the day it is given.
 */
class HomeworkRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');

        return [
            'section_id' => [$creating ? 'required' : 'prohibited', 'string', 'size:26'],
            'subject_id' => [$creating ? 'required' : 'prohibited', 'string', 'size:26'],
            'title' => [$creating ? 'required' : 'sometimes', 'string', 'min:3', 'max:150'],
            'body' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'given_on' => ['sometimes', 'date_format:Y-m-d'],
            'due_on' => [$creating ? 'required' : 'sometimes', 'date_format:Y-m-d'],
            'full_marks' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000'],
            'op_id' => [$creating ? 'nullable' : 'prohibited', 'string', 'max:64'],
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }
}
