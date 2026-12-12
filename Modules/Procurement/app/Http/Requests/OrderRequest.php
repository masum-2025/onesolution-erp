<?php

namespace Modules\Procurement\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A purchase order (supplier, warehouse, dates, terms, lines at a price),
 * changed while a draft (the version seen), or a step of it (the version
 * seen; a reason to send it back).
 */
class OrderRequest extends StrictFormRequest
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
            'party_id' => [$required, 'string', 'size:26'],
            'warehouse_id' => [$required, 'string', 'size:26'],
            'order_date' => [$required, 'date_format:Y-m-d'],
            'expected_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'terms' => ['sometimes', 'nullable', 'string', 'max:1000'],
            // PJ-7: the project the order is for (Projects on), else empty.
            'project_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'op_id' => [$creating ? 'sometimes' : 'prohibited', 'nullable', 'string', 'max:64'],
            'lines' => [$required, 'array', 'min:1', 'max:300'],
            'lines.*' => ['array:item_id,quantity_milli,unit_price_minor,requisition_line_id,note'],
            'lines.*.item_id' => ['required', 'string', 'size:26'],
            'lines.*.quantity_milli' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'lines.*.unit_price_minor' => ['required', 'integer', 'min:0', 'max:999999999999'],
            'lines.*.requisition_line_id' => ['nullable', 'string', 'size:26'],
            'lines.*.note' => ['nullable', 'string', 'max:255'],
        ];
    }
}
