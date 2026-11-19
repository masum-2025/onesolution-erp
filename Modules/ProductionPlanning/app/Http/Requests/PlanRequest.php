<?php

namespace Modules\ProductionPlanning\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A plan: the order, the line, pieces, not before which day, its place in
 * the line's queue (1 = first), minutes per piece (default: the style's),
 * the learning curve and a note; or a step (the version seen, and what the
 * step needs: the reason to cancel; for a split the pieces this plan keeps
 * and where the rest goes).
 */
class PlanRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $step = $this->route('step');
        if ($step !== null) {
            $splits = $step === 'split';

            return [
                'base_version' => ['required', 'integer', 'min:1'],
                'reason' => [$step === 'cancel' ? 'required' : 'prohibited', 'string', 'min:3', 'max:500'],
                'quantity' => [$splits ? 'required' : 'prohibited', 'integer', 'min:1', 'max:10000000'],
                'line_id' => [$splits ? 'sometimes' : 'prohibited', 'string', 'size:26'],
                'earliest_on' => [$splits ? 'sometimes' : 'prohibited', 'date_format:Y-m-d'],
            ];
        }
        $creating = $this->isMethod('post');

        return [
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
            'op_id' => [$creating ? 'sometimes' : 'prohibited', 'nullable', 'string', 'max:64'],
            'order_id' => [$creating ? 'required' : 'prohibited', 'string', 'size:26'],
            'line_id' => [$creating ? 'required' : 'sometimes', 'string', 'size:26'],
            'quantity' => [$creating ? 'required' : 'sometimes', 'integer', 'min:1', 'max:10000000'],
            'earliest_on' => ['sometimes', 'date_format:Y-m-d'],
            'position' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'smv_milli' => ['sometimes', 'integer', 'min:1', 'max:10000000'],
            'curve_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
