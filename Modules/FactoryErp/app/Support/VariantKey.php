<?php

namespace Modules\FactoryErp\Support;

use Modules\FactoryErp\Exceptions\FactoryException;
use Modules\FactoryErp\Models\Style;

/**
 * One variant of a product as a string: its values in the style's attribute
 * order joined by "|" ("M|Navy" for Size, Colour; "Oak|Matt|180" for Wood,
 * Finish, Size; "" for a product without attributes). The order comes from
 * the style itself (variant_values), so changing an attribute set later
 * never changes the keys already written. Values never hold "|".
 *
 * A pattern (BOM lines) may leave values empty: "|Navy" is every size in Navy.
 */
final class VariantKey
{
    public const SEPARATOR = '|';

    /** Attributes a set (and so a style) may have. */
    public const MAX_ATTRIBUTES = 3;

    /**
     * The style's attributes with their values, in order.
     *
     * @return list<array{code: string, values: list<string>}>
     */
    public static function axes(Style $style): array
    {
        return array_values($style->variant_values ?? []);
    }

    /**
     * The key of one whole variant: a value of the style for each of its attributes.
     *
     * @param  array<string, mixed>  $variant  {"size": "M", "color": "Navy"}
     */
    public static function of(Style $style, array $variant): string
    {
        return self::build($style, $variant, false) ?? '';
    }

    /**
     * A pattern for some attributes (the others empty); null when it names none (every variant).
     *
     * @param  array<string, mixed>  $variant  {"color": "Navy"}
     */
    public static function pattern(Style $style, array $variant): ?string
    {
        return self::build($style, $variant, true);
    }

    /** Whether a variant key is one a pattern covers (null covers all). */
    public static function matches(?string $pattern, string $key): bool
    {
        if ($pattern === null) {
            return true;
        }
        $have = explode(self::SEPARATOR, $key);
        foreach (explode(self::SEPARATOR, $pattern) as $index => $value) {
            if ($value !== '' && ($have[$index] ?? null) !== $value) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> The values in a key, in order. */
    public static function values(string $key): array
    {
        return $key === '' ? [] : explode(self::SEPARATOR, $key);
    }

    /**
     * Keys in the style's own order: by the first attribute's values as the
     * style lists them (S, M, L, XL), then the next; a value the style no
     * longer has goes last.
     *
     * @param  list<string>  $keys
     * @return list<string>
     */
    public static function sort(Style $style, array $keys): array
    {
        $positions = array_map(fn (array $axis) => array_flip(array_map('strval', $axis['values'] ?? [])), self::axes($style));
        $rank = fn (string $key) => array_map(fn (string $value, int $index) => $positions[$index][$value] ?? PHP_INT_MAX, self::values($key), array_keys(self::values($key)));
        usort($keys, fn (string $a, string $b) => $rank($a) <=> $rank($b));

        return $keys;
    }

    /** How people read a key: "M / Navy" ("" for a product without attributes). */
    public static function label(string $key): string
    {
        return implode(' / ', array_filter(self::values($key), fn (string $value) => $value !== ''));
    }

    /**
     * @param  array<string, mixed>  $variant
     */
    private static function build(Style $style, array $variant, bool $partial): ?string
    {
        $axes = self::axes($style);
        foreach (array_keys($variant) as $code) {
            if (! in_array($code, array_column($axes, 'code'), true)) {
                throw FactoryException::notInStyle((string) $code);
            }
        }
        $parts = [];
        foreach ($axes as $axis) {
            $value = $variant[$axis['code']] ?? null;
            if ($partial && ($value === null || $value === '')) {
                $parts[] = '';

                continue;
            }
            if (! is_string($value) || ! in_array($value, $axis['values'], true)) {
                throw FactoryException::notInStyle(is_string($value) ? $value : $axis['code']);
            }
            $parts[] = $value;
        }
        if ($partial && implode('', $parts) === '') {
            return null;
        }

        return implode(self::SEPARATOR, $parts);
    }
}
