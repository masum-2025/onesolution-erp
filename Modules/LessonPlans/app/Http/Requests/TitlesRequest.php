<?php

namespace Modules\LessonPlans\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** Adding several lessons (or topics of a lesson) at once, one title each. */
class TitlesRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'titles' => ['required', 'array', 'min:1', 'max:50'],
            'titles.*' => ['required', 'string', 'min:1', 'max:200'],
            // Topics only: how many periods each takes.
            'periods' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
