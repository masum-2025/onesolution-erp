<?php

namespace App\Platform\Release;

use InvalidArgumentException;

/**
 * A release number MAJOR.MINOR.PATCH (semantic versioning). The VERSION file at
 * the project root is the only source; config('app.version') reads it.
 */
final class Version
{
    public const FILE = 'VERSION';

    private function __construct(
        public readonly int $major,
        public readonly int $minor,
        public readonly int $patch,
    ) {}

    public static function parse(string $value): self
    {
        if (! preg_match('/^v?(0|[1-9]\d{0,3})\.(0|[1-9]\d{0,3})\.(0|[1-9]\d{0,3})$/', trim($value), $m)) {
            throw new InvalidArgumentException("Not a version number: \"{$value}\". Use MAJOR.MINOR.PATCH, for example 1.2.0.");
        }

        return new self((int) $m[1], (int) $m[2], (int) $m[3]);
    }

    public static function isValid(string $value): bool
    {
        try {
            self::parse($value);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * The version in the VERSION file, or null when the file is missing or broken.
     */
    public static function current(string $basePath): ?self
    {
        $file = rtrim($basePath, '/\\').DIRECTORY_SEPARATOR.self::FILE;
        if (! is_file($file)) {
            return null;
        }
        $value = trim((string) file_get_contents($file));

        return self::isValid($value) ? self::parse($value) : null;
    }

    /**
     * patch | minor | major, or an exact number.
     */
    public function next(string $bump): self
    {
        return match ($bump) {
            'patch' => new self($this->major, $this->minor, $this->patch + 1),
            'minor' => new self($this->major, $this->minor + 1, 0),
            'major' => new self($this->major + 1, 0, 0),
            default => self::parse($bump),
        };
    }

    public function compare(self $other): int
    {
        return [$this->major, $this->minor, $this->patch] <=> [$other->major, $other->minor, $other->patch];
    }

    public function greaterThan(self $other): bool
    {
        return $this->compare($other) > 0;
    }

    public function tag(): string
    {
        return 'v'.$this;
    }

    public function __toString(): string
    {
        return "{$this->major}.{$this->minor}.{$this->patch}";
    }
}
