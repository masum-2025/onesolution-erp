<?php

namespace Modules\LessonPlans\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** Changing a lesson's title, note or place in the order. */
class LessonRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'string', 'min:1', 'max:200'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:60000'],
            'base_version' => ['required', 'integer', 'min:1'],
        ];
    }
}
