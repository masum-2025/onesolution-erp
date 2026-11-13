<?php

namespace Modules\EducationLectures\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * Who was at a live class: present or absent per student of the section
 * (checked by LiveClasses). Setting the same marks again is harmless, so a
 * list resent from an offline queue changes nothing.
 */
class LiveAttendanceRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'marks' => ['required', 'array', 'min:1', 'max:500'],
            'marks.*.student_id' => ['required', 'string', 'size:26', 'distinct'],
            'marks.*.status' => ['required', 'in:present,absent'],
            'op_id' => ['nullable', 'string', 'max:64'],
        ];
    }
}
