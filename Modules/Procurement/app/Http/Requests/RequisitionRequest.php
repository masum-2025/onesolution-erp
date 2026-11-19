<?php

namespace Modules\Procurement\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A requisition (unit, needed by, purpose, lines), changed while a draft or
 * sent back (the version seen), or a step of it (the version seen; a reason
 * to reject).
 */
class RequisitionRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $step = $this->route('step');
        if ($step !== null) {
            return [
                'base_version' => ['required', 'integer', 'min:1'],
                'reason' => [$step === 'reject' ? 'required' : 'prohibited', 'string', 'min:5', 'max:500'],
            ];
        }
        $creating = $this->isMethod('post');
        $required = $creating ? 'required' : 'sometimes';

        return [
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
            'unit_id' => [$creating ? 'sometimes' : 'prohibited', 'nullable', 'string', 'size:26'],
            'needed_by' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'purpose' => ['sometimes', 'nullable', 'string', 'max:300'],
            'op_id' => [$creating ? 'sometimes' : 'prohibited', 'nullable', 'string', 'max:64'],
            'lines' => [$required, 'array', 'min:1', 'max:300'],
            'lines.*' => ['array:item_id,quantity_milli,est_unit_cost_minor,note'],
            'lines.*.item_id' => ['required', 'string', 'size:26'],
            'lines.*.quantity_milli' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'lines.*.est_unit_cost_minor' => ['nullable', 'integer', 'min:0', 'max:999999999999'],
            'lines.*.note' => ['nullable', 'string', 'max:255'],
        ];
    }
}
