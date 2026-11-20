<?php

namespace Modules\FactoryErp\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A CAPA opened (title, problem, owner; the problem's record when it came
 * from a check; due day from the rule when left out) or changed while open.
 */
class CapaRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $manual = ($this->input('source_kind') ?? 'manual') === 'manual';

        return [
            'source_kind' => [$creating ? 'sometimes' : 'prohibited', 'in:incoming,inline,inspection,manual'],
            'source_id' => [$creating && ! $manual ? 'required' : 'prohibited', 'string', 'size:26'],
            'title' => [$creating ? 'required' : 'sometimes', 'string', 'min:3', 'max:160'],
            'problem' => [$creating ? 'required' : 'sometimes', 'string', 'min:3', 'max:2000'],
            'root_cause' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'corrective' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'preventive' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'owner_id' => [$creating ? 'required' : 'sometimes', 'string', 'size:26'],
            'due_on' => ['sometimes', 'date_format:Y-m-d'],
            'op_id' => [$creating ? 'nullable' : 'prohibited', 'string', 'max:64'],
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }
}
