<?php

namespace Modules\Projects\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;
use Illuminate\Validation\Rule;
use Modules\Projects\Models\Member;

/**
 * A person on a project's team (PJ-2): a new one (who, as what, op_id when
 * added offline), or a new role (base_version, role).
 */
class TeamMemberRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        if ($this->isMethod('POST')) {
            return [
                'user_id' => ['required', 'string', 'size:26'],
                'role' => ['required', Rule::in(Member::ROLES)],
                'op_id' => ['nullable', 'string', 'max:64'],
            ];
        }

        return [
            'base_version' => ['required', 'integer', 'min:1'],
            'role' => ['required', Rule::in(Member::ROLES)],
        ];
    }
}
