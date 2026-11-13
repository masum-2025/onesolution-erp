<?php

namespace Modules\Notices\Services;

use App\Platform\Notifications\Services\SmsText;
use App\Platform\Support\MoneyText;

/**
 * Fields a notice may use, written {field} in its title or body and filled
 * in for each person: their name and, for students and guardians, the
 * student's name, class, section, roll and what they owe (with fees on).
 * Any other {word} is refused when the notice is saved.
 */
class Fields
{
    public const ALL = ['name', 'organization', 'student_name', 'class', 'section', 'roll', 'due_amount'];

    /** Fields about one student: never on a public website notice. */
    public const PERSONAL = ['name', 'student_name', 'class', 'section', 'roll', 'due_amount'];

    /** Width a field is counted at in the SMS estimate (the real text is known only when sent). */
    private const ESTIMATE_WIDTH = ['name' => 20, 'organization' => 30, 'student_name' => 20, 'class' => 10, 'section' => 4, 'roll' => 3, 'due_amount' => 12];

    /** @return list<string> Fields used in a text. */
    public static function used(string $text): array
    {
        preg_match_all('/\{([a-z_]+)\}/', $text, $matches);

        return array_values(array_unique($matches[1]));
    }

    /** @return list<string> Fields in a text that are not allowed. */
    public static function unknown(string $text): array
    {
        return array_values(array_diff(self::used($text), self::ALL));
    }

    /**
     * The text for one person: each field filled in; a field with no value
     * (a staff member's {student_name}) becomes empty.
     *
     * @param  array<string, mixed>  $values  name, organization, student_name, roll, due_minor; class and section per language
     */
    public static function fill(string $text, array $values, string $locale, ?string $currency): string
    {
        $filled = [];
        foreach (self::ALL as $field) {
            $filled['{'.$field.'}'] = match ($field) {
                'class', 'section' => (string) self::localized($values[$field] ?? null, $locale),
                'due_amount' => isset($values['due_minor']) && $currency !== null ? MoneyText::format((int) $values['due_minor'], $currency, $locale) : '',
                default => (string) ($values[$field] ?? ''),
            };
        }

        return strtr($text, $filled);
    }

    /** SMS parts of a text with its fields counted at a typical width (Bangla: 70 a part, 67 when split). */
    public static function estimateParts(string $text): int
    {
        $sample = [];
        foreach (self::ESTIMATE_WIDTH as $field => $width) {
            // A Bangla text stays Unicode; an English one stays GSM.
            $sample['{'.$field.'}'] = str_repeat(SmsText::isUnicode($text) ? 'ক' : 'x', $width);
        }

        return SmsText::segments(strtr($text, $sample));
    }

    private static function localized(mixed $value, string $locale): ?string
    {
        if (! is_array($value)) {
            return $value === null ? null : (string) $value;
        }

        return $value[$locale] ?? $value['en'] ?? (reset($value) ?: null);
    }
}
