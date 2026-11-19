<?php

namespace Modules\FactoryErp\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * An incoming inspection: the item and lot (from a goods receipt, or with
 * the supplier typed), and by method: 4-point rolls (each defect counted by
 * its points 1–4), an AQL sample's defects, or a check by eye (sample and
 * pass / fail said by the inspector). Points, sample sizes and results are
 * worked out on the server.
 */
class IncomingInspectionRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::fields((string) $this->input('method'));
    }

    /**
     * The same checks for an inspection that comes later from an offline tablet.
     *
     * @return array<string, mixed>
     */
    public static function fields(string $method): array
    {
        $rolls = $method === 'four_point';
        $visual = $method === 'visual';

        return [
            'method' => ['required', 'in:four_point,aql,visual'],
            'item_id' => ['required', 'string', 'size:26'],
            'receipt_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'supplier_party_id' => ['sometimes', 'nullable', 'string', 'size:26', 'prohibits:receipt_id'],
            'lot_no' => ['sometimes', 'nullable', 'string', 'max:60'],
            'inspected_on' => ['sometimes', 'date_format:Y-m-d'],
            'lot_size' => ['required', 'integer', 'min:1', 'max:10000000'],
            'sample' => [$visual ? 'required' : 'prohibited', 'integer', 'min:1', 'max:10000000'],
            'result' => [$visual ? 'required' : 'prohibited', 'in:pass,fail'],
            'rolls' => [$rolls ? 'required' : 'prohibited', 'array', 'min:1', 'max:200'],
            'rolls.*.roll_no' => ['required', 'string', 'max:40', 'distinct:ignore_case'],
            'rolls.*.shade' => ['sometimes', 'nullable', 'string', 'max:20'],
            'rolls.*.width_milli' => ['required', 'integer', 'min:1000', 'max:1000000'],
            'rolls.*.length_milli' => ['required', 'integer', 'min:100', 'max:100000000'],
            'rolls.*.defects' => ['sometimes', 'array', 'max:50'],
            'rolls.*.defects.*.defect_type_id' => ['required', 'string', 'size:26'],
            'rolls.*.defects.*.p1' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'rolls.*.defects.*.p2' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'rolls.*.defects.*.p3' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'rolls.*.defects.*.p4' => ['sometimes', 'integer', 'min:0', 'max:10000'],
            'defects' => [$rolls ? 'prohibited' : 'sometimes', 'array', 'max:100'],
            'defects.*.defect_type_id' => ['required', 'string', 'size:26'],
            'defects.*.count' => ['required', 'integer', 'min:0', 'max:100000'],
            'note' => ['sometimes', 'nullable', 'string', 'max:300'],
            'op_id' => ['nullable', 'string', 'max:64'],
        ];
    }
}
