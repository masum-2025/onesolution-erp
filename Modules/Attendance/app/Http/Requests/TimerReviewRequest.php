<?php

namespace Modules\Attendance\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** Settling a stopped timer: approve (with the real end and break, when they differ) or reject, always with a reason. */
class TimerReviewRequest extends StrictFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'base_version' => ['required', 'integer', 'min:1'],
            'action' => ['required', 'in:approve,reject'],
            'ended_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'break_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'reason' => ['required', 'string', 'min:3', 'max:300'],
        ];
    }
}
