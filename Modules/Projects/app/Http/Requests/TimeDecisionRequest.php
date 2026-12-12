<?php

namespace Modules\Projects\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * Approving or returning submitted time (PJ-6): the entries, and a note
 * telling the person what to change when it is returned.
 */
class TimeDecisionRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $returning = str_ends_with($this->path(), '/return');

        return [
            'entry_ids' => ['required', 'array', 'min:1', 'max:200'],
            'entry_ids.*' => ['required', 'string', 'size:26', 'distinct'],
            'note' => [$returning ? 'required' : 'prohibited', 'string', 'min:3', 'max:500'],
        ];
    }
}
