<?php

namespace Modules\OnlineExam\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;
use Modules\OnlineExam\Models\Question;

/**
 * Writing or changing a question. Options (single, multi), the right value
 * (true/false) and accepted answers (fill in the blank) are checked
 * against the type by Questions; marks are hundredths (2.5 marks = 250).
 */
class QuestionRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');

        return [
            'level_id' => [$creating ? 'required' : 'sometimes', 'string', 'size:26'],
            'subject_id' => [$creating ? 'required' : 'sometimes', 'string', 'size:26'],
            'type' => [$creating ? 'required' : 'sometimes', 'in:'.implode(',', Question::TYPES)],
            'difficulty' => [$creating ? 'required' : 'sometimes', 'in:'.implode(',', Question::DIFFICULTIES)],
            'body' => [$creating ? 'required' : 'sometimes', 'string', 'min:1', 'max:5000'],
            'marks_centi' => [$creating ? 'required' : 'sometimes', 'integer', 'min:1', 'max:100000'],
            'options' => ['sometimes', 'array', 'max:6'],
            'options.*.body' => ['required', 'string', 'min:1', 'max:500'],
            'options.*.is_correct' => ['sometimes', 'boolean'],
            'correct_value' => ['sometimes', 'boolean'],
            'accepted' => ['sometimes', 'array', 'max:10'],
            'accepted.*' => ['required', 'string', 'max:200'],
            'explanation' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'is_active' => ['sometimes', 'boolean'],
            'op_id' => [$creating ? 'nullable' : 'prohibited', 'string', 'max:64'],
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }
}
