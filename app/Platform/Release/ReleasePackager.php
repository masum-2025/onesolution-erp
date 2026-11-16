<?php

namespace App\Platform\Release;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use ZipArchive;

/**
 * Turns a prepared copy of the app (code + vendor + public/build) into an
 * installable zip, a release.json manifest and a .sha256 file.
 *
 * Secrets and machine leftovers never go into the zip, even if they are in the
 * folder: .env files, logs, the install token and lock, caches, node_modules,
 * tests and git data. A zip made from it starts in installer mode.
 */
final class ReleasePackager
{
    /** Paths (relative, forward slashes) that are never packed. */
    private const EXCLUDE = [
        '#^\.env($|\.(?!example$))#',
        '#^\.git(/|$)#',
        '#^\.github/#',
        '#^node_modules/#',
        '#^tests/#',
        '#^public/hot$#',
        '#^public/storage(/|$)#',
        '#^storage/logs/(?!\.gitignore$)#',
        '#^storage/app/(installed\.lock|install-token\.txt)$#',
        '#^storage/framework/(cache|sessions|views|testing)/(?!.*\.gitignore$)#',
        '#^storage/[^/]+\.key$#',
        '#^storage/pail/#',
        '#^bootstrap/cache/(?!\.gitignore$)#',
        '#(^|/)\.phpunit\.(result\.)?cache#',
        // Developer tools' notes and settings (SUBDIR-1).
        '#^\.(claude|kilo|vscode|idea)(/|$)#',
        '#^CLAUDE\.md$#',
    ];

    /**
     * Files a working copy must have, or it cannot run on a host without composer and node.
     * .htaccess + bootstrap/subfolder.php let it run from a folder of a shared host (SUBDIR-1).
     */
    private const REQUIRED = ['VERSION', 'artisan', 'vendor/autoload.php', 'public/index.php', 'public/build/manifest.json', '.htaccess', 'bootstrap/subfolder.php'];

    public static function excluded(string $relative): bool
    {
        foreach (self::EXCLUDE as $pattern) {
            if (preg_match($pattern, $relative)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{zip: string, checksum: string, manifest: string, sha256: string, files: int}
     */
    public function pack(string $source, Version $version, string $outputDir, ?string $commit = null): array
    {
        $source = rtrim(str_replace('\\', '/', $source), '/');
        foreach (self::REQUIRED as $file) {
            if (! is_file($source.'/'.$file)) {
                throw new RuntimeException("The copy is missing {$file}. Run composer install --no-dev and npm run build first.");
            }
        }
        $inFile = trim((string) file_get_contents($source.'/VERSION'));
        if ($inFile !== (string) $version) {
            throw new RuntimeException("VERSION in the copy says {$inFile}, expected {$version}.");
        }
        if (! is_dir($outputDir) && ! mkdir($outputDir, 0755, true) && ! is_dir($outputDir)) {
            throw new RuntimeException("Cannot create {$outputDir}.");
        }

        $name = 'onesolution-erp-'.$version;
        $zipPath = rtrim($outputDir, '/\\').DIRECTORY_SEPARATOR.$name.'.zip';
        if (is_file($zipPath)) {
            throw new RuntimeException("{$zipPath} already exists. A version is released once; choose a new number.");
        }

        $files = $this->files($source);
        $manifest = [
            'name' => 'onesolution-erp',
            'version' => (string) $version,
            'commit' => $commit,
            'built_at' => gmdate('c'),
            'php' => $this->phpRequirement($source),
            'files' => count($files),
        ];
        $manifestJson = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";

        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException("Cannot write {$zipPath}.");
        }
        foreach ($files as $relative) {
            $zip->addFile($source.'/'.$relative, $relative);
        }
        $zip->addFromString('release.json', $manifestJson);
        if (! $zip->close()) {
            @unlink($zipPath);
            throw new RuntimeException("Writing {$zipPath} failed (disk full?).");
        }

        $sha256 = hash_file('sha256', $zipPath);
        $checksumPath = $zipPath.'.sha256';
        file_put_contents($checksumPath, $sha256.'  '.basename($zipPath)."\n");
        $manifestPath = rtrim($outputDir, '/\\').DIRECTORY_SEPARATOR.$name.'.json';
        file_put_contents($manifestPath, json_encode($manifest + ['sha256' => $sha256], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        return ['zip' => $zipPath, 'checksum' => $checksumPath, 'manifest' => $manifestPath, 'sha256' => $sha256, 'files' => count($files)];
    }

    /**
     * @return list<string>
     */
    private function files(string $source): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }
            $relative = ltrim(substr(str_replace('\\', '/', $file->getPathname()), strlen($source)), '/');
            if (! self::excluded($relative)) {
                $files[] = $relative;
            }
        }
        sort($files);

        return $files;
    }

    private function phpRequirement(string $source): ?string
    {
        $composer = json_decode((string) @file_get_contents($source.'/composer.json'), true);

        return is_array($composer) ? ($composer['require']['php'] ?? null) : null;
    }
}
