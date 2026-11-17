<?php

namespace Modules\Recognition\Http\Requests;

use Modules\Recognition\Models\Award;

/**
 * Giving an award (POST: to one person or a team, at most 100) or changing
 * its words, day and kind (PATCH; cash and the people never change).
 */
class AwardRequest extends RecognitionRequest
{
    /** Most people one giving may reach. */
    public const MAX_RECIPIENTS = 100;

    protected function digitFields(): array
    {
        return ['awarded_on', 'cash_minor'];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $creating = $this->isMethod('post');

        return [
            'award_type_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'title' => [$creating ? 'required' : 'sometimes', 'array:'.$this->locales()],
            'title.en' => ['nullable', 'string', 'min:2', 'max:150', $creating ? 'required_without:title.bn' : 'nullable'],
            'title.*' => ['nullable', 'string', 'max:150'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'awarded_on' => ['sometimes', 'date_format:Y-m-d'],
            'gift' => ['sometimes', 'nullable', 'string', 'max:150'],
            ...($creating ? [
                'cash_minor' => ['sometimes', 'integer', 'min:0', 'max:100000000000'],
                'recipients' => ['required', 'array', 'min:1', 'max:'.self::MAX_RECIPIENTS],
                'recipients.*' => ['array:type,id,name'],
                'recipients.*.type' => ['required', 'in:'.implode(',', Award::RECIPIENT_TYPES)],
                'recipients.*.id' => ['nullable', 'string', 'size:26', 'required_unless:recipients.*.type,other'],
                'recipients.*.name' => ['nullable', 'string', 'max:150', 'required_if:recipients.*.type,other'],
                'op_id' => ['nullable', 'string', 'max:64'],
            ] : [
                'base_version' => ['required', 'integer', 'min:1'],
            ]),
        ];
    }
}
