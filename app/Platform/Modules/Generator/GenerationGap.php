<?php

namespace App\Platform\Modules\Generator;

use InvalidArgumentException;

/**
 * Generation gap: splits what ModuleWriter makes into the generator's part
 * (rewritten on every `make:erp-module --update`) and the developer's part
 * (written once, never touched again).
 *
 * - Every class or trait under app/ becomes a base in app/Generated/…
 *   ({Name}Base, abstract) and a small subclass at the usual place that
 *   the rest of the code (routes, tests, other classes) uses by name.
 * - manifest.php, routes/*.php and resources/js/schema.js become a small
 *   wrapper that includes the generated copy in generated/, routes/generated/
 *   or resources/js/generated/.
 * - Texts (lang/, the screens' locale files) and the module's test file are
 *   the generator's in place; module.json, composer.json, routes.js and the
 *   first migration are the developer's.
 */
final class GenerationGap
{
    /** Where the generator keeps what it last made (relative to the module). */
    public const LOCK = 'generated/blueprint.lock.json';

    public const SUMS = 'generated/checksums.json';

    public function __construct(private string $studly) {}

    /**
     * @param  array<string, string>  $files  ModuleWriter::files()
     * @return array{generated: array<string, string>, owned: array<string, string>}
     */
    public function split(array $files): array
    {
        $root = "Modules/{$this->studly}/";
        $generated = [];
        $owned = [];
        foreach ($files as $path => $contents) {
            $inModule = str_starts_with($path, $root) ? substr($path, strlen($root)) : null;
            if ($inModule !== null && str_starts_with($inModule, 'app/') && str_ends_with($inModule, '.php')) {
                [$basePath, $base, $stub] = $this->splitClass($inModule, $contents, $files);
                $generated[$root.$basePath] = $base;
                $owned[$path] = $stub;
            } elseif ($inModule === 'manifest.php') {
                $generated[$root.'generated/manifest.php'] = $this->mark($contents);
                $owned[$path] = $this->manifestWrapper();
            } elseif ($inModule !== null && preg_match('#^routes/(\w+)\.php$#', $inModule, $match)) {
                $generated[$root."routes/generated/{$match[1]}.php"] = $this->mark($contents);
                $owned[$path] = $this->routesWrapper($match[1]);
            } elseif ($inModule === 'resources/js/schema.js') {
                $generated[$root.'resources/js/generated/schema.js'] = $contents;
                $owned[$path] = $this->schemaWrapper();
            } elseif ($inModule !== null && (str_starts_with($inModule, 'lang/') || str_starts_with($inModule, 'resources/js/locales/'))) {
                $generated[$path] = $contents;
            } elseif (str_starts_with($path, 'tests/')) {
                $generated[$path] = $this->mark($contents);
            } else {
                $owned[$path] = $contents;
            }
        }

        return ['generated' => $generated, 'owned' => $owned];
    }

    /**
     * @param  array<string, string>  $files
     * @return array{0: string, 1: string, 2: string} base path, base source, subclass source
     */
    private function splitClass(string $inModule, string $source, array $files): array
    {
        if (! preg_match('/^namespace (Modules\\\\\w+(?:\\\\\w+)*);$/m', $source, $ns)
            || ! preg_match('/^(?:final )?(class|trait) (\w+)/m', $source, $kind)) {
            throw new InvalidArgumentException("{$inModule}: no namespace or class to split.");
        }
        [$namespace, $type, $name] = [$ns[1], $kind[1], $kind[2]];
        $moduleNs = "Modules\\{$this->studly}";
        $baseNs = $moduleNs.'\\Generated'.substr($namespace, strlen($moduleNs));
        $baseName = "{$name}Base";
        $basePath = 'app/Generated/'.substr(dirname($inModule), strlen('app/')).'/'.$baseName.'.php';
        $basePath = str_replace('app/Generated//', 'app/Generated/', $basePath);

        // The base lives one folder deeper and in another namespace: classes of
        // the old namespace are imported, private parts opened to the subclass.
        $base = str_replace("namespace {$namespace};", "namespace {$baseNs};", $source);
        $base = preg_replace('/^(?:final )?'.$type.' '.$name.'\b/m', ($type === 'class' ? 'abstract class ' : 'trait ').$baseName, $base, 1);
        $base = preg_replace('/\bprivate (?=(?:static |readonly |const |function |[?\\\\\w|]+ \$|\$))/', 'protected ', $base);
        $base = str_replace('new self(', 'new static(', $base);
        $base = preg_replace_callback('/dirname\(__DIR__, (\d)\)/', fn (array $m) => 'dirname(__DIR__, '.((int) $m[1] + 1).')', $base);
        $base = $this->mark($this->importSiblings($base, $namespace, $files));

        $body = $type === 'class' ? "class {$name} extends {$baseName}\n{\n}\n" : "trait {$name}\n{\n    use {$baseName};\n}\n";
        $stub = <<<PHP
<?php

namespace {$namespace};

use {$baseNs}\\{$baseName};

/**
 * Yours to change: make:erp-module --update never rewrites this file.
 * The generated part is {$baseName} (app/Generated), rewritten on every update;
 * override its methods here.
 */
{$body}
PHP;

        return [$basePath, $base, $stub];
    }

