<?php

namespace Modules\FactoryErp\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * One lay cut for an order: the day (today when left out, never later), and
 * either a marker with plies (and the rolls spread, which add up to the plies)
 * or pieces per variant ({"size": "M", "color": "Navy"}; none for a product
 * without attributes); the material used, the table, the bundle size, a note.
 */
class CuttingRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'cut_on' => ['sometimes', 'date_format:Y-m-d'],
            // A marker lay: the pieces are the marker's ratios × plies.
            'marker_id' => ['sometimes', 'string', 'size:26'],
            'plies' => ['required_with:marker_id', 'integer', 'min:1', 'max:1000'],
            'rolls' => ['sometimes', 'array', 'max:200'],
            'rolls.*.roll_no' => ['sometimes', 'nullable', 'string', 'max:40'],
            'rolls.*.shade' => ['sometimes', 'nullable', 'string', 'max:20'],
            'rolls.*.width_milli' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000000'],
            'rolls.*.used_milli' => ['required', 'integer', 'min:0', 'max:100000000000'],
            'rolls.*.plies' => ['required', 'integer', 'min:1', 'max:1000'],
            'rolls.*.end_bit_milli' => ['sometimes', 'integer', 'min:0', 'max:100000000000'],
            'used_milli' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000000', 'prohibits:rolls'],
            'table_no' => ['sometimes', 'nullable', 'string', 'max:20'],
            'bundle_size' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            // A lay without a marker: pieces per variant.
            'lines' => ['required_without:marker_id', 'prohibits:marker_id,plies,rolls', 'array', 'min:1', 'max:1200'],
            'lines.*.variant' => ['sometimes', 'array', 'max:3'],
            'lines.*.variant.*' => ['required', 'string', 'max:40'],
            'lines.*.quantity' => ['required', 'integer', 'min:0', 'max:1000000'],
            'note' => ['sometimes', 'nullable', 'string', 'max:300'],
            'op_id' => ['nullable', 'string', 'max:64'],
        ];
    }
}
