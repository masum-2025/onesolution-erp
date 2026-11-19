<?php

namespace Modules\ProductionPlanning\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;
use Modules\ProductionPlanning\Models\CalendarDay;

/**
 * A calendar day: for a unit (every line; default the unit in the address)
 * or one line, given once when made; the day, closed or short or overtime,
 * the working minutes (not for a closed day) and a note. Removing one needs
 * only the version seen.
 */
class CalendarDayRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        if ($this->isMethod('delete')) {
            return ['base_version' => ['required', 'integer', 'min:1']];
        }
        $creating = $this->isMethod('post');

        return [
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
            'unit_id' => [$creating ? 'sometimes' : 'prohibited', 'string', 'size:26'],
            'line_id' => [$creating ? 'sometimes' : 'prohibited', 'nullable', 'string', 'size:26'],
            'day' => [$creating ? 'required' : 'sometimes', 'date_format:Y-m-d'],
            'kind' => [$creating ? 'required' : 'sometimes', 'in:'.implode(',', CalendarDay::KINDS)],
            'minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1440'],
            'note' => ['sometimes', 'nullable', 'string', 'max:300'],
        ];
    }
}
