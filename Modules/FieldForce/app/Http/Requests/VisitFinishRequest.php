<?php

namespace Modules\FieldForce\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;
use Modules\FieldForce\Models\Visit;

/** "Done": what came of the visit, and an optional note. */
class VisitFinishRequest extends StrictFormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['op_id' => ['required', 'string', 'max:64'], ...self::result()];
    }

    /** @return array<string, mixed> */
    public static function result(): array
    {
        return ['outcome' => ['required', 'string', 'in:'.implode(',', Visit::OUTCOMES)], 'note' => ['nullable', 'string', 'max:300']];
    }
}
