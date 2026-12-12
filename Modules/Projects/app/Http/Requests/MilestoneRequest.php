<?php

namespace Modules\Projects\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A milestone (PJ-3): title, due day and its share of the price in minor
 * units (the currency is the company's); an op_id when made offline, the
 * version seen when changing it.
 */
class MilestoneRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');

        return [
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
            'title' => [$creating ? 'required' : 'sometimes', 'string', 'min:2', 'max:200'],
            'due_on' => ['nullable', 'date_format:Y-m-d'],
            'amount_minor' => ['sometimes', 'integer', 'min:0', 'max:999999999999'],
            'op_id' => [$creating ? 'nullable' : 'prohibited', 'string', 'max:64'],
        ];
    }
}
