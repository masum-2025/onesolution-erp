<?php

namespace Modules\Projects\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * Time worked on a project (PJ-6): the day, minutes, a task of the project
 * (none: the project itself), a note and whether it is billable; an op_id
 * when made offline, the version seen when changing it.
 */
class TimeEntryRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');

        return [
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
            'worked_on' => [$creating ? 'required' : 'sometimes', 'date_format:Y-m-d'],
            'minutes' => [$creating ? 'required' : 'sometimes', 'integer', 'min:1', 'max:1440'],
            'task_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'billable' => ['sometimes', 'boolean'],
            'op_id' => [$creating ? 'nullable' : 'prohibited', 'string', 'max:64'],
        ];
    }
}
