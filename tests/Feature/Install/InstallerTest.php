<?php

use App\Platform\Install\EnvironmentFile;
use App\Platform\Install\Installation;
use App\Platform\Install\Installer;
use App\Platform\Install\InstallException;
use App\Platform\Install\InstallSettings;
use Dotenv\Dotenv;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\File;
use Modules\EduWebsite\Http\Middleware\ServeSiteByHost;
use Modules\EduWebsite\Providers\EduWebsiteServiceProvider;

/*
 * The installer (web /install and `app:install`): open only on a fresh copy,
 * guarded by a token from the server, never shows secrets back, never runs twice.
 */

function freshCopy(): string
{
    $dir = storage_path('framework/testing/install-'.bin2hex(random_bytes(4)));
    foreach (['storage/app', 'storage/framework', 'storage/logs', 'bootstrap/cache', 'public/brand/house'] as $folder) {
        File::ensureDirectoryExists($dir.'/'.$folder);
    }
    app()->instance(Installation::class, Installation::at($dir));

    return $dir;
}

function installForm(array $overrides = []): array
{
    $connection = config('database.connections.'.config('database.default'));

    return array_merge([
        'action' => 'check',
        'token' => app(Installation::class)->token(),
        'app_url' => 'https://erp.example.test', 'app_env' => 'production', 'locale' => 'en',
        'db_driver' => config('database.default') === 'pgsql' ? 'pgsql' : 'mysql',
        'db_host' => $connection['host'] ?? '127.0.0.1', 'db_port' => $connection['port'] ?? null,
        'db_database' => $connection['database'], 'db_username' => $connection['username'], 'db_password' => (string) ($connection['password'] ?? ''),
        'services' => 'basic',
    ], $overrides);
}

afterEach(function () {
    File::deleteDirectories(storage_path('framework/testing'));
});

it('is closed (404) once the copy is installed', function () {
    // The test copy has a .env without INSTALLER_PENDING: installed.
    app()->instance(Installation::class, Installation::at(base_path()));

    $this->post('/install', installForm())->assertNotFound();
});

it('knows a fresh upload, an unfinished install and a locked copy', function () {
    $dir = freshCopy();
    $installation = Installation::at($dir);
    expect($installation->pending())->toBeTrue();

    file_put_contents($dir.'/.env', "APP_KEY=x\nINSTALLER_PENDING=true\n");
    expect($installation->pending())->toBeTrue();

    file_put_contents($dir.'/.env', "APP_KEY=x\n");
    expect($installation->pending())->toBeFalse();

    file_put_contents($dir.'/.env', "INSTALLER_PENDING=true\n");
    $installation->lock();
    expect($installation->pending())->toBeFalse()
        ->and(json_decode(file_get_contents($dir.'/'.Installation::LOCK), true))->toHaveKeys(['installed_at']);
});

it('shows the page with the One Solutions logo and where the token is', function () {
    $dir = freshCopy();

    $this->get('/install?lang=bn')->assertOk()
        ->assertSee('/brand/house/logo.png', false)
        ->assertSee(Installation::TOKEN)
        ->assertSee(__('install.title', [], 'bn'))
        ->assertHeader('Content-Security-Policy');

    expect(trim(file_get_contents($dir.'/'.Installation::TOKEN)))->toHaveLength(32);
});

it('refuses a wrong token and unknown fields, and never shows passwords back', function () {
    freshCopy();

    $this->post('/install', installForm(['token' => 'wrong', 'db_password' => 'Sup3r-Secret-Value', 'is_house' => '1']))
        ->assertStatus(422)
        ->assertSee(__('install.errors.token'))
        ->assertSee(__('tenancy.validation.unknown_field', ['field' => 'is_house']))
        ->assertDontSee('Sup3r-Secret-Value');
});

it('needs every field to install', function () {
    freshCopy();

    $this->post('/install', installForm(['action' => 'install']))
        ->assertStatus(422)
        ->assertSee(__('install.errors.fix_below'));
});

it('checks the database connection', function () {
    freshCopy();

    $this->post('/install', installForm())->assertOk()->assertSee(__('install.notices.database_ok'));

    $this->post('/install', installForm(['db_database' => 'missing_db_'.bin2hex(random_bytes(3))]))
        ->assertStatus(422)->assertSee(__('install.errors.database'));
});

