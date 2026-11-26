<?php

namespace Modules\DealerNetwork\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;
use Modules\DealerNetwork\Models\DealerFile;

/**
 * A paper for a dealer: what it is (KYC, agreement, photo, other) and a
 * title. Its type and size are checked against the unit's rule by
 * DealerFiles (by name and by content).
 */
class DealerFileRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Hard ceiling; the rule dealer_network.file_max_kb is checked after.
            'file' => ['required', 'file', 'max:20480'],
            'kind' => ['required', 'in:'.implode(',', DealerFile::KINDS)],
            'title' => ['sometimes', 'nullable', 'string', 'max:150'],
        ];
    }
}
