<?php

namespace Modules\DealerNetwork\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** A staff member put on a territory (they see it and everything below it). */
class AssignmentRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'user_id' => ['required', 'string', 'size:26'],
            'territory_id' => ['required', 'string', 'size:26'],
        ];
    }
}
