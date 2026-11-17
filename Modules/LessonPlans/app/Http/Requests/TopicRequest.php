<?php

namespace Modules\LessonPlans\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** Changing a topic: title, note, periods, place in the order, or moving it to another lesson of the syllabus. */
class TopicRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'string', 'min:1', 'max:200'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'periods' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:60000'],
            'lesson_id' => ['sometimes', 'string', 'size:26'],
            'base_version' => ['required', 'integer', 'min:1'],
        ];
    }
}
