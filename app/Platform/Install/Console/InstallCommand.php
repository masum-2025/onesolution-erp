<?php

namespace App\Platform\Install\Console;

use App\Platform\Install\Installation;
use App\Platform\Install\Installer;
use App\Platform\Install\InstallException;
use App\Platform\Install\InstallSettings;
use App\Platform\Install\Requirements;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\password;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

/**
 * Installs from the terminal (local machines and VPS). Asks each value, or takes
 * it from --option (for scripts: add --no-interaction). The same checks as the
 * web installer; a database that already has users is refused.
 */
class InstallCommand extends Command
{
    protected $signature = 'app:install
        {--mark-installed : Only mark a server that was set up by hand as installed}
        {--app-url=} {--app-env=} {--locale=}
        {--db-driver=} {--db-host=} {--db-port=} {--db-database=} {--db-username=} {--db-password=}
        {--services= : basic (file cache, database queue) or redis}
        {--redis-host=} {--redis-port=} {--redis-password=}
        {--mail-host=} {--mail-port=} {--mail-username=} {--mail-password=} {--mail-from=}
        {--brand-name=} {--brand-color=} {--support-email=} {--logo= : Path to a PNG, JPG or WebP logo}
        {--owner-name=} {--owner-email=} {--owner-password=}
        {--demo : Add the read-only product demos (/demo/{product})}
        {--sectors= : Sectors the website shows, comma separated (education,trade); all when left out}
        {--no-website-first : Open the sign-in page on "/" instead of the company website}';

    protected $description = 'Install this copy: database, settings, platform owner (then the installer locks)';

    public function handle(Installation $installation, Installer $installer, Requirements $requirements): int
    {
        if ($this->option('mark-installed')) {
            $installer->markInstalled();
            $this->info(__('install.cli.marked'));

            return self::SUCCESS;
        }
        if (! $installation->pending()) {
            $this->error(__('install.errors.already_installed'));
            $this->line(__('install.cli.already_hint'));

            return self::FAILURE;
        }

        foreach ($requirements->checks() as $check) {
            if (! $check['ok']) {
                $this->{$check['required'] ? 'error' : 'warn'}(__('install.checks.'.$check['key']).': '.$check['label']);
            }
        }
        if (! $requirements->passed()) {
            $this->error(__('install.errors.requirements'));

            return self::FAILURE;
        }

        $input = $this->collect();
        $validator = Validator::make($input, array_diff_key(InstallSettings::rules(), ['logo' => true]));
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }
        $logo = $this->logo();

        try {
            $owner = $installer->run(InstallSettings::from($input), $logo, fn (string $step) => $this->line('  ✓ '.__('install.steps.'.$step)));
        } catch (InstallException $e) {
            $this->error(__($e->getMessage()).($e->detail ? ' ('.$e->detail.')' : ''));

            return self::FAILURE;
        }

        $this->info(__('install.done.title'));
        $this->line(__('install.done.login', ['email' => $owner->email, 'url' => $input['app_url']]));
        $this->line(__('install.done.cron'));
        $this->line('  * * * * * cd '.base_path().' && php artisan schedule:run >> /dev/null 2>&1');
        if ($input['services'] !== 'redis') {
            $this->line(__('install.done.queue'));
            $this->line('  * * * * * cd '.base_path().' && php artisan queue:work --stop-when-empty --max-time=55 >> /dev/null 2>&1');
        }

        return self::SUCCESS;
    }

    /**
     * @return array<string, mixed>
     */
    private function collect(): array
    {
        $d = InstallSettings::defaults();
        $values = [];
        $ask = function (string $field, callable $prompt) use (&$values, $d) {
            $option = $this->option(str_replace('_', '-', $field));
            $values[$field] = $option !== null ? $option : ($this->input->isInteractive() ? $prompt($d[$field] ?? '') : ($d[$field] ?? ''));
        };

        $ask('app_url', fn ($v) => text(__('install.fields.app_url'), default: (string) (config('app.url') ?: $v), required: true));
        $ask('app_env', fn ($v) => select(__('install.fields.app_env'), ['production' => __('install.options.production'), 'local' => __('install.options.local')], default: $v));
        $ask('locale', fn ($v) => select(__('install.fields.locale'), ['bn' => 'বাংলা', 'en' => 'English'], default: $v));
        $ask('db_driver', fn ($v) => select(__('install.fields.db_driver'), ['mysql' => 'MySQL / MariaDB', 'pgsql' => 'PostgreSQL'], default: $v));
        $ask('db_host', fn ($v) => text(__('install.fields.db_host'), default: (string) $v, required: true));
        $ask('db_port', fn ($v) => text(__('install.fields.db_port'), default: $values['db_driver'] === 'pgsql' ? '5432' : '3306'));
        $ask('db_database', fn ($v) => text(__('install.fields.db_database'), required: true));
        $ask('db_username', fn ($v) => text(__('install.fields.db_username'), required: true));
        $ask('db_password', fn ($v) => password(__('install.fields.db_password')));
        $ask('services', fn ($v) => select(__('install.fields.services'), ['basic' => __('install.options.basic'), 'redis' => __('install.options.redis')], default: $v));
        if ($values['services'] === 'redis') {
            $ask('redis_host', fn ($v) => text(__('install.fields.redis_host'), default: (string) $v));
            $ask('redis_port', fn ($v) => text(__('install.fields.redis_port'), default: (string) $v));
            $ask('redis_password', fn ($v) => password(__('install.fields.redis_password')));
        }
        $ask('mail_host', fn ($v) => text(__('install.fields.mail_host'), hint: __('install.hints.mail')));
        if ($values['mail_host'] !== '') {
            $ask('mail_port', fn ($v) => text(__('install.fields.mail_port'), default: (string) $v));
            $ask('mail_username', fn ($v) => text(__('install.fields.mail_username')));
            $ask('mail_password', fn ($v) => password(__('install.fields.mail_password')));
            $ask('mail_from', fn ($v) => text(__('install.fields.mail_from'), required: true));
        }
        $ask('brand_name', fn ($v) => text(__('install.fields.brand_name'), default: (string) $v, required: true));
        $ask('brand_color', fn ($v) => text(__('install.fields.brand_color'), default: (string) $v));
        $ask('support_email', fn ($v) => text(__('install.fields.support_email')));
        $ask('owner_name', fn ($v) => text(__('install.fields.owner_name'), required: true));
        $ask('owner_email', fn ($v) => text(__('install.fields.owner_email'), required: true));
        $ask('owner_password', fn ($v) => password(__('install.fields.owner_password'), required: true, hint: __('install.hints.owner_password')));
        $values['owner_password_confirmation'] = $this->option('owner-password') ?? ($this->input->isInteractive()
            ? password(__('install.fields.owner_password_confirmation'), required: true) : '');
        $values['demo'] = $this->option('demo') || ($this->input->isInteractive() && confirm(__('install.fields.demo'), default: false));
        $values['website_first'] = ! $this->option('no-website-first');
        $values['website_sectors'] = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('sectors'))))) ?: null;

        return $values;
    }

    private function logo(): ?UploadedFile
    {
        $path = $this->option('logo');
        if ($path === null || $path === '') {
            return null;
        }
        if (! is_file($path)) {
            $this->warn(__('install.errors.logo'));

            return null;
        }
        // A copy, so moving it into public/ leaves the original where it was.
        $copy = tempnam(sys_get_temp_dir(), 'logo');
        copy($path, $copy);

        return new UploadedFile($copy, basename($path), null, null, true);
    }
}
