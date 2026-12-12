<?php

namespace Modules\Projects\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/**
 * A file on a project (PJ-5). Adding: the file, the task it belongs to (or
 * none), a title (else its name), shared with the client, an op_id when
 * sent from offline. Changing: the title or the sharing, with the version
 * seen. The type and size are checked against the file's content and the
 * rules by the service.
 */
class FileRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');

        return [
            'file' => [$creating ? 'required' : 'prohibited', 'file'],
            'task_id' => [$creating ? 'nullable' : 'prohibited', 'string', 'size:26'],
            'title' => [$creating ? 'nullable' : 'sometimes', 'string', 'min:1', 'max:150'],
            'shared_with_client' => ['sometimes', 'boolean'],
            'op_id' => [$creating ? 'nullable' : 'prohibited', 'string', 'max:64'],
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }
}
