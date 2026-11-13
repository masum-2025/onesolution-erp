<?php

namespace Modules\OnlineExam\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;
use Modules\OnlineExam\Models\OnlineTest;

/**
 * Setting or changing a test. Times carry their zone (they are kept in
 * UTC); marks are hundredths. Whether the sections are one class, the
 * person teaches the subject there and what a published test may still
 * change are checked by Tests.
 */
class TestRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');

        return [
            'section_ids' => [$creating ? 'required' : 'sometimes', 'array', 'min:1', 'max:50'],
            'section_ids.*' => ['required', 'string', 'size:26'],
            'subject_id' => [$creating ? 'required' : 'sometimes', 'string', 'size:26'],
            'title' => [$creating ? 'required' : 'sometimes', 'string', 'min:3', 'max:150'],
            'note' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'instruction_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'minutes' => ['sometimes', 'integer', 'min:1', 'max:600'],
            'opens_at' => [$creating ? 'required' : 'sometimes', 'date'],
            'closes_at' => [$creating ? 'required' : 'sometimes', 'date'],
            'max_attempts' => ['sometimes', 'integer', 'min:1', 'max:10'],
            'pass_type' => ['sometimes', 'in:percent,marks'],
            'pass_percent' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100'],
            'pass_marks_centi' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000000'],
            'negative_percent' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'shuffle_questions' => ['sometimes', 'boolean'],
            'shuffle_options' => ['sometimes', 'boolean'],
            'question_mode' => ['sometimes', 'in:fixed,random'],
            'draw_easy' => ['sometimes', 'integer', 'min:0', 'max:200'],
            'draw_medium' => ['sometimes', 'integer', 'min:0', 'max:200'],
            'draw_hard' => ['sometimes', 'integer', 'min:0', 'max:200'],
            'marks_each_centi' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000'],
            'show_answers' => ['sometimes', 'in:'.implode(',', OnlineTest::SHOW_ANSWERS)],
            'questions' => ['sometimes', 'array', 'max:300'],
            'questions.*.question_id' => ['required', 'string', 'size:26'],
            'questions.*.marks_centi' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000'],
            'op_id' => [$creating ? 'nullable' : 'prohibited', 'string', 'max:64'],
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }
}
