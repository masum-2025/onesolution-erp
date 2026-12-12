<?php

namespace Modules\Projects\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * New days for a task on the chart (PJ-8): its start and due day (one may
 * be empty, not both). "preview": only say what would move. Otherwise the
 * version seen, and whether the tasks after it move too.
 */
class ScheduleRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $preview = $this->boolean('preview');

        return [
            'starts_on' => ['present', 'nullable', 'date_format:Y-m-d', 'required_without:due_on'],
            'due_on' => ['present', 'nullable', 'date_format:Y-m-d', 'required_without:starts_on'],
            'preview' => ['sometimes', 'boolean'],
            'base_version' => [$preview ? 'nullable' : 'required', 'integer', 'min:1'],
            'move_following' => ['sometimes', 'boolean'],
        ];
    }
}
