<?php

namespace Modules\Projects\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** A week of the person's timesheet (PJ-6): any day in it. */
class WeekRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'week' => ['required', 'date_format:Y-m-d'],
        ];
    }
}
