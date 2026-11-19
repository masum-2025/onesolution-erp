<?php

namespace Modules\FactoryErp\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;
use Illuminate\Validation\Rule;
use Modules\FactoryErp\Models\JobOrder;

/**
 * A job order: the order and its stage, the vendor (an Accounting vendor),
 * the rate in minor units of the company's currency per piece or per dozen,
 * the day it is due, a note. Changed later: rate, basis, due day, note.
 */
class JobOrderRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');

        return [
            'order_id' => [$creating ? 'required' : 'prohibited', 'string', 'size:26'],
            'stage_id' => [$creating ? 'required' : 'prohibited', 'string', 'size:26'],
            'vendor_party_id' => [$creating ? 'required' : 'prohibited', 'string', 'size:26'],
            'rate_minor' => [$creating ? 'required' : 'sometimes', 'integer', 'min:1', 'max:100000000'],
            'rate_per' => [$creating ? 'required' : 'sometimes', Rule::in(JobOrder::RATE_PER)],
            'due_on' => [$creating ? 'required' : 'sometimes', 'date_format:Y-m-d'],
            'note' => ['sometimes', 'nullable', 'string', 'max:300'],
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }
}
