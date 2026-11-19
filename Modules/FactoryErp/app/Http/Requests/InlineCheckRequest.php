<?php

namespace Modules\FactoryErp\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * An inline check: the line, the order, the operator (an HRM employee)
 * and/or the operation, the round (next one when left out), pieces checked
 * (the company's sample size when left out) and defects by kind. The
 * colour is worked out on the server.
 */
class InlineCheckRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::fields();
    }

    /**
     * Shared with the offline sync of inline checks.
     *
     * @return array<string, mixed>
     */
    public static function fields(): array
    {
        return [
            'line_id' => ['required', 'string', 'size:26'],
            'order_id' => ['required', 'string', 'size:26'],
            'operation_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'employee_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'checked_on' => ['sometimes', 'date_format:Y-m-d'],
            'round' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'checked' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'defects' => ['sometimes', 'array', 'max:100'],
            'defects.*.defect_type_id' => ['required', 'string', 'size:26'],
            'defects.*.count' => ['required', 'integer', 'min:0', 'max:1000'],
            'note' => ['sometimes', 'nullable', 'string', 'max:300'],
            'op_id' => ['nullable', 'string', 'max:64'],
        ];
    }
}
