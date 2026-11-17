<?php

namespace Modules\Library\Http\Requests;

use App\Platform\Support\FreePhone;
use App\Platform\Support\Http\StrictFormRequest;

/** Adding members: students or staff by id (many at once), or one other person. */
class MemberRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $other = $this->input('type') === 'other';
        $own = $other ? 'sometimes' : 'prohibited';

        return [
            'type' => ['required', 'in:student,staff,other'],
            'person_ids' => [$other ? 'prohibited' : 'required', 'array', 'min:1', 'max:500'],
            'person_ids.*' => ['required', 'string', 'size:26'],
            'name' => [$other ? 'required' : 'prohibited', 'string', 'max:150'],
            'phone' => [$own, ...FreePhone::rules()],
            'email' => [$own, 'nullable', 'email', 'max:150'],
            'card_no' => [$own, 'nullable', 'string', 'max:30'],
            'expires_on' => [$own, 'nullable', 'date_format:Y-m-d'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('phone')) {
            $this->merge(['phone' => FreePhone::read($this->input('phone'))]);
        }
    }
}
