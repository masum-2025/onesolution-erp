<?php

namespace Modules\Library\Http\Requests;

use App\Platform\Support\FreePhone;
use App\Platform\Support\Http\StrictFormRequest;

/** Changing a member: card number, active, expiry; name and contact for others only. */
class MemberUpdateRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'card_no' => ['sometimes', 'string', 'max:30'],
            'is_active' => ['sometimes', 'boolean'],
            'expires_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'name' => ['sometimes', 'string', 'max:150'],
            'phone' => ['sometimes', ...FreePhone::rules()],
            'email' => ['sometimes', 'nullable', 'email', 'max:150'],
            'base_version' => ['required', 'integer', 'min:1'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('phone')) {
            $this->merge(['phone' => FreePhone::read($this->input('phone'))]);
        }
    }
}
