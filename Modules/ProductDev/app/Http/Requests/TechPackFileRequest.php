<?php

namespace Modules\ProductDev\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;
use Modules\ProductDev\Models\TechPackFile;

/**
 * A file for a draft tech pack: what it is (sketch, spec, artwork, pattern,
 * other) and a title. Its kind and size are checked against the unit's
 * rules by TechPacks (by name and by content).
 */
class TechPackFileRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Hard ceiling; the rule product_dev.file_max_kb is checked after.
            'file' => ['required', 'file', 'max:51200'],
            'kind' => ['required', 'in:'.implode(',', TechPackFile::KINDS)],
            'title' => ['sometimes', 'nullable', 'string', 'max:150'],
        ];
    }
}
