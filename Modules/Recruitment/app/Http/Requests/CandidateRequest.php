<?php

namespace Modules\Recruitment\Http\Requests;

use App\Platform\Support\FreePhone;
use App\Platform\Support\Http\StrictFormRequest;
use Modules\Recruitment\Models\Application;

/** Someone HR adds to an opening by hand: their name and contacts, how they came, a note; the same op id is the same application. */
class CandidateRequest extends StrictFormRequest
{
    /** A phone number typed with Bangla digits reads as 0-9 before the check (EB-9). */
    protected function prepareForValidation(): void
    {
        if ($this->has('phone')) {
            $this->merge(['phone' => FreePhone::read($this->input('phone'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'opening_id' => ['required', 'string', 'size:26'],
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'email' => ['required', 'email', 'max:190'],
            'phone' => FreePhone::rules(),
            'cover_note' => ['nullable', 'string', 'max:3000'],
            'source' => ['required', 'in:'.implode(',', array_diff(Application::SOURCES, ['careers']))],
            'op_id' => ['nullable', 'string', 'max:64'],
        ];
    }
}
