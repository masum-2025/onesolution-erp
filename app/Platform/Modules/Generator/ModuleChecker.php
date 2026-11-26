<?php

namespace App\Platform\Modules\Generator;

use App\Platform\Modules\ModuleRegistry;
use Symfony\Component\Finder\Finder;
use Throwable;

/**
 * Checks a module's files against the platform's rules (CLAUDE.md §3), the
 * ones a reader can miss: a sector or country written into code, a text in
 * English without Bangla (or the other way), money kept as a fraction, and
 * raw SQL. Works on files in memory (what make:erp-module is about to write)
 * or on a module folder (module:check). Reads only; each problem says where
 * and what to do instead.
 *
 * Sector keys come from the module manifests and countries from the country
 * data, so a new sector or country is checked without changing this class.
 */
class ModuleChecker
{
    public const RAW_SQL = '/DB::(raw|statement|unprepared|select|insert|update|delete)\(|->(whereRaw|orWhereRaw|selectRaw|orderByRaw|havingRaw|groupByRaw|fromRaw|joinRaw)\(|->raw\(/';

    /** Words that make a line about money (a fraction there is a bug). */
    private const MONEY_WORDS = '/amount|price|total|money|cost|fee|salary|balance|paid|due|rate_minor|minor/i';

    /**
     * @param  list<string>  $sectors  Sector keys (school, pharmacy, …).
     * @param  list<string>  $countries  ISO country codes (BD, IN, …).
     */
    public function __construct(private array $sectors, private array $countries) {}

    /** Sectors the installed modules name, and the countries the platform has data for. */
    public static function forApp(ModuleRegistry $registry): self
    {
        $sectors = [];
        foreach ($registry->all() as $module) {
            array_push($sectors, ...$module->sectors);
        }
        $countries = array_map(fn (string $file) => pathinfo($file, PATHINFO_FILENAME), glob(rtrim((string) config('countries.path'), '/\\').'/*.php') ?: []);

        return new self(array_values(array_diff(array_unique($sectors), ['*'])), $countries);
    }

    /**
     * Every file of a module folder, as path (from the root, "/") => contents.
     *
     * @return array<string, string>
     */
    public static function read(string $root, string $module): array
    {
        $folder = rtrim($root, '/\\')."/Modules/{$module}";
        if (! is_dir($folder)) {
            return [];
        }
        $files = [];
        foreach ((new Finder)->files()->in($folder)->exclude(['node_modules', 'vendor'])->name(['*.php', '*.js', '*.vue', '*.json']) as $file) {
            $files["Modules/{$module}/".str_replace('\\', '/', $file->getRelativePathname())] = $file->getContents();
        }
        ksort($files);

        return $files;
    }

    /**
     * @param  string  $key  The module's key (its text namespace: "fleet::…").
     * @param  array<string, string>  $files  path => contents
     * @return list<array{file: string, line: int, check: string, message: string}>
     */
    public function check(string $key, array $files): array
    {
        $problems = [];
        foreach ($files as $path => $contents) {
            if ($this->isCode($path)) {
                array_push($problems, ...$this->sectorsAndCountries($path, $contents));
            }
            if (str_ends_with($path, '.php')) {
                array_push($problems, ...$this->money($path, $contents), ...$this->rawSql($path, $contents));
            }
        }
        array_push($problems, ...$this->texts($key, $files));

        return $problems;
    }

    /** @param  list<array{file: string, line: int, check: string, message: string}>  $problems */
    public static function describe(array $problems): string
    {
        return implode("\n", array_map(fn (array $problem) => " - {$problem['file']}".($problem['line'] > 0 ? ":{$problem['line']}" : '')." [{$problem['check']}] {$problem['message']}", $problems));
    }

    /** App code and screens (not texts, data, tests or the manifest, which declares its sectors). */
    private function isCode(string $path): bool
    {
        foreach (['/lang/', '/database/', '/tests/', '/locales/'] as $part) {
            if (str_contains($path, $part)) {
                return false;
            }
        }

        return preg_match('/\.(php|js|vue)$/', $path) === 1 && ! preg_match('#/(manifest|module)\.php$#', $path);
    }

    /** @return list<array{file: string, line: int, check: string, message: string}> */
    private function sectorsAndCountries(string $path, string $contents): array
    {
        $found = [];
        foreach ($this->lines($contents) as $number => $line) {
            if (! preg_match('/sector|country/i', $line) || ! preg_match('/[=!]==?|in_array\(|\bmatch\b|\bcase\s|\.includes\(/', $line)) {
                continue;
            }
            preg_match_all('/[\'"]([A-Za-z_]+)[\'"]/', $line, $literals);
            foreach ($literals[1] as $literal) {
                $what = in_array($literal, $this->sectors, true) ? 'sector' : (in_array($literal, $this->countries, true) ? 'country' : null);
                if ($what !== null) {
                    $found[] = $this->problem($path, $number, 'hardcoded', "The {$what} \"{$literal}\" is written into the code. Use a rule (Rules::get('module.rule_key')), the module's sectors in its manifest, or a setting instead.");
                }
            }
        }

        return $found;
    }

