<?php

namespace Modules\Library\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** New copies of a book: a count of new numbers, or the register's own numbers (barcodes in the same order). */
class CopiesRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'copies' => ['required_without:accession_nos', 'integer', 'min:1', 'max:200'],
            'accession_nos' => ['required_without:copies', 'array', 'min:1', 'max:200'],
            'accession_nos.*' => ['required', 'string', 'max:30'],
            'barcodes' => ['sometimes', 'array', 'max:200'],
            'barcodes.*' => ['nullable', 'string', 'max:50'],
            'unit_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'acquired_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ];
    }
}
