<?php

namespace App\Platform\Install;

use Predis\Client;

/**
 * What the server needs before installing. Each check has a translation key
 * that says what to do when it fails.
 */
final class Requirements
{
    public const PHP_MINIMUM = '8.3.0';

    public const EXTENSIONS = ['pdo', 'mbstring', 'openssl', 'tokenizer', 'dom', 'ctype', 'fileinfo', 'curl', 'sodium', 'bcmath', 'intl'];

    public function __construct(private readonly Installation $installation) {}

    /**
     * @return list<array{key: string, label: string, ok: bool, required: bool}>
     */
    public function checks(): array
    {
        $checks = [[
            'key' => 'php', 'label' => 'PHP '.PHP_VERSION.' (≥ '.self::PHP_MINIMUM.')',
            'ok' => version_compare(PHP_VERSION, self::PHP_MINIMUM, '>='), 'required' => true,
        ]];

        foreach (self::EXTENSIONS as $extension) {
            $checks[] = ['key' => 'extension', 'label' => $extension, 'ok' => extension_loaded($extension), 'required' => true];
        }
        $checks[] = ['key' => 'database_driver', 'label' => 'pdo_mysql / pdo_pgsql', 'ok' => extension_loaded('pdo_mysql') || extension_loaded('pdo_pgsql'), 'required' => true];

        foreach (['storage', 'storage/app', 'storage/framework', 'storage/logs', 'bootstrap/cache'] as $folder) {
            $checks[] = ['key' => 'writable', 'label' => $folder, 'ok' => is_writable($this->installation->path($folder)), 'required' => true];
        }
        $env = $this->installation->envPath();
        $checks[] = ['key' => 'writable', 'label' => '.env', 'ok' => is_file($env) ? is_writable($env) : is_writable(dirname($env)), 'required' => true];

        // Not blocking: a logo can be added later, and Redis is optional.
        $checks[] = ['key' => 'frontend', 'label' => 'public/build', 'ok' => is_file($this->installation->path('public/build/manifest.json')), 'required' => false];
        $checks[] = ['key' => 'logo_folder', 'label' => 'public/brand/house', 'ok' => is_writable($this->installation->path('public/brand/house')), 'required' => false];
        $checks[] = ['key' => 'redis', 'label' => 'redis', 'ok' => extension_loaded('redis') || class_exists(Client::class), 'required' => false];

        return $checks;
    }

    public function passed(): bool
    {
        foreach ($this->checks() as $check) {
            if ($check['required'] && ! $check['ok']) {
                return false;
            }
        }

        return true;
    }
}
