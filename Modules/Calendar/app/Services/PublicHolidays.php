<?php

namespace Modules\Calendar\Services;

/**
 * A country's public holidays of a year, from the data files in
 * database/data/public-holidays/{COUNTRY}-{YEAR}.php (data, not code: a new
 * year or country is a new file). Days that follow the moon are marked as
 * estimates; an institution changes them while importing.
 */
class PublicHolidays
{
    public const FOLDER = 'database/data/public-holidays';

    /**
     * @return array{country: string, year: int, source: string, days: list<array{key: string, on: string, ends_on: string, kind: string, moon: bool, name: array<string, string>}>}|null
     */
    public function list(string $country, int $year): ?array
    {
        $country = strtoupper($country);
        if (preg_match('/^[A-Z]{2}$/', $country) !== 1 || $year < 2000 || $year > 2100) {
            return null;
        }
        $file = base_path(self::FOLDER."/{$country}-{$year}.php");
        if (! is_file($file)) {
            return null;
        }
        $data = require $file;

        return [
            'country' => $country, 'year' => $year, 'source' => (string) ($data['source'] ?? ''),
            'days' => array_map(fn (array $day) => [
                'key' => (string) $day['key'], 'on' => (string) $day['on'], 'ends_on' => (string) ($day['ends_on'] ?? $day['on']),
                'kind' => (string) ($day['kind'] ?? 'national'), 'moon' => (bool) ($day['moon'] ?? false), 'name' => (array) $day['name'],
            ], $data['days'] ?? []),
        ];
    }

    /** @return list<int> Years with a list for the country. */
    public function years(string $country): array
    {
        $country = strtoupper($country);
        if (preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            return [];
        }
        $years = array_map(fn (string $file) => (int) substr(basename($file, '.php'), 3), glob(base_path(self::FOLDER."/{$country}-*.php")) ?: []);
        sort($years);

        return $years;
    }
}
