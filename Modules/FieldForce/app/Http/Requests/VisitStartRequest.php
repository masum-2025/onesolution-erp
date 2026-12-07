<?php

namespace Modules\FieldForce\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;
use Modules\Attendance\Http\Requests\TimerStepRequest;

/** "I am here": the outlet, op_id (a repeat is the same tap) and where the phone is. */
class VisitStartRequest extends StrictFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['op_id' => ['required', 'string', 'max:64'], 'dealer_id' => ['required', 'string', 'max:26'], ...TimerStepRequest::place()];
    }
}
