<?php

namespace Modules\Notices\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;
use Modules\Notices\Audiences\EducationAudience;
use Modules\Notices\Models\Notice;

/**
 * Writing or changing a notice. Who it goes to is checked again against
 * what the sender may reach (Modules\Notices\Services\Audience).
 */
class NoticeRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $need = $creating ? 'required' : 'sometimes';

        return [
            'title' => [$need, 'array', 'min:1'],
            'title.*' => ['nullable', 'string', 'max:150'],
            'body' => [$need, 'array', 'min:1'],
            'body.*' => ['nullable', 'string', 'max:2000'],
            'channels' => [$need, 'array', 'min:1'],
            'channels.*' => ['distinct', 'in:'.implode(',', Notice::CHANNELS)],
            // Named keys only: anything else in the audience is refused.
            'audience' => [$need, 'array:staff,people,education'],
            'audience.staff' => ['sometimes', 'nullable', 'array:role_ids'],
            'audience.staff.role_ids' => ['sometimes', 'array', 'max:50'],
            'audience.staff.role_ids.*' => ['string', 'size:26', 'distinct'],
            'audience.people' => ['sometimes', 'array', 'max:500'],
            'audience.people.*' => ['string', 'size:26', 'distinct'],
            'audience.education' => ['sometimes', 'nullable', 'array:session_id,level_ids,section_ids,who'],
            'audience.education.session_id' => ['required_with:audience.education', 'string', 'size:26'],
            'audience.education.level_ids' => ['sometimes', 'array', 'max:100'],
            'audience.education.level_ids.*' => ['string', 'size:26', 'distinct'],
            'audience.education.section_ids' => ['sometimes', 'array', 'max:300'],
            'audience.education.section_ids.*' => ['string', 'size:26', 'distinct'],
            'audience.education.who' => ['required_with:audience.education', 'in:'.implode(',', EducationAudience::WHO)],
            'show_on_website' => ['sometimes', 'boolean'],
            'requires_ack' => ['sometimes', 'boolean'],
            'send_at' => ['sometimes', 'nullable', 'date', 'after:now'],
            'op_id' => [$creating ? 'nullable' : 'prohibited', 'string', 'size:26'],
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }

    /** The audience without unused parts (null, or no chosen people); "staff": {} is every staff member. */
    public function noticeData(): array
    {
        $data = $this->validated();
        if (isset($data['audience'])) {
            $data['audience'] = array_filter($data['audience'], fn ($part, $key) => $part !== null && ! ($key === 'people' && $part === []), ARRAY_FILTER_USE_BOTH);
        }

        return $data;
    }
}
