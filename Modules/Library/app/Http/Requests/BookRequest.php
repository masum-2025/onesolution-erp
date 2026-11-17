<?php

namespace Modules\Library\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;

/** Adding or changing a book (with its first copies when adding). */
class BookRequest extends StrictFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $need = $creating ? 'required' : 'sometimes';
        $first = $creating ? 'sometimes' : 'prohibited';

        return [
            'title' => [$need, 'array', 'min:1'],
            'title.*' => ['nullable', 'string', 'max:200'],
            'authors' => ['sometimes', 'nullable', 'string', 'max:255'],
            'isbn' => ['sometimes', 'nullable', 'string', 'max:20'],
            'publisher' => ['sometimes', 'nullable', 'string', 'max:150'],
            'edition' => ['sometimes', 'nullable', 'string', 'max:50'],
            'language' => ['sometimes', 'nullable', 'string', 'max:10'],
            'subject' => ['sometimes', 'nullable', 'string', 'max:100'],
            'shelf' => ['sometimes', 'nullable', 'string', 'max:50'],
            'price_minor' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'is_active' => ['sometimes', 'boolean'],
            // First copies (adding only): how many new numbers, or the register's own numbers.
            'copies' => [$first, 'integer', 'min:0', 'max:200'],
            'accession_nos' => [$first, 'array', 'max:200'],
            'accession_nos.*' => ['required', 'string', 'max:30'],
            'barcodes' => [$first, 'array', 'max:200'],
            'barcodes.*' => ['nullable', 'string', 'max:50'],
            'unit_id' => [$first, 'nullable', 'string', 'size:26'],
            'acquired_on' => [$first, 'nullable', 'date_format:Y-m-d'],
            'base_version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }
}
