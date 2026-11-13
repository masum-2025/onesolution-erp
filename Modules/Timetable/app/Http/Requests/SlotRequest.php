<?php

namespace Modules\Timetable\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;
use Modules\Timetable\Services\Names;

/**
 * Adding, moving or checking a class of a routine. The working day, period,
 * subject, teacher, room and clashes are checked by Routines.
 *
 * - POST …/slots adds (day, period and subject required; op_id makes a resend harmless);
 * - PATCH …/slots/{slot} moves or changes (base_version required);
 * - POST …/check tries without saving (slot_id: the class being dragged).
 */
class SlotRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $checking = str_ends_with($this->path(), '/check');
        $creating = $this->isMethod('post') && ! $checking;
        $required = $creating ? 'required' : 'sometimes';

        return [
            'day' => [$checking ? 'required' : $required, 'in:'.implode(',', Names::DAYS)],
            'period_id' => [$checking ? 'required' : $required, 'string', 'size:26'],
            'subject_id' => [$required, 'string', 'size:26'],
            'teacher_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'room_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'group_label' => ['sometimes', 'nullable', 'string', 'max:40'],
            'slot_id' => [$checking ? 'nullable' : 'prohibited', 'string', 'size:26'],
            'op_id' => [$creating ? 'nullable' : 'prohibited', 'string', 'max:64'],
            'base_version' => [$this->isMethod('patch') ? 'required' : 'prohibited', 'integer', 'min:1'],
        ];
    }
}
