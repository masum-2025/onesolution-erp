<?php

namespace Modules\EducationLectures\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A student's answer from the portal: text (files go up one by one). The
 * first one carries op_id (a resend is the same answer); a change names
 * the version it saw.
 */
class SubmissionRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'body' => ['nullable', 'string', 'max:10000'],
            'op_id' => ['nullable', 'string', 'max:64'],
            'base_version' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
