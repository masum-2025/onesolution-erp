<?php

namespace Modules\Merchandising\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A milestone done (actual date, not in the future) or noted; who owns it
 * and its planned date (merchandisers only). The version seen.
 */
class TnaTaskRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'base_version' => ['required', 'integer', 'min:1'],
            'actual_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'owner_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'planned_on' => ['sometimes', 'date_format:Y-m-d'],
        ];
    }
}
