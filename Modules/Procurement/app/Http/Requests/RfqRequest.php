<?php

namespace Modules\Procurement\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A request for quotation (from an approved requisition, or its own lines;
 * due date, note), its due date and note changed (the version seen), or a
 * step (award: the quote, warehouse and order date; cancel).
 */
class RfqRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $step = $this->route('step');
        if ($step !== null) {
            $award = $step === 'award' ? 'required' : 'prohibited';
            $optional = $step === 'award' ? 'sometimes' : 'prohibited';

            return [
                'base_version' => ['required', 'integer', 'min:1'],
                'quote_id' => [$award, 'string', 'size:26'],
                'warehouse_id' => [$award, 'string', 'size:26'],
                'order_date' => [$award, 'date_format:Y-m-d'],
                'expected_date' => [$optional, 'nullable', 'date_format:Y-m-d', 'after_or_equal:order_date'],
                'terms' => [$optional, 'nullable', 'string', 'max:1000'],
            ];
        }
        $creating = $this->isMethod('post');

        return [
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
            'unit_id' => [$creating ? 'sometimes' : 'prohibited', 'nullable', 'string', 'size:26'],
            'requisition_id' => [$creating ? 'sometimes' : 'prohibited', 'nullable', 'string', 'size:26'],
            'due_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'lines' => [$creating ? 'required_without:requisition_id' : 'prohibited', 'array', 'min:1', 'max:300'],
            'lines.*' => ['array:item_id,quantity_milli'],
            'lines.*.item_id' => ['required', 'string', 'size:26'],
            'lines.*.quantity_milli' => ['required', 'integer', 'min:1', 'max:999999999999'],
        ];
    }
}
