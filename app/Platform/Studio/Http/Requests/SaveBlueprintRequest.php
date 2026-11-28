<?php

namespace App\Platform\Studio\Http\Requests;

use App\Platform\Support\Http\StrictFormRequest;
use Closure;

/**
 * A whole blueprint saved in the Studio, against the version the editor
 * started from. Only its key and name are required here (a draft may still
 * have problems; the Studio lists them); its size and depth are limited.
 */
class SaveBlueprintRequest extends StrictFormRequest
{
    /** The largest blueprint kept (bytes of JSON) and how deep it may nest. */
    public const MAX_BYTES = 262144;

    public const MAX_DEPTH = 12;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'base_version' => ['required', 'integer', 'min:1'],
            ...self::blueprintRules(true),
        ];
    }

    /** @return array<string, mixed> */
    public static function blueprintRules(bool $required): array
    {
        return [
            'blueprint' => [$required ? 'required' : 'sometimes', 'array', function (string $attribute, mixed $value, Closure $fail) {
                if (strlen((string) json_encode($value)) > self::MAX_BYTES) {
                    $fail(__('studio.validation.too_big', ['kb' => intdiv(self::MAX_BYTES, 1024)]));
                } elseif (self::depth($value) > self::MAX_DEPTH) {
                    $fail(__('studio.validation.too_deep'));
                }
            }],
            'blueprint.key' => ['required_with:blueprint', 'string', 'regex:/^[a-z][a-z0-9_]{1,30}$/'],
            'blueprint.name' => ['required_with:blueprint', 'array'],
            'blueprint.name.en' => ['required_with:blueprint', 'string', 'max:100'],
            'blueprint.name.bn' => ['required_with:blueprint', 'string', 'max:100'],
        ];
    }

    private static function depth(mixed $value): int
    {
        if (! is_array($value) || $value === []) {
            return 0;
        }

        return 1 + max(array_map(self::depth(...), $value));
    }
}
