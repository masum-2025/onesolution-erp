<?php

namespace Modules\Timetable\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;
use Modules\Timetable\Models\Room;

/** Adding or changing a room (its campus is fixed once added). */
class RoomRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');

        return [
            'unit_id' => [$creating ? 'nullable' : 'prohibited', 'string', 'size:26'],
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'min:1', 'max:60'],
            'code' => ['sometimes', 'nullable', 'string', 'max:20'],
            'kind' => ['sometimes', 'in:'.implode(',', Room::KINDS)],
            'capacity' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:5000'],
            'is_active' => ['sometimes', 'boolean'],
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }
}
