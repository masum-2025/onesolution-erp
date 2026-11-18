<?php

namespace App\Platform\Release\Console;

use App\Platform\Release\ReleasePackager;
use App\Platform\Release\Version;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Process\Process;
use ZipArchive;

/**
 * Makes a numbered, installable release (docs/ops/release.md):
 * VERSION + CHANGELOG -> commit + tag vX.Y.Z -> clean copy of the tag (git archive)
 * -> composer install --no-dev -> public/build -> zip + release.json + .sha256.
 *
 * Works on the developer's machine, never on a client server. Does not push.
 */
class ReleaseMake extends Command
{
    protected $signature = 'release:make
        {version : patch, minor, major or an exact number such as 1.4.0}
        {--out= : Folder for the zip (default: a "releases" folder next to the project)}
        {--keep-build : Keep the unpacked build folder}
        {--no-sql : Leave database/install.sql out (it needs MySQL and mysqldump)}';

    protected $description = 'Number, tag and package an installable release zip';

    public function handle(ReleasePackager $packager): int
    {
        $base = base_path();
        $current = Version::current($base);
        if ($current === null) {
            $this->error(__('release.make.no_version_file'));

            return self::FAILURE;
        }

        try {
            $next = $current->next((string) $this->argument('version'));
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $firstOfCurrent = $next->compare($current) === 0 && ! $this->tagExists($current->tag());
        if (! $next->greaterThan($current) && ! $firstOfCurrent) {
            $this->error(__('release.make.not_newer', ['next' => $next, 'current' => $current]));

            return self::FAILURE;
        }

        try {
            if (trim($this->git('status --porcelain')) !== '') {
                throw new RuntimeException(__('release.make.dirty'));
            }
            if ($this->tagExists($next->tag())) {
                throw new RuntimeException(__('release.make.tag_exists', ['tag' => $next->tag()]));
            }

            if (! $firstOfCurrent) {
                File::put($base.'/'.Version::FILE, $next."\n");
                $this->stampChangelog($base.'/CHANGELOG.md', $next);
                $this->git('add '.Version::FILE.' CHANGELOG.md');
                $this->git('commit -m '.escapeshellarg("Release {$next}"));
            }
            $this->git('tag -a '.$next->tag().' -m '.escapeshellarg("Release {$next}"));
            $this->info(__('release.make.tagged', ['tag' => $next->tag()]));

            $result = $this->build($packager, $next);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info(__('release.make.done', ['zip' => $result['zip']]));
        $this->line('SHA-256: '.$result['sha256'].'  ('.$result['files'].' files)');
        $this->line(__('release.make.push_hint', ['tag' => $next->tag()]));

        return self::SUCCESS;
    }

    /**
     * @return array{zip: string, checksum: string, manifest: string, sha256: string, files: int}
     */
    private function build(ReleasePackager $packager, Version $version): array
    {
        $out = $this->option('out') ?: dirname(base_path()).DIRECTORY_SEPARATOR.'releases';
        $work = rtrim($out, '/\\').DIRECTORY_SEPARATOR.'.build-'.$version;
        File::deleteDirectory($work);
        File::ensureDirectoryExists($work);

        try {
            $this->line(__('release.make.step_copy'));
            $archive = $work.'.zip';
            $this->git('archive --format=zip -o '.escapeshellarg($archive).' '.$version->tag());
            $zip = new ZipArchive;
            if ($zip->open($archive) !== true || ! $zip->extractTo($work)) {
                throw new RuntimeException("Cannot unpack {$archive}.");
            }
            $zip->close();
            @unlink($archive);

            $this->line(__('release.make.step_composer'));
            $this->shell('composer install --no-dev --optimize-autoloader --no-interaction --no-progress --no-scripts', $work);

            // The tree is clean and tagged, so building here gives the same files as the tag.
            $this->line(__('release.make.step_assets'));
            $this->shell('npm run build', base_path());
            File::copyDirectory(public_path('build'), $work.'/public/build');

            // RELEASE-2: the tables and base data as one SQL file, for hosts that cannot migrate.
            if (! $this->option('no-sql')) {
                if ($this->call('release:sql', ['--out' => $work.'/database/install.sql']) !== self::SUCCESS) {
                    $this->warn(__('release.sql.skipped', ['error' => 'release:sql']));
                }
            }

            $this->line(__('release.make.step_zip'));

            return $packager->pack($work, $version, $out, trim($this->git('rev-list -n 1 '.$version->tag())));
        } finally {
            if (! $this->option('keep-build')) {
                File::deleteDirectory($work);
            }
        }
    }

    /**
     * Moves the notes under "## Unreleased" to a new "## x.y.z - date" heading.
     */
    private function stampChangelog(string $path, Version $version): void
    {
        $text = is_file($path) ? (string) file_get_contents($path) : "# Changelog\n\n## Unreleased\n";
        $heading = "## {$version} - ".gmdate('Y-m-d');
        if (str_contains($text, '## Unreleased')) {
            $text = preg_replace('/^## Unreleased[ \t]*$/m', "## Unreleased\n\n{$heading}", $text, 1) ?? $text;
        } else {
            $text = rtrim($text)."\n\n## Unreleased\n\n{$heading}\n";
        }
        file_put_contents($path, $text);
    }

    private function tagExists(string $tag): bool
    {
        return trim($this->git('tag --list '.escapeshellarg($tag))) !== '';
    }

    private function git(string $arguments): string
    {
        return $this->shell('git '.$arguments, base_path());
    }

    private function shell(string $command, string $cwd): string
    {
        $process = Process::fromShellCommandline($command, $cwd, null, null, 1800);
        $process->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException(__('release.make.command_failed', ['command' => implode(' ', array_slice(explode(' ', $command), 0, 2))])
                ."\n".trim($process->getErrorOutput() ?: $process->getOutput()));
        }

        return $process->getOutput();
    }
}
