<?php

namespace Modules\OnlineExam\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** Writing or changing an instruction a student reads before a test. */
class InstructionRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');

        return [
            'title' => [$creating ? 'required' : 'sometimes', 'string', 'min:3', 'max:150'],
            'body' => [$creating ? 'required' : 'sometimes', 'string', 'min:3', 'max:10000'],
            'is_active' => ['sometimes', 'boolean'],
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }
}
