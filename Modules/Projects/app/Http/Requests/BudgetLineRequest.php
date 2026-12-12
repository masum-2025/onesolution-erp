<?php

namespace Modules\Projects\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A line of a project's budget (PJ-7): a category (labour, materials,
 * expenses, other, or the company's own name), the amount in minor units of
 * the company's currency, a note; an op_id when made offline, the version
 * seen when changing it.
 */
class BudgetLineRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');

        return [
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
            'category' => [$creating ? 'required' : 'sometimes', 'string', 'min:2', 'max:40'],
            'amount_minor' => [$creating ? 'required' : 'sometimes', 'integer', 'min:0', 'max:999999999999999'],
            'note' => ['sometimes', 'nullable', 'string', 'max:300'],
            'op_id' => [$creating ? 'nullable' : 'prohibited', 'string', 'max:64'],
        ];
    }
}
