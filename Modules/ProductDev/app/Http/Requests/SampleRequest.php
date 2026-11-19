<?php

namespace Modules\ProductDev\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A sample: the style, its kind, the tech pack version it follows, pieces,
 * a variant ({"size": "M"}), dates, who owns it and a note; or a step (the
 * version seen, and what the step needs: courier reference and date when
 * sent; the buyer's comment and date when decided, the comment required
 * for a rejection; the reason to cancel; a due date for the next round).
 */
class SampleRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $step = $this->route('step');
        if ($step !== null) {
            $decides = in_array($step, ['approve', 'reject'], true);

            return [
                'base_version' => ['required', 'integer', 'min:1'],
                'sent_on' => [$step === 'send' ? 'sometimes' : 'prohibited', 'date_format:Y-m-d'],
                'courier_ref' => [$step === 'send' ? 'sometimes' : 'prohibited', 'nullable', 'string', 'max:100'],
                'comment' => [$step === 'reject' ? 'required' : ($decides ? 'sometimes' : 'prohibited'), 'nullable', 'string', 'min:2', 'max:2000'],
                'decided_on' => [$decides ? 'sometimes' : 'prohibited', 'date_format:Y-m-d'],
                'reason' => [$step === 'cancel' ? 'required' : 'prohibited', 'string', 'min:3', 'max:500'],
                'due_on' => [$step === 'next-round' ? 'sometimes' : 'prohibited', 'date_format:Y-m-d'],
                'quantity' => [$step === 'next-round' ? 'sometimes' : 'prohibited', 'integer', 'min:1', 'max:100000'],
                'note' => [$step === 'next-round' ? 'sometimes' : 'prohibited', 'nullable', 'string', 'max:2000'],
            ];
        }
        $creating = $this->isMethod('post');

        return [
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
            'unit_id' => [$creating ? 'sometimes' : 'prohibited', 'string', 'size:26'],
            'op_id' => [$creating ? 'sometimes' : 'prohibited', 'nullable', 'string', 'max:64'],
            'style_id' => [$creating ? 'required' : 'prohibited', 'string', 'size:26'],
            'sample_type_id' => [$creating ? 'required' : 'prohibited', 'string', 'size:26'],
            'requested_on' => [$creating ? 'sometimes' : 'prohibited', 'date_format:Y-m-d'],
            'tech_pack_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'variant' => ['sometimes', 'nullable', 'array', 'max:10'],
            'variant.*' => ['string', 'max:60'],
            'due_on' => ['sometimes', 'date_format:Y-m-d'],
            'owner_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'courier_ref' => [$creating ? 'prohibited' : 'sometimes', 'nullable', 'string', 'max:100'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }
}
