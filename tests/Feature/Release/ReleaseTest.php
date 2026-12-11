<?php

use App\Models\User;
use App\Platform\Audit\AuditLog;
use App\Platform\Demo\Models\Demo;
use App\Platform\Install\Installation;
use App\Platform\Monitoring\HealthReport;
use App\Platform\Release\ReleasePackager;
use App\Platform\Release\UpgradeSteps;
use App\Platform\Release\Version;
use App\Platform\Tenancy\Models\Partner;
use Illuminate\Support\Facades\File;

/*
 * RELEASE-1: numbered releases (VERSION + tag), an installable zip that never
 * carries secrets, and a terminal upgrade that refuses downgrades, backs up
 * first and stays in maintenance mode when a step fails.
 */

function releaseDir(string $name): string
{
    $dir = storage_path('framework/testing/release-'.$name.'-'.bin2hex(random_bytes(4)));
    File::ensureDirectoryExists($dir);

    return $dir;
}

function preparedCopy(string $version = '1.2.3'): string
{
    $dir = releaseDir('copy');
    $files = [
        'VERSION' => $version."\n",
        'artisan' => '<?php',
        'composer.json' => json_encode(['require' => ['php' => '^8.3']]),
        'vendor/autoload.php' => '<?php',
        'public/index.php' => '<?php',
        'public/build/manifest.json' => '{}',
        '.htaccess' => 'RewriteEngine On',
        'bootstrap/subfolder.php' => '<?php',
        'app/Thing.php' => '<?php',
        '.env.example' => 'APP_KEY=',
        'storage/logs/.gitignore' => "*\n",
        // Must never be packed:
        '.env' => 'DB_PASSWORD=secret',
        '.env.backup' => 'DB_PASSWORD=secret',
        'storage/logs/laravel.log' => 'personal data',
        'storage/app/installed.lock' => '{}',
        'storage/app/install-token.txt' => 'token',
        'storage/framework/sessions/abc' => 'session',
        'storage/oauth-private.key' => 'key',
        'node_modules/x/index.js' => '',
        'tests/Pest.php' => '',
        '.git/HEAD' => '',
        'public/hot' => 'http://localhost:5173',
        'bootstrap/cache/config.php' => '<?php',
        '.claude/settings.local.json' => '{}',
        '.kilo/notes.md' => '',
        'CLAUDE.md' => '',
    ];
    foreach ($files as $path => $content) {
        File::ensureDirectoryExists(dirname($dir.'/'.$path));
        file_put_contents($dir.'/'.$path, $content);
    }

    return $dir;
}

/** @return list<string> */
function zipEntries(string $zip): array
{
    $archive = new ZipArchive;
    $archive->open($zip);
    $names = [];
    for ($i = 0; $i < $archive->numFiles; $i++) {
        $names[] = $archive->getNameIndex($i);
    }
    $archive->close();

    return $names;
}

class FakeUpgradeSteps extends UpgradeSteps
{
    /** @var list<string> */
    public array $calls = [];

    /** @param  list<array{0: string, 1: array<string, mixed>}>  $after */
    public function __construct(public int $backupExit = 0, public ?string $failAt = null, public array $after = []) {}

    public function afterOnline(): array
    {
        return $this->after;
    }

    public function steps(): array
    {
        return [['migrate', ['--force' => true]], ['rules:sync', []], ['not:a-command', []]];
    }

    public function has(string $command): bool
    {
        return $command !== 'not:a-command';
    }

    public function run(string $command, array $parameters): int
    {
        $this->calls[] = $command;

        return $command === $this->failAt ? 1 : 0;
    }

    public function output(): string
    {
        return '';
    }

    public function backup(): int
    {
        $this->calls[] = 'backup';

        return $this->backupExit;
    }

    public function down(): void
    {
        $this->calls[] = 'down';
    }

    public function up(): void
    {
        $this->calls[] = 'up';
    }
}

function installedCopy(?string $version): string
{
    $dir = releaseDir('installed');
    File::ensureDirectoryExists($dir.'/storage/app');
    file_put_contents($dir.'/.env', "APP_ENV=testing\n");
    $lock = ['installed_at' => '2026-01-01T00:00:00+00:00'] + ($version ? ['version' => $version] : []);
    file_put_contents($dir.'/'.Installation::LOCK, json_encode($lock));
    app()->instance(Installation::class, Installation::at($dir));

    return $dir;
}

