<?php

namespace Modules\Merchandising\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * An order's TNA plan made from a template (or the unit's default one), or
 * its open milestones moved to the order's ship date now (the version seen).
 */
class TnaRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        if ($this->route('step') === 'replan') {
            return ['base_version' => ['required', 'integer', 'min:1']];
        }

        return [
            'template_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'op_id' => ['sometimes', 'nullable', 'string', 'max:64'],
        ];
    }
}
