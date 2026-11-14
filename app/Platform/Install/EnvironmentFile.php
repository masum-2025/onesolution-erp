<?php

namespace App\Platform\Install;

use RuntimeException;

/**
 * Writes KEY=value pairs into .env, keeping every other line (comments, keys the
 * installer does not know). Starts from .env.example when there is no .env yet.
 * Values are quoted so passwords with spaces, quotes, # or $ survive as typed.
 */
final class EnvironmentFile
{
    public function __construct(private readonly string $path, private readonly ?string $template = null) {}

    /**
     * @param  array<string, string|null>  $values  null removes the key
     */
    public function write(array $values): void
    {
        $lines = preg_split('/\r\n|\n|\r/', $this->current());
        $pending = $values;

        foreach ($lines as $index => $line) {
            if (! preg_match('/^\s*([A-Z0-9_]+)\s*=/', $line, $match) || ! array_key_exists($match[1], $values)) {
                continue;
            }
            $key = $match[1];
            if (! array_key_exists($key, $pending)) {
                // A second line for a key already written: drop it so one value wins.
                unset($lines[$index]);

                continue;
            }
            if ($values[$key] === null) {
                unset($lines[$index]);
            } else {
                $lines[$index] = $key.'='.self::quote($values[$key]);
            }
            unset($pending[$key]);
        }

        $lines = array_values($lines);
        while ($lines !== [] && trim(end($lines)) === '') {
            array_pop($lines);
        }
        foreach ($pending as $key => $value) {
            if ($value !== null) {
                $lines[] = $key.'='.self::quote($value);
            }
        }

        $temporary = $this->path.'.tmp-'.bin2hex(random_bytes(4));
        if (file_put_contents($temporary, implode("\n", $lines)."\n") === false || ! rename($temporary, $this->path)) {
            @unlink($temporary);

            throw new RuntimeException('install.errors.env_not_writable');
        }
    }

    public static function quote(string $value): string
    {
        if (preg_match('/[\r\n]/', $value)) {
            throw new RuntimeException('install.errors.env_newline');
        }
        if ($value === '' || preg_match('/^[A-Za-z0-9_.\/:@,+\-]+$/', $value)) {
            return $value;
        }
        // Single quotes are literal in phpdotenv (no ${} expansion, no escapes).
        if (! str_contains($value, "'")) {
            return "'".$value."'";
        }

        return '"'.str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], $value).'"';
    }

    private function current(): string
    {
        if (is_file($this->path)) {
            return (string) file_get_contents($this->path);
        }

        return $this->template !== null && is_file($this->template) ? (string) file_get_contents($this->template) : '';
    }
}
