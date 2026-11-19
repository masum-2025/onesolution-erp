<?php

namespace Modules\ProductionPlanning\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A line's capacity from a day on: people, working minutes a day and
 * efficiency in basis points (6000 = 60%); the line is given once, when the
 * row is made. Removing a row needs only the version seen.
 */
class CapacityRequest extends StrictFormRequest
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
        $needed = $creating ? 'required' : 'sometimes';

        return [
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
            'line_id' => [$creating ? 'required' : 'prohibited', 'string', 'size:26'],
            'effective_from' => [$needed, 'date_format:Y-m-d'],
            'operators' => [$needed, 'integer', 'min:1', 'max:5000'],
            'minutes_per_day' => [$needed, 'integer', 'min:1', 'max:1440'],
            'efficiency_bp' => [$needed, 'integer', 'min:100', 'max:15000'],
            'note' => ['sometimes', 'nullable', 'string', 'max:300'],
        ];
    }
}