afterEach(function () {
    foreach (File::glob(storage_path('framework/testing/release-*')) as $dir) {
        File::deleteDirectory($dir);
    }
});

it('reads, compares and bumps version numbers', function () {
    $v = Version::parse('0.9.0');

    expect((string) $v->next('patch'))->toBe('0.9.1')
        ->and((string) $v->next('minor'))->toBe('0.10.0')
        ->and((string) $v->next('major'))->toBe('1.0.0')
        ->and((string) $v->next('v2.1.0'))->toBe('2.1.0')
        ->and(Version::parse('0.10.0')->greaterThan(Version::parse('0.9.9')))->toBeTrue()
        ->and($v->tag())->toBe('v0.9.0')
        ->and(Version::isValid('1.2'))->toBeFalse()
        ->and(Version::isValid('01.2.3'))->toBeFalse()
        ->and(Version::isValid('1.2.3-beta'))->toBeFalse();
});

it('keeps the release number in the VERSION file and shows it in config and health', function () {
    $file = trim((string) file_get_contents(base_path('VERSION')));

    expect(Version::isValid($file))->toBeTrue()
        ->and(config('app.version'))->toBe($file)
        ->and(app(HealthReport::class)->run()['version'])->toBe($file);
});

it('packs an installable zip without secrets, logs, install leftovers or developer files', function () {
    $out = releaseDir('out');
    $result = (new ReleasePackager)->pack(preparedCopy(), Version::parse('1.2.3'), $out, 'abc123');

    $entries = zipEntries($result['zip']);
    expect(basename($result['zip']))->toBe('onesolution-erp-1.2.3.zip')
        ->and($entries)->toContain('VERSION', 'app/Thing.php', 'vendor/autoload.php', 'public/build/manifest.json', '.env.example', 'storage/logs/.gitignore', 'release.json', '.htaccess', 'bootstrap/subfolder.php')
        ->and($entries)->not->toContain('.env', '.env.backup', 'storage/logs/laravel.log', 'storage/app/installed.lock',
            'storage/app/install-token.txt', 'storage/framework/sessions/abc', 'storage/oauth-private.key',
            'node_modules/x/index.js', 'tests/Pest.php', '.git/HEAD', 'public/hot', 'bootstrap/cache/config.php', '.claude/settings.local.json', '.kilo/notes.md', 'CLAUDE.md');

    $zip = new ZipArchive;
    $zip->open($result['zip']);
    $manifest = json_decode($zip->getFromName('release.json'), true);
    $zip->close();
    expect($manifest)->toMatchArray(['version' => '1.2.3', 'commit' => 'abc123', 'php' => '^8.3'])
        ->and(file_get_contents($result['checksum']))->toStartWith(hash_file('sha256', $result['zip']).'  onesolution-erp-1.2.3.zip')
        ->and(json_decode(file_get_contents($result['manifest']), true)['sha256'])->toBe($result['sha256']);
});

it('refuses to pack a copy that cannot run on a host without composer or node', function () {
    $copy = preparedCopy();
    File::delete($copy.'/public/build/manifest.json');

    (new ReleasePackager)->pack($copy, Version::parse('1.2.3'), releaseDir('out'));
})->throws(RuntimeException::class, 'public/build/manifest.json');

it('refuses a copy whose VERSION differs and never overwrites a released zip', function () {
    $packager = new ReleasePackager;
    expect(fn () => $packager->pack(preparedCopy('1.0.0'), Version::parse('1.2.3'), releaseDir('out')))
        ->toThrow(RuntimeException::class, 'expected 1.2.3');

    $out = releaseDir('out');
    $packager->pack(preparedCopy(), Version::parse('1.2.3'), $out);
    expect(fn () => $packager->pack(preparedCopy(), Version::parse('1.2.3'), $out))
        ->toThrow(RuntimeException::class, 'already exists');
});

it('refuses a release number that is not valid or not newer', function () {
    $this->artisan('release:make', ['version' => 'next'])->assertFailed();
    $this->artisan('release:make', ['version' => '0.0.1'])
        ->expectsOutputToContain('not newer')
        ->assertFailed();
});