    /**
     * Imports the classes of the old namespace the base uses by short name.
     *
     * @param  array<string, string>  $files
     */
    private function importSiblings(string $base, string $namespace, array $files): string
    {
        $siblings = [];
        foreach ($files as $contents) {
            if (str_contains($contents, "namespace {$namespace};") && preg_match('/^(?:final )?(?:class|trait) (\w+)/m', $contents, $match)) {
                $siblings[] = $match[1];
            }
        }
        preg_match_all('/^use ([^;]+);$/m', $base, $existing);
        $imported = array_map(fn (string $use) => substr($use, strrpos($use, '\\') + 1), $existing[1]);
        // Only code counts, not the doc comments.
        $code = preg_replace('#/\*.*?\*/#s', '', $base);
        $code = preg_replace('/^use [^;]+;$/m', '', $code);
        $add = [];
        foreach (array_unique($siblings) as $sibling) {
            if (! in_array($sibling, $imported, true) && preg_match('/(?<![\\\\\w$])'.$sibling.'\b/', $code)) {
                $add[] = "use {$namespace}\\{$sibling};";
            }
        }
        if ($add === []) {
            return $base;
        }
        $uses = array_merge($existing[0], $add);
        sort($uses);
        if ($existing[0] === []) {
            return preg_replace('/^(namespace [^;]+;\n)/m', "$1\n".implode("\n", $uses)."\n", $base, 1);
        }
        // Replace the whole import block with the sorted, longer one.
        $first = strpos($base, $existing[0][0]);
        $lastUse = end($existing[0]);
        $end = strrpos($base, $lastUse) + strlen($lastUse);

        return substr($base, 0, $first).implode("\n", $uses).substr($base, $end);
    }

    /** A line after the opening tag: do not edit, the generator rewrites it. */
    private function mark(string $source): string
    {
        $note = '// Made by make:erp-module from blueprint.json: do not edit, --update rewrites this file.';

        return str_starts_with($source, "<?php\n") ? "<?php\n\n{$note}\n".substr($source, 6) : $source;
    }

    private function manifestWrapper(): string
    {
        return <<<'PHP'
<?php

/*
 * Yours to change: make:erp-module --update never rewrites this file. The
 * generated manifest (generated/manifest.php) is rewritten on every update;
 * add or change keys below (lists are replaced item by item).
 */
return array_replace_recursive(require __DIR__.'/generated/manifest.php', [
]);

PHP;
    }

    private function routesWrapper(string $name): string
    {
        return <<<PHP
<?php

/*
 * Yours to change: make:erp-module --update never rewrites this file. The
 * generated routes (routes/generated/{$name}.php) are rewritten on every
 * update; add your own routes below them.
 */
require __DIR__.'/generated/{$name}.php';

PHP;
    }

    private function schemaWrapper(): string
    {
        return <<<'JS'
import schema from './generated/schema';

/**
 * Yours to change: make:erp-module --update never rewrites this file. The
 * generated schema (generated/schema.js) is rewritten on every update;
 * adjust what the screens show here.
 */
export default schema;

JS;
    }
}
