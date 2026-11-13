<?php

namespace Modules\EducationLectures\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * The teacher's check of an answer: marks (up to the full marks, checked
 * by Homeworks) and a comment, or "do it again" (redo, no marks).
 */
class CheckSubmissionRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'marks' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'comment' => ['nullable', 'string', 'max:1000'],
            'redo' => ['sometimes', 'boolean'],
            'base_version' => ['required', 'integer', 'min:1'],
        ];
    }
}
