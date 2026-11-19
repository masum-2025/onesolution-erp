<?php

namespace Modules\ProductDev\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A cost sheet: a new revision (from the bill of materials or the last
 * revision; its currency, unit, op id); or a draft changed (currency,
 * standard minutes, cost per minute, overhead and profit, note, and all
 * lines at once: kind, component, stock item, consumption, wastage, price,
 * amount or rate); or a step (the version seen; a reason to give it back).
 */
class CostSheetRequest extends StrictFormRequest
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
                'reason' => [$step === 'return' ? 'required' : 'prohibited', 'string', 'min:3', 'max:500'],
            ];
        }
        if ($this->isMethod('post')) {
            return [
                'from' => ['sometimes', 'in:bom,last'],
                'currency_code' => ['sometimes', 'string', 'regex:/^[A-Z]{3}$/'],
                'unit_id' => ['sometimes', 'string', 'size:26'],
                'op_id' => ['sometimes', 'nullable', 'string', 'max:64'],
                'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            ];
        }

        return [
            'base_version' => ['required', 'integer', 'min:1'],
            'currency_code' => ['sometimes', 'string', 'regex:/^[A-Z]{3}$/'],
            'smv_milli' => ['sometimes', 'integer', 'min:0', 'max:10000000'],
            'cost_per_minute_milli' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            'overhead_bp' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'profit_bp' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'lines' => ['sometimes', 'array', 'max:100'],
            'lines.*' => ['array:kind,component_id,item_id,description,consumption_milli,wastage_bp,unit_price_minor,amount_minor,rate_bp'],
            'lines.*.kind' => ['required', 'in:material,fixed,percent'],
            'lines.*.component_id' => ['nullable', 'string', 'size:26'],
            'lines.*.item_id' => ['nullable', 'string', 'size:26'],
            'lines.*.description' => ['nullable', 'string', 'max:150'],
            'lines.*.consumption_milli' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'lines.*.wastage_bp' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'lines.*.unit_price_minor' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'lines.*.amount_minor' => ['nullable', 'integer', 'min:0', 'max:1000000000'],
            'lines.*.rate_bp' => ['nullable', 'integer', 'min:0', 'max:10000'],
        ];
    }
}