it('never installs over an installed copy', function () {
    $dir = freshCopy();
    file_put_contents($dir.'/.env', "APP_KEY=x\n");

    expect(fn () => app(Installer::class)->run(InstallSettings::from(installForm())))
        ->toThrow(InstallException::class, 'install.errors.already_installed');
});

it('marks a hand-made server installed from the terminal', function () {
    $dir = freshCopy();
    app(Installation::class)->token();

    $this->artisan('app:install', ['--mark-installed' => true])->assertSuccessful();

    expect(is_file($dir.'/'.Installation::LOCK))->toBeTrue()
        ->and(is_file($dir.'/'.Installation::TOKEN))->toBeFalse();
    $this->artisan('app:install', ['--no-interaction' => true])->assertFailed();
});

it('writes .env values that read back exactly as typed', function () {
    $dir = freshCopy();
    file_put_contents($dir.'/.env.example', "# comment\nAPP_NAME=Laravel\nDB_PASSWORD=\nKEEP=me\n");
    $tricky = ['DB_PASSWORD' => 'pa ss#w$rd"\\x', 'APP_NAME' => "O'Brien \${HOME} Ltd", 'NEW_KEY' => 'plain-value'];

    (new EnvironmentFile($dir.'/.env', $dir.'/.env.example'))->write($tricky);
    (new EnvironmentFile($dir.'/.env'))->write(['KEEP' => null]);
    $read = Dotenv::parse(file_get_contents($dir.'/.env'));

    expect($read['DB_PASSWORD'])->toBe($tricky['DB_PASSWORD'])
        ->and($read['APP_NAME'])->toBe($tricky['APP_NAME'])
        ->and($read['NEW_KEY'])->toBe('plain-value')
        ->and($read)->not->toHaveKey('KEEP')
        ->and(file_get_contents($dir.'/.env'))->toContain('# comment');

    expect(fn () => EnvironmentFile::quote("two\nlines"))->toThrow(RuntimeException::class);
});

it('keeps the logo safe: images only', function () {
    $rules = InstallSettings::rules();

    expect($rules['logo'])->toContain('mimes:png,jpg,jpeg,webp')
        ->and(implode(',', $rules['logo']))->not->toContain('svg');
});

it('asks nothing of a database before install, even on a real domain (school sites stay out)', function () {
    // A fresh copy on seaviewapparels.com (not localhost) looked the host up as a school's own
    // domain before the installer, in a database that does not exist yet: 500.
    $kernel = app(Kernel::class);
    $without = array_values(array_diff($kernel->getGlobalMiddleware(), [ServeSiteByHost::class]));
    $boot = function () use ($kernel, $without) {
        $kernel->setGlobalMiddleware($without);
        (new EduWebsiteServiceProvider(app()))->boot();

        return in_array(ServeSiteByHost::class, $kernel->getGlobalMiddleware(), true);
    };

    freshCopy();
    expect($boot())->toBeFalse();

    app()->instance(Installation::class, Installation::at(base_path()));
    expect($boot())->toBeTrue();
});

it('puts the company website first inside the app, never on a developer\'s host (RELEASE-2)', function () {
    $env = InstallSettings::from(installForm())->environment();
    expect($env['MARKETING_HOME_REDIRECT'])->toBe('true')
        ->and($env['MARKETING_HOSTS'])->toBe('')
        ->and($env['MARKETING_URL'])->toBe('');

    expect(InstallSettings::from(installForm(['website_first' => '0']))->environment()['MARKETING_HOME_REDIRECT'])->toBe('false');
    // The demos may be chosen on a live server too (demo accounts are read-only there).
    expect(InstallSettings::from(installForm(['app_env' => 'production', 'demo' => '1']))->get('demo'))->toBeTrue();
});

it('offers the website\'s sectors, all ticked, and takes only known ones (SHOW-1b)', function () {
    freshCopy();
    $this->get('/install')->assertOk()->assertSee('name="website_sectors[]" value="education" checked', false);

    expect(InstallSettings::from(installForm())->get('website_sectors'))->toBeNull()
        ->and(InstallSettings::from(installForm(['website_sectors' => ['trade']]))->get('website_sectors'))->toBe(['trade']);

    $rules = Arr::only(InstallSettings::rules(), ['website_sectors', 'website_sectors.*']);
    expect(Validator::make(['website_sectors' => ['trade']], $rules)->passes())->toBeTrue()
        ->and(Validator::make(['website_sectors' => ['space_travel']], $rules)->passes())->toBeFalse();
});