it('upgrades: backup, maintenance mode, steps, back online, version recorded and audited', function () {
    installedCopy(null);
    $steps = new FakeUpgradeSteps;
    app()->instance(UpgradeSteps::class, $steps);

    $this->artisan('app:upgrade')->assertSuccessful();

    $code = config('app.version');
    expect($steps->calls)->toBe(['backup', 'down', 'migrate', 'rules:sync', 'up'])
        ->and(app(Installation::class)->installedVersion())->toBe($code);
    $audit = AuditLog::where('action', 'app.upgraded')->sole();
    expect($audit->new_values)->toBe(['version' => $code])
        ->and($audit->organization_id)->toBeNull();

    // A second run has nothing to do.
    $steps->calls = [];
    $this->artisan('app:upgrade')->expectsOutputToContain('Already at version')->assertSuccessful();
    expect($steps->calls)->toBe([]);
});

it('brings the live demos up to the release once the site is online; a failure there only warns', function () {
    installedCopy('0.1.0');
    app()->instance(UpgradeSteps::class, $steps = new FakeUpgradeSteps(failAt: 'demo:prepare', after: [['demo:prepare', []]]));

    $this->artisan('app:upgrade', ['--no-backup' => true])->expectsOutputToContain('The site works')->assertSuccessful();
    expect($steps->calls)->toBe(['down', 'migrate', 'rules:sync', 'up', 'demo:prepare'])
        ->and(app(Installation::class)->installedVersion())->toBe(config('app.version'));
});

it('prepares the demos on upgrade only where the copy has demos', function () {
    expect((new UpgradeSteps)->afterOnline())->toBe([]);

    $house = Partner::query()->where('is_house', true)->first() ?? Partner::factory()->house()->create();
    $company = createGroup($house, 'Demo Group');
    Demo::create(['partner_id' => $house->id, 'product' => 'school', 'organization_id' => $company->id, 'user_id' => User::factory()->create()->id]);

    expect((new UpgradeSteps)->afterOnline())->toBe([['demo:prepare', []]]);
});

it('refuses to go back to an older release', function () {
    installedCopy('99.0.0');
    app()->instance(UpgradeSteps::class, $steps = new FakeUpgradeSteps);

    $this->artisan('app:upgrade')->expectsOutputToContain('Going back is not supported')->assertFailed();
    expect($steps->calls)->toBe([])
        ->and(app(Installation::class)->installedVersion())->toBe('99.0.0');
});

it('changes nothing when the backup fails', function () {
    installedCopy('0.1.0');
    app()->instance(UpgradeSteps::class, $steps = new FakeUpgradeSteps(backupExit: 1));

    $this->artisan('app:upgrade')->expectsOutputToContain('nothing was changed')->assertFailed();
    expect($steps->calls)->toBe(['backup'])
        ->and(app(Installation::class)->installedVersion())->toBe('0.1.0');
});

it('stays in maintenance mode and keeps the old version when a step fails', function () {
    installedCopy('0.1.0');
    app()->instance(UpgradeSteps::class, $steps = new FakeUpgradeSteps(failAt: 'migrate'));

    $this->artisan('app:upgrade', ['--no-backup' => true])->expectsOutputToContain('maintenance mode')->assertFailed();
    expect($steps->calls)->toBe(['down', 'migrate'])
        ->and(app(Installation::class)->installedVersion())->toBe('0.1.0')
        ->and(AuditLog::where('action', 'app.upgrade_failed')->sole()->new_values['step'])->toBe('migrate');
});

it('will not upgrade a copy that is not installed', function () {
    $dir = releaseDir('fresh');
    app()->instance(Installation::class, Installation::at($dir));
    app()->instance(UpgradeSteps::class, $steps = new FakeUpgradeSteps);

    $this->artisan('app:upgrade')->expectsOutputToContain('not installed yet')->assertFailed();
    expect($steps->calls)->toBe([]);
});

it('records the release number when a copy is installed', function () {
    $dir = releaseDir('lock');
    file_put_contents($dir.'/VERSION', "2.0.0\n");
    $installation = Installation::at($dir);
    $installation->lock();

    expect($installation->installedVersion())->toBe('2.0.0');
});
