<?php

namespace Modules\Projects\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;
use Illuminate\Validation\Rule;
use Modules\Projects\Models\Milestone;

/** A milestone reached (done) or open again, at the version seen. Billed only by billing. */
class MilestoneStatusRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'base_version' => ['required', 'integer', 'min:1'],
            'status' => ['required', Rule::in([Milestone::OPEN, Milestone::DONE])],
        ];
    }
}
