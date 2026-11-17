<?php

namespace Modules\LessonPlans\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** Starting a syllabus (a session, class and subject; optionally a copy of another) or changing its note. */
class SyllabusRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');

        return [
            // The open session when left out.
            'session_id' => [$creating ? 'nullable' : 'prohibited', 'string', 'size:26'],
            'level_id' => [$creating ? 'required' : 'prohibited', 'string', 'size:26'],
            'subject_id' => [$creating ? 'required' : 'prohibited', 'string', 'size:26'],
            'copy_from_id' => [$creating ? 'nullable' : 'prohibited', 'string', 'size:26'],
            'note' => ['nullable', 'string', 'max:2000'],
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }
}
