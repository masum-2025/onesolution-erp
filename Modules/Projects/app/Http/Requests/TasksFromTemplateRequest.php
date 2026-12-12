<?php

namespace Modules\Projects\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * Tasks from a template into a running project (PJ-4): which template,
 * which of its steps (their places from 1; all when left out), the
 * milestone they go in, and an op_id when sent from a phone.
 */
class TasksFromTemplateRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'template_id' => ['required', 'string', 'size:26'],
            'steps' => ['nullable', 'array', 'min:1', 'max:200'],
            'steps.*' => ['integer', 'min:1', 'distinct'],
            'milestone_id' => ['nullable', 'string', 'size:26'],
            'op_id' => ['nullable', 'string', 'max:48'],
        ];
    }
}
