<?php

namespace Modules\Merchandising\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** An order's materials booked: when they are needed (optional). */
class BookingRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'needed_by' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ];
    }
}
