<?php

namespace App\Platform\Install;

/**
 * Is this copy installed? Plain PHP (no container), so bootstrap/app.php can ask
 * before anything boots.
 *
 * Installed = the lock file exists, or a .env exists without INSTALLER_PENDING=true
 * (servers set up before the installer existed keep working). Pending = a fresh
 * upload with no .env, or an install that started but did not finish.
 */
final class Installation
{
    public const LOCK = 'storage/app/installed.lock';

    public const TOKEN = 'storage/app/install-token.txt';

    public const PENDING_KEY = 'INSTALLER_PENDING';

    public function __construct(private readonly string $basePath) {}

    public static function at(string $basePath): self
    {
        return new self(rtrim($basePath, '/\\'));
    }

    public function pending(): bool
    {
        if ($this->locked()) {
            return false;
        }
        $env = $this->envPath();
        if (! is_file($env)) {
            return true;
        }

        return (bool) preg_match('/^'.self::PENDING_KEY.'\s*=\s*"?true"?\s*$/mi', (string) file_get_contents($env));
    }

    public function locked(): bool
    {
        return is_file($this->path(self::LOCK));
    }

    /**
     * Marks the copy installed. Only the time and the release number are kept:
     * no names, e-mails or secrets.
     */
    public function lock(): void
    {
        $this->writeLock(['installed_at' => gmdate('c'), 'version' => $this->codeVersion()]);
    }

    /**
     * The release the database was last installed or upgraded to (null: before versions existed).
     */
    public function installedVersion(): ?string
    {
        $data = $this->lockData();

        return isset($data['version']) && is_string($data['version']) ? $data['version'] : null;
    }

    /**
     * Records that the database now matches this release (app:upgrade).
     */
    public function recordVersion(string $version): void
    {
        $data = $this->lockData() + ['installed_at' => gmdate('c')];
        $this->writeLock(['version' => $version, 'upgraded_at' => gmdate('c')] + $data);
    }

    /**
     * The release of the code on disk (VERSION file), or null.
     */
    public function codeVersion(): ?string
    {
        $file = $this->path('VERSION');
        $value = is_file($file) ? trim((string) file_get_contents($file)) : '';

        return $value === '' ? null : $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function lockData(): array
    {
        $file = $this->path(self::LOCK);
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($data) ? $data : [];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function writeLock(array $data): void
    {
        $this->ensureDirectory(dirname($this->path(self::LOCK)));
        file_put_contents($this->path(self::LOCK), json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    }

    /**
     * The secret a web install must type, kept in a file only the server owner can
     * open (File Manager or SSH). Made on first use.
     */
    public function token(): string
    {
        $file = $this->path(self::TOKEN);
        if (! is_file($file) || trim((string) file_get_contents($file)) === '') {
            $this->ensureDirectory(dirname($file));
            file_put_contents($file, bin2hex(random_bytes(16))."\n");
        }

        return trim((string) file_get_contents($file));
    }

    public function forgetToken(): void
    {
        if (is_file($this->path(self::TOKEN))) {
            unlink($this->path(self::TOKEN));
        }
    }

    public function envPath(): string
    {
        return $this->path('.env');
    }

    public function path(string $relative): string
    {
        return $this->basePath.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    private function ensureDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }
    }
}
