<?php

namespace Modules\FixedAssets\Http\Requests;

use Modules\FixedAssets\Models\Disposal;

/** Asking to sell, scrap, donate or write off an asset; money received goes to cash or the bank. */
class DisposalRequest extends FixedAssetsRequest
{
    protected function digitFields(): array
    {
        return ['disposed_on', 'proceeds_minor'];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'kind' => ['required', 'in:'.implode(',', Disposal::KINDS)],
            'disposed_on' => ['sometimes', 'date_format:Y-m-d'],
            'proceeds_minor' => ['sometimes', 'integer', 'min:0', 'max:100000000000000'],
            'received_in' => ['sometimes', 'in:cash,bank,none'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'op_id' => ['nullable', 'string', 'max:64'],
        ];
    }

    /** Money received needs where it went; nothing received needs nowhere. */
    public function after(): array
    {
        return [...parent::after(), function ($validator) {
            $proceeds = (int) $this->input('proceeds_minor', 0);
            $in = $this->input('received_in', 'none');
            if ($proceeds > 0 && $in === 'none') {
                $validator->errors()->add('received_in', __('fixed_assets::assets.validation.received_in'));
            }
            if ($proceeds === 0 && $in !== 'none') {
                $validator->errors()->add('proceeds_minor', __('fixed_assets::assets.validation.proceeds'));
            }
        }];
    }
}
