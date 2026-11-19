<?php

namespace Modules\FactoryErp\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A line standing still: the line, the reason, the day (today when left
 * out), from and to (HH:MM on the company's clock; no end while it is still
 * down), the machine, a note.
 */
class DowntimeRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::fields();
    }

    /**
     * The same checks for a stop that comes later from an offline phone.
     *
     * @return array<string, mixed>
     */
    public static function fields(): array
    {
        return [
            'line_id' => ['required', 'string', 'size:26'],
            'reason_id' => ['required', 'string', 'size:26'],
            'worked_on' => ['sometimes', 'date_format:Y-m-d'],
            'started_at' => ['required', 'date_format:H:i'],
            'ended_at' => ['sometimes', 'nullable', 'date_format:H:i'],
            'machine_ref' => ['sometimes', 'nullable', 'string', 'max:60'],
            'note' => ['sometimes', 'nullable', 'string', 'max:300'],
            'op_id' => ['nullable', 'string', 'max:64'],
        ];
    }
}
