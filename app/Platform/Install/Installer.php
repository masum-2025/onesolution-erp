<?php

namespace App\Platform\Install;

use App\Models\User;
use App\Platform\Demo\Services\Demos;
use App\Platform\Marketing\Services\Websites;
use App\Platform\Tenancy\Models\Partner;
use App\Platform\Tenancy\Models\PartnerUser;
use Closure;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Installs a fresh copy: checks the database (and Redis), writes .env, builds the
 * tables, adds what every install needs, makes the platform owner, then locks
 * the installer. It never empties a database: one that already has users is refused.
 */
final class Installer
{
    public function __construct(private readonly Installation $installation) {}

    /**
     * Connects with the given settings and counts the users already there.
     *
     * @throws InstallException
     */
    public function checkDatabase(InstallSettings $settings): int
    {
        $driver = $settings->get('db_driver');
        config(['database.connections.install_probe' => array_merge((array) config("database.connections.{$driver}"), [
            'host' => $settings->get('db_host'), 'port' => $settings->get('db_port'), 'database' => $settings->get('db_database'),
            'username' => $settings->get('db_username'), 'password' => (string) $settings->get('db_password'),
        ])]);

        try {
            $connection = DB::connection('install_probe');
            $connection->getPdo();

            return Schema::connection('install_probe')->hasTable('users') ? $connection->table('users')->count() : 0;
        } catch (Throwable $e) {
            throw new InstallException('install.errors.database', 'db_host', $this->clean($e->getMessage(), $settings));
        } finally {
            DB::purge('install_probe');
        }
    }

    /**
     * @throws InstallException
     */
    public function checkRedis(InstallSettings $settings): void
    {
        if ($settings->get('services') !== 'redis') {
            return;
        }
        try {
            $redis = new RedisManager(app(), (string) config('database.redis.client', 'phpredis'), ['options' => [], 'default' => [
                'host' => $settings->get('redis_host'), 'port' => $settings->get('redis_port'),
                'password' => ($settings->get('redis_password') ?? '') === '' ? null : $settings->get('redis_password'), 'database' => 0,
            ]]);
            $redis->connection()->ping();
        } catch (Throwable $e) {
            throw new InstallException('install.errors.redis', 'redis_host', $this->clean($e->getMessage(), $settings));
        }
    }

    /**
     * @param  Closure(string): void|null  $progress  told the name of each finished step
     *
     * @throws InstallException
     */
    public function run(InstallSettings $settings, ?UploadedFile $logo = null, ?Closure $progress = null): User
    {
        if (! $this->installation->pending()) {
            throw new InstallException('install.errors.already_installed');
        }
        @set_time_limit(0);
        ignore_user_abort(true);
        $step = $progress ?? static function (string $name): void {};

        if ($this->checkDatabase($settings) > 0) {
            throw new InstallException('install.errors.database_has_users', 'db_database');
        }
        $this->checkRedis($settings);
        $step('checks');

        // A retried install keeps the key it already wrote.
        $key = (string) config('app.key') ?: 'base64:'.base64_encode(random_bytes(32));
        $environment = $settings->environment() + ['APP_KEY' => $key, Installation::PENDING_KEY => 'true'];
        $runtime = $settings->runtimeConfig() + ['app.key' => $key];
        if ($logo !== null) {
            $url = $this->storeLogo($logo);
            $environment += ['BRAND_LOGO_URL' => $url, 'BRAND_MARK_URL' => $url];
            $runtime += ['branding.house.logo_url' => $url, 'branding.house.mark_url' => $url];
        }
        $this->environmentFile()->write($environment);
        config($runtime);
        DB::purge();
        app()->forgetInstance('encrypter');
        Facade::clearResolvedInstance('encrypter');
        $step('environment');

        $this->artisan('migrate', ['--force' => true]);
        $step('tables');

        foreach (DatabaseSeeder::BASE as $seeder) {
            $this->artisan('db:seed', ['--class' => $seeder, '--force' => true]);
        }
        $step('data');

        $owner = $this->createOwner($settings);
        // RELEASE-2: the read-only product demos ("/demo/{product}"); on a developer's own
        // copy (local) the demo people keep their known passwords.
        if ($settings->get('demo')) {
            app(Demos::class)->prepare($owner, keepLogins: $settings->get('app_env') === 'local');
        }
        $step('owner');

        $this->environmentFile()->write([Installation::PENDING_KEY => null]);
        $this->installation->lock();
        $this->installation->forgetToken();
        $step('done');

        return $owner;
    }

    /**
     * Marks a server that was set up by hand as installed.
     */
    public function markInstalled(): void
    {
        $this->installation->lock();
        $this->installation->forgetToken();
    }

    private function createOwner(InstallSettings $settings): User
    {
        $house = Partner::query()->where('is_house', true)->firstOrFail();

        $owner = DB::transaction(function () use ($settings, $house) {
            $owner = User::query()->forceCreate([
                'name' => $settings->get('owner_name'),
                'email' => Str::lower((string) $settings->get('owner_email')),
                'password' => $settings->get('owner_password'),
                'email_verified_at' => now(),
            ]);
            PartnerUser::query()->firstOrCreate(['partner_id' => $house->id, 'user_id' => $owner->id], ['role' => 'owner', 'status' => 'active']);

            return $owner;
        });

        // The platform's own website, made from the starter like the demo house. Not
        // worth failing the install for: it can be made later in the partner console.
        try {
            $websites = app(Websites::class);
            if ($websites->of($house) === null) {
                $websites->start($house, $owner, $settings->get('website_sectors'), (bool) $settings->get('demo'));
            }
        } catch (Throwable $e) {
            report($e);
        }

        return $owner;
    }

    private function storeLogo(UploadedFile $logo): string
    {
        $extension = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'][$logo->getMimeType()] ?? null;
        if ($extension === null || @getimagesize($logo->getRealPath()) === false) {
            throw new InstallException('install.errors.logo', 'logo');
        }
        $folder = $this->installation->path('public/brand/house');
        if (! is_dir($folder) && ! @mkdir($folder, 0755, true)) {
            throw new InstallException('install.errors.logo_folder', 'logo');
        }
        $name = 'logo-'.Str::lower(Str::random(12)).'.'.$extension;
        $logo->move($folder, $name);

        return '/brand/house/'.$name;
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function artisan(string $command, array $parameters): void
    {
        try {
            $code = Artisan::call($command, $parameters);
        } catch (Throwable $e) {
            report($e);

            throw new InstallException('install.errors.step_failed', 'install', $command.': '.Str::limit($e->getMessage(), 300));
        }
        if ($code !== 0) {
            throw new InstallException('install.errors.step_failed', 'install', $command.': '.Str::limit(trim(Artisan::output()), 300));
        }
    }

    private function environmentFile(): EnvironmentFile
    {
        return new EnvironmentFile($this->installation->envPath(), $this->installation->path('.env.example'));
    }

    /**
     * The server's own error text, without any password typed in the form.
     */
    private function clean(string $message, InstallSettings $settings): string
    {
        foreach (InstallSettings::SECRETS as $field) {
            $secret = (string) $settings->get($field);
            if ($secret !== '') {
                $message = str_replace($secret, '***', $message);
            }
        }

        return Str::limit($message, 300);
    }
}
