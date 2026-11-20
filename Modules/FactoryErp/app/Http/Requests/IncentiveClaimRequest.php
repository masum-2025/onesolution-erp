<?php

namespace Modules\FactoryErp\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * Filing a cash incentive claim on realised export document sets; base,
 * percent and claim are worked out by the server.
 */
class IncentiveClaimRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'export_doc_ids' => ['required', 'array', 'min:1', 'max:100'],
            'export_doc_ids.*' => ['required', 'string', 'size:26', 'distinct'],
            'filed_on' => ['required', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }
}
