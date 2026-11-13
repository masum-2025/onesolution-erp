<?php

namespace Modules\OnlineExam\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * One saved answer from the portal: the device key, an op_id (a resend is
 * the same save) and seq (a counter per question, so an older save never
 * overwrites a newer one). Options or text are checked against the question.
 */
class AnswerRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'key' => ['required', 'string', 'size:48'],
            'question_id' => ['required', 'string', 'size:26'],
            'option_ids' => ['sometimes', 'nullable', 'array', 'max:6'],
            'option_ids.*' => ['required', 'string', 'size:26'],
            'text' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'seq' => ['required', 'integer', 'min:0', 'max:1000000'],
            'op_id' => ['required', 'string', 'max:64'],
        ];
    }
}
