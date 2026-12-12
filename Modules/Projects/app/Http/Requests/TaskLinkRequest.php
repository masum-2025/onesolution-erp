<?php

namespace Modules\Projects\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** A task link (PJ-8): to_task starts after from_task finishes. */
class TaskLinkRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'from_task_id' => ['required', 'string', 'size:26'],
            'to_task_id' => ['required', 'string', 'size:26', 'different:from_task_id'],
        ];
    }
}
