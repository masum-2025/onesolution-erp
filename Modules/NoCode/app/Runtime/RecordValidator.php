<?php

namespace Modules\NoCode\Runtime;

use App\Platform\Localization\LanguageRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Checks a record's input against its published entity (VB-5b), with the
 * same rules a generated module's Form Request has, field type by field
 * type. Fields the entity does not have are refused, never kept. Links
 * (belongs_to, employee) are checked by Records against the company.
 */
class RecordValidator
{
    /** Largest whole number kept (integer, quantity); money is never below 0. */
    private const LIMIT = 1000000000000000;

    /**
     * Only the entity's own fields are read from the request; any other
     * field sent is named in an error, never read.
     *
     * @return array<string, mixed> the valid fields by column, plus op_id or base_version
     */
    public function validate(Workspace $workspace, Request $request, bool $creating): array
    {
        $rules = $this->rules($workspace, $creating);
        $allowed = array_values(array_unique(array_map(fn (string $key) => explode('.', $key, 2)[0], array_keys($rules))));
        $sent = $request->keys();
        $validator = Validator::make($request->only($allowed), $rules);
        $validator->after(function ($validator) use ($sent, $allowed) {
            foreach (array_diff($sent, $allowed) as $field) {
                $validator->errors()->add((string) $field, __('tenancy.validation.unknown_field', ['field' => $field]));
            }
        });
        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        return $validator->validated();
    }

    /** @return array<string, mixed> */
    public function rules(Workspace $workspace, bool $creating): array
    {
        $rules = [];
        $locales = null;
        foreach ($workspace->fields() as $field) {
            $column = $field['column'];
            $need = $field['required'] ? ($creating ? 'required' : 'sometimes') : ['sometimes', 'nullable'];
            $need = (array) $need;
            switch ($field['type']) {
                case 'text':
                    $rules[$column] = [...$need, 'string', 'max:'.($field['max'] ?? 150)];
                    break;
                case 'long_text':
                    $rules[$column] = [...$need, 'string', 'max:5000'];
                    break;
                case 'translatable':
                    $locales ??= LanguageRegistry::codes();
                    $rules[$column] = [...$need, 'array:'.implode(',', $locales)];
                    $rules["{$column}.en"] = [$field['required'] ? ($creating ? 'required' : 'sometimes') : 'nullable', 'string', 'max:'.($field['max'] ?? 150)];
                    $rules["{$column}.*"] = ['nullable', 'string', 'max:'.($field['max'] ?? 150)];
                    break;
                case 'integer':
                case 'quantity':
                    $rules[$column] = [...$need, 'integer', 'min:-'.self::LIMIT, 'max:'.self::LIMIT];
                    break;
                case 'money':
                    $rules[$column] = [...$need, 'integer', 'min:0', 'max:'.(self::LIMIT / 10)];
                    break;
                case 'date':
                    $rules[$column] = [...$need, 'date_format:Y-m-d'];
                    break;
                case 'boolean':
                    $rules[$column] = [$field['required'] && $creating ? 'required' : 'sometimes', 'boolean'];
                    break;
                case 'enum':
                    $rules[$column] = [...$need, 'string', 'in:'.implode(',', array_keys($field['options']))];
                    break;
                case 'belongs_to':
                case 'employee':
                    $rules[$column] = [...$need, 'string', 'size:26'];
                    break;
            }
        }
        $rules['op_id'] = [$creating ? 'nullable' : 'prohibited', 'string', 'max:64'];
        $rules['base_version'] = [$creating ? 'prohibited' : 'required', 'integer', 'min:1'];

        return $rules;
    }
}
