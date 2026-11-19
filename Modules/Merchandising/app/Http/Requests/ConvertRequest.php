<?php

namespace Modules\Merchandising\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * An accepted quotation made into the factory order: the style (when the
 * inquiry has none), ship date (default: the inquiry's), pieces per
 * variant, PO number, a TNA template, an op id to retry safely.
 */
class ConvertRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'style_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'ship_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'po_number' => ['sometimes', 'nullable', 'string', 'max:60'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'tna_template_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'op_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'lines' => ['required', 'array', 'min:1', 'max:1200'],
            ...self::lineRules(),
        ];
    }

    /** @return array<string, list<string>> Pieces per variant, as the factory takes them. */
    public static function lineRules(): array
    {
        return [
            'lines.*' => ['array:variant,quantity'],
            'lines.*.variant' => ['sometimes', 'array', 'max:3'],
            'lines.*.variant.*' => ['required', 'string', 'max:40'],
            'lines.*.quantity' => ['required', 'integer', 'min:0', 'max:10000000'],
        ];
    }
}
