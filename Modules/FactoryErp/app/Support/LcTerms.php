<?php

namespace Modules\FactoryErp\Support;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * The terms of a master or BTB L/C that change only through an amendment
 * (where the company asks for approval), and what a change would do: field
 * → old and new, in plain values (dates Y-m-d, money in minor units).
 */
final class LcTerms
{
    public const MASTER = ['amount_minor', 'tolerance_bp', 'latest_ship_on', 'expires_on', 'partial_allowed', 'transshipment_allowed', 'port_loading', 'port_discharge', 'payment_days'];

    public const BTB = ['amount_minor', 'expires_on', 'usance_days'];

    private const DATES = ['latest_ship_on', 'expires_on'];

    private const FLAGS = ['partial_allowed', 'transshipment_allowed'];

    private const NUMBERS = ['amount_minor', 'tolerance_bp', 'payment_days', 'usance_days'];

    /** @return list<string> */
    public static function fields(string $kind): array
    {
        return $kind === 'btb' ? self::BTB : self::MASTER;
    }

    public static function value(Model $lc, string $field): mixed
    {
        $value = $lc->getAttribute($field);

        return $value instanceof DateTimeInterface ? $value->format('Y-m-d') : $value;
    }

    public static function normal(string $field, mixed $value): mixed
    {
        return match (true) {
            $value === null => null,
            in_array($field, self::FLAGS, true) => (bool) $value,
            in_array($field, self::NUMBERS, true) => (int) $value,
            in_array($field, self::DATES, true) => (string) $value,
            default => trim((string) $value) === '' ? null : trim((string) $value),
        };
    }

    /**
     * What the data would change among the fields: field => [old, new].
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $fields
     * @return array<string, array{old: mixed, new: mixed}>
     */
    public static function diff(Model $lc, array $data, array $fields): array
    {
        $changes = [];
        foreach ($fields as $field) {
            if (! array_key_exists($field, $data)) {
                continue;
            }
            $old = self::normal($field, self::value($lc, $field));
            $new = self::normal($field, $data[$field]);
            if ($old !== $new) {
                $changes[$field] = ['old' => $old, 'new' => $new];
            }
        }

        return $changes;
    }
}
