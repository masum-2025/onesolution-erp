<?php

namespace Modules\EducationLectures\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * Scheduling or changing a live class: the institution's local day and
 * clock times, and a plain meeting link (its site is checked against the
 * rules by LiveClasses). The section and subject are fixed once scheduled.
 */
class LiveClassRequest extends StrictFormRequest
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
            'class_on' => [$creating ? 'required' : 'sometimes', 'date_format:Y-m-d'],
            'starts' => [$creating ? 'required' : 'sometimes', 'date_format:H:i'],
            'ends' => [$creating ? 'required' : 'sometimes', 'date_format:H:i'],
            'join_url' => [$creating ? 'required' : 'sometimes', 'string', 'max:500', 'url:https'],
            'meeting_code' => ['sometimes', 'nullable', 'string', 'max:100'],
            'passcode' => ['sometimes', 'nullable', 'string', 'max:100'],
            'note' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'op_id' => [$creating ? 'nullable' : 'prohibited', 'string', 'max:64'],
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }
}
