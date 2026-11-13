<?php

namespace Modules\OnlineExam\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** A teacher's marks (hundredths) for the short answers of one try. */
class MarkAnswersRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'marks' => ['required', 'array', 'min:1', 'max:300'],
            'marks.*.question_id' => ['required', 'string', 'size:26'],
            'marks.*.marks_centi' => ['required', 'integer', 'min:0', 'max:100000'],
            'base_version' => ['required', 'integer', 'min:1'],
        ];
    }
}
