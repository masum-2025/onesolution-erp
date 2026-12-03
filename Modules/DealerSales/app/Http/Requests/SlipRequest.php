<?php

namespace Modules\DealerSales\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** A deposit slip or cheque photo (type and size checked again by the service against the rule). */
class SlipRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return ['file' => ['required', 'file', 'max:10240']];
    }
}