    /** @return list<array{file: string, line: int, check: string, message: string}> */
    private function money(string $path, string $contents): array
    {
        $found = [];
        $migration = str_contains($path, '/database/migrations/');
        foreach ($this->lines($contents) as $number => $line) {
            // A money column (by its name) as a fraction; other measures (a lab range) may be decimals.
            $column = $migration && preg_match('/->(float|double|decimal|unsignedDecimal)\(/', $line) && preg_match(self::MONEY_WORDS, $line);
            // A model cast (rule types in a manifest are not casts).
            $cast = str_contains($path, '/Models/') && preg_match('/=>\s*[\'"](float|double|decimal(:\d+)?)[\'"]/', $line) && preg_match(self::MONEY_WORDS, $line);
            $fraction = preg_match('/\(float\)|floatval\(/', $line) && preg_match(self::MONEY_WORDS, $line);
            if ($column || $cast || $fraction) {
                $found[] = $this->problem($path, $number, 'float', 'A number kept as a fraction. Keep money as whole minor units (bigInteger) with its currency code, and quantities as whole thousandths.');
            }
        }

        return $found;
    }

    /** @return list<array{file: string, line: int, check: string, message: string}> */
    private function rawSql(string $path, string $contents): array
    {
        $found = [];
        foreach ($this->lines($contents) as $number => $line) {
            if (preg_match(self::RAW_SQL, $line)) {
                $found[] = $this->problem($path, $number, 'raw_sql', 'Raw SQL. Use Eloquent or the query builder; if it cannot be avoided, put it behind an interface with MySQL and PostgreSQL versions.');
            }
        }

        return $found;
    }

    /**
     * The same keys in English and Bangla (PHP text files and screen JSON),
     * and every literal __('key::file.text') of the module there.
     *
     * @param  array<string, string>  $files
     * @return list<array{file: string, line: int, check: string, message: string}>
     */
    private function texts(string $key, array $files): array
    {
        $found = [];
        $texts = [];
        foreach ($files as $path => $contents) {
            if (preg_match('#/lang/(en|bn)/([\w-]+)\.php$#', $path, $match)) {
                $texts['php'][$match[2]][$match[1]] = [$path, $this->flat($this->phpArray($contents))];
            } elseif (preg_match('#/locales/(en|bn)/([\w-]+)\.json$#', $path, $match)) {
                $texts['json'][$match[2]][$match[1]] = [$path, $this->flat(json_decode($contents, true) ?: [])];
            }
        }
        foreach ($texts as $byName) {
            foreach ($byName as $locales) {
                foreach (['en' => 'bn', 'bn' => 'en'] as $from => $to) {
                    if (! isset($locales[$from])) {
                        continue;
                    }
                    [$fromPath, $keys] = $locales[$from];
                    if (! isset($locales[$to])) {
                        $found[] = $this->problem(str_replace("/{$from}/", "/{$to}/", $fromPath), -1, 'texts', "Missing: the {$to} file next to {$fromPath}. Write every text in both English and Bangla.");

                        continue;
                    }
                    foreach (array_diff(array_keys($keys), array_keys($locales[$to][1])) as $missing) {
                        $found[] = $this->problem($locales[$to][0], -1, 'texts', "\"{$missing}\" is in {$from} but not here. Add it in ".($to === 'bn' ? 'Bangla' : 'English').'.');
                    }
                }
            }
        }

        $english = [];
        foreach ($texts['php'] ?? [] as $name => $locales) {
            foreach (array_keys($locales['en'][1] ?? []) as $text) {
                $english["{$key}::{$name}.{$text}"] = true;
            }
        }
        foreach ($files as $path => $contents) {
            if (! str_ends_with($path, '.php') || str_contains($path, '/lang/')) {
                continue;
            }
            foreach ($this->lines($contents) as $number => $line) {
                preg_match_all('/__\(\s*[\'"]('.preg_quote($key, '/').'::[\w.-]+)[\'"](?!\s*\.)/', $line, $used);
                foreach ($used[1] as $text) {
                    // A group of texts ("key::file.states") read whole is fine too; a key joined from parts is not checked.
                    $group = array_filter(array_keys($english), fn (string $known) => str_starts_with($known, $text.'.'));
                    if (! isset($english[$text]) && $group === [] && ! str_ends_with($text, '.')) {
                        $found[] = $this->problem($path, $number, 'texts', "The text \"{$text}\" is in no text file. Add it to lang/en and lang/bn.");
                    }
                }
            }
        }

        return $found;
    }

    /** @return array<mixed> A text file's array (files in memory are read through a temporary copy). */
    private function phpArray(string $contents): array
    {
        $file = tempnam(sys_get_temp_dir(), 'mc');
        try {
            file_put_contents($file, $contents);
            $array = (static fn () => require $file)();

            return is_array($array) ? $array : [];
        } catch (Throwable) {
            return [];
        } finally {
            @unlink($file);
        }
    }

    /**
     * @param  array<mixed>  $array
     * @return array<string, true> "a.b.c" => true for each leaf
     */
    private function flat(array $array, string $prefix = ''): array
    {
        $keys = [];
        foreach ($array as $name => $value) {
            if (is_array($value) && $value !== []) {
                $keys += $this->flat($value, "{$prefix}{$name}.");
            } else {
                $keys["{$prefix}{$name}"] = true;
            }
        }

        return $keys;
    }

    /** @return array<int, string> Lines (0-based), comments left out. */
    private function lines(string $contents): array
    {
        return array_filter(preg_split('/\R/', $contents), fn (string $line) => ! preg_match('#^\s*(//|\*|/\*|\#)#', $line));
    }

    /** @return array{file: string, line: int, check: string, message: string} */
    private function problem(string $path, int $index, string $check, string $message): array
    {
        return ['file' => $path, 'line' => $index + 1, 'check' => $check, 'message' => $message];
    }
}
