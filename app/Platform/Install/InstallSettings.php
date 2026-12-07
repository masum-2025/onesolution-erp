<?php

namespace App\Platform\Install;

use App\Platform\Packaging\SectorCatalog;
use Illuminate\Validation\Rule;

/**
 * Everything one install needs, from the web form or `app:install`. The same
 * rules check both, and the same values go to .env and to the running config.
 */
final class InstallSettings
{
    /** Fields that are never shown again, logged or put back into a form. */
    public const SECRETS = ['db_password', 'redis_password', 'mail_password', 'owner_password', 'owner_password_confirmation', 'token'];

    /**
     * @param  array<string, mixed>  $values
     */
    private function __construct(public readonly array $values) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public static function from(array $input): self
    {
        $values = array_merge(self::defaults(), array_intersect_key($input, self::rules()));
        $values['app_url'] = rtrim((string) $values['app_url'], '/');
        $values['db_port'] = (int) ($values['db_port'] ?: ($values['db_driver'] === 'pgsql' ? 5432 : 3306));
        $values['demo'] = filter_var($values['demo'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $values['website_first'] = filter_var($values['website_first'] ?? true, FILTER_VALIDATE_BOOLEAN);

        $values['website_sectors'] = $values['website_sectors'] ?: null;

        return new self($values);
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'app_url' => '', 'app_env' => 'production', 'locale' => 'bn',
            'db_driver' => 'mysql', 'db_host' => '127.0.0.1', 'db_port' => '', 'db_database' => '', 'db_username' => '', 'db_password' => '',
            'services' => 'basic', 'redis_host' => '127.0.0.1', 'redis_port' => 6379, 'redis_password' => '',
            'mail_host' => '', 'mail_port' => 587, 'mail_username' => '', 'mail_password' => '', 'mail_from' => '',
            'brand_name' => (string) config('tenancy.house_partner.name', 'One Solutions'), 'brand_color' => '#2B4C9B', 'support_email' => '',
            'owner_name' => '', 'owner_email' => '', 'owner_password' => '', 'owner_password_confirmation' => '',
            'demo' => false, 'website_first' => true, 'website_sectors' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        $line = 'not_regex:/[\r\n]/';

        return [
            'app_url' => ['required', 'url:http,https', 'max:255'],
            'app_env' => ['required', Rule::in(['production', 'local'])],
            'locale' => ['required', Rule::in(['bn', 'en'])],
            'db_driver' => ['required', Rule::in(['mysql', 'pgsql'])],
            'db_host' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9.\-:\[\]_]+$/'],
            'db_port' => ['nullable', 'integer', 'between:1,65535'],
            'db_database' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'db_username' => ['required', 'string', 'max:128', $line],
            'db_password' => ['nullable', 'string', 'max:255', $line],
            'services' => ['required', Rule::in(['basic', 'redis'])],
            'redis_host' => ['nullable', 'required_if:services,redis', 'string', 'max:255', 'regex:/^[A-Za-z0-9.\-:\[\]_]+$/'],
            'redis_port' => ['nullable', 'integer', 'between:1,65535'],
            'redis_password' => ['nullable', 'string', 'max:255', $line],
            'mail_host' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9.\-]+$/'],
            'mail_port' => ['nullable', 'integer', 'between:1,65535'],
            'mail_username' => ['nullable', 'string', 'max:255', $line],
            'mail_password' => ['nullable', 'string', 'max:255', $line],
            'mail_from' => ['nullable', 'required_with:mail_host', 'email', 'max:255'],
            'brand_name' => ['required', 'string', 'max:80', $line],
            'brand_color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'support_email' => ['nullable', 'email', 'max:255'],
            'logo' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'mimetypes:image/png,image/jpeg,image/webp', 'max:1024', 'dimensions:max_width=2000,max_height=2000'],
            'owner_name' => ['required', 'string', 'max:120', $line],
            'owner_email' => ['required', 'email', 'max:255'],
            'owner_password' => ['required', 'string', 'min:12', 'max:255', 'confirmed'],
            'owner_password_confirmation' => ['required', 'string'],
            'demo' => ['nullable', 'boolean'],
            'website_first' => ['nullable', 'boolean'],
            // SHOW-1b: the sectors the website shows; none chosen means all.
            'website_sectors' => ['nullable', 'array', 'list'],
            'website_sectors.*' => ['required', 'string', 'distinct', Rule::in(array_keys(SectorCatalog::fromDataFile()->groups()))],
        ];
    }

    public function get(string $key): mixed
    {
        return $this->values[$key] ?? null;
    }

    /**
     * The .env lines this install writes (the app key and logo are added by the installer).
     *
     * @return array<string, string|null>
     */
    public function environment(): array
    {
        $v = $this->values;
        $local = $v['app_env'] === 'local';
        $redis = $v['services'] === 'redis';
        $smtp = $v['mail_host'] !== '' && $v['mail_host'] !== null;

        return [
            'APP_NAME' => $v['brand_name'],
            'APP_ENV' => $v['app_env'],
            'APP_DEBUG' => $local ? 'true' : 'false',
            'APP_URL' => $v['app_url'],
            // RELEASE-2: a guest opening the address sees the company website first ("/site").
            'MARKETING_HOME_REDIRECT' => $v['website_first'] ? 'true' : 'false',
            // The site lives inside the app ("/site") until its own domain is set; never a developer's host.
            'MARKETING_HOSTS' => '',
            'MARKETING_URL' => '',
            'APP_LOCALE' => $v['locale'],
            'PLATFORM_DEFAULT_LOCALE' => $v['locale'],
            'LOG_LEVEL' => $local ? 'debug' : 'warning',
            'DB_CONNECTION' => $v['db_driver'],
            'DB_HOST' => $v['db_host'],
            'DB_PORT' => (string) $v['db_port'],
            'DB_DATABASE' => $v['db_database'],
            'DB_USERNAME' => $v['db_username'],
            'DB_PASSWORD' => (string) $v['db_password'],
            'CACHE_STORE' => $redis ? 'redis' : 'file',
            'SESSION_DRIVER' => $redis ? 'redis' : 'file',
            'QUEUE_CONNECTION' => $redis ? 'redis' : 'database',
            'REDIS_HOST' => (string) $v['redis_host'],
            'REDIS_PORT' => (string) $v['redis_port'],
            'REDIS_PASSWORD' => ($v['redis_password'] ?? '') === '' ? 'null' : (string) $v['redis_password'],
            'SESSION_SECURE_COOKIE' => str_starts_with($v['app_url'], 'https://') ? 'true' : 'false',
            'MAIL_MAILER' => $smtp ? 'smtp' : 'log',
            'MAIL_HOST' => $smtp ? $v['mail_host'] : '127.0.0.1',
            'MAIL_PORT' => (string) $v['mail_port'],
            'MAIL_USERNAME' => $smtp && $v['mail_username'] !== '' ? $v['mail_username'] : 'null',
            'MAIL_PASSWORD' => $smtp && $v['mail_password'] !== '' ? $v['mail_password'] : 'null',
            'MAIL_FROM_ADDRESS' => $v['mail_from'] ?: ($v['support_email'] ?: 'hello@example.com'),
            'MAIL_FROM_NAME' => $v['brand_name'],
            'HOUSE_PARTNER_NAME' => $v['brand_name'],
            'BRAND_PRIMARY_COLOR' => $v['brand_color'] ?: '#2B4C9B',
            'BRAND_SUPPORT_EMAIL' => (string) $v['support_email'],
        ];
    }

    /**
     * The same settings for the running request, so migrations and seeders use
     * the new database at once.
     *
     * @return array<string, mixed>
     */
    public function runtimeConfig(): array
    {
        $v = $this->values;
        $driver = $v['db_driver'];

        return [
            'app.url' => $v['app_url'],
            'app.locale' => $v['locale'],
            'database.default' => $driver,
            "database.connections.{$driver}.host" => $v['db_host'],
            "database.connections.{$driver}.port" => $v['db_port'],
            "database.connections.{$driver}.database" => $v['db_database'],
            "database.connections.{$driver}.username" => $v['db_username'],
            "database.connections.{$driver}.password" => (string) $v['db_password'],
            'database.redis.default.host' => $v['redis_host'],
            'database.redis.default.port' => $v['redis_port'],
            'database.redis.default.password' => ($v['redis_password'] ?? '') === '' ? null : $v['redis_password'],
            // During the install itself nothing is cached or queued.
            'cache.default' => 'array',
            'queue.default' => 'sync',
            'mail.default' => 'log',
            'tenancy.house_partner.name' => $v['brand_name'],
            'branding.house.name' => $v['brand_name'],
            'branding.house.primary_color' => $v['brand_color'] ?: '#2B4C9B',
            'branding.house.support_email' => $v['support_email'] ?: null,
        ];
    }

    /**
     * Values safe to put back into the form after an error (no secrets).
     *
     * @return array<string, mixed>
     */
    public function publicValues(): array
    {
        return array_diff_key($this->values, array_flip(self::SECRETS));
    }
}
