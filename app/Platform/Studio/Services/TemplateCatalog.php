<?php

namespace App\Platform\Studio\Services;

use App\Platform\Modules\Generator\ModuleGenerator;
use Illuminate\Support\Facades\Cache;

/**
 * The Studio's sector templates (VB-6a): ready blueprints shipped with the
 * platform (resources/studio-templates/*.json), each a plain blueprint whose
 * own `sectors` say where it fits. A template is offered only while the
 * generator finds no problem in it (checked per file content, cached for an hour),
 * so a broken file never reaches the editor. Data only: never run.
 */
class TemplateCatalog
{
    public function __construct(private ModuleGenerator $generator, private ?string $folder = null) {}

    /**
     * The usable templates, in name order.
     *
     * @return list<array{id: string, key: string, name: array<string, string>, description: array<string, string>, icon: string, sectors: list<string>, entities: int, blocks: list<string>}>
     */
    public function all(): array
    {
        $templates = [];
        foreach ($this->files() as $id => $path) {
            $blueprint = $this->usable($path);
            if ($blueprint === null) {
                continue;
            }
            $blocks = [];
            foreach ((array) $blueprint['entities'] as $entity) {
                array_push($blocks, ...array_keys((array) ($entity['blocks'] ?? [])));
            }
            $templates[] = [
                'id' => $id,
                'key' => (string) $blueprint['key'],
                'name' => (array) $blueprint['name'],
                'description' => (array) ($blueprint['description'] ?? $blueprint['name']),
                'icon' => (string) ($blueprint['icon'] ?? 'package'),
                'sectors' => array_values((array) ($blueprint['sectors'] ?? ['*'])),
                'entities' => count((array) $blueprint['entities']),
                'blocks' => array_values(array_unique($blocks)),
            ];
        }
        usort($templates, fn (array $a, array $b) => strcmp($a['name']['en'] ?? '', $b['name']['en'] ?? ''));

        return $templates;
    }

    /**
     * One template's blueprint, or null when there is no usable template by that id.
     *
     * @return array<string, mixed>|null
     */
    public function blueprint(string $id): ?array
    {
        $path = $this->files()[$id] ?? null;

        return $path === null ? null : $this->usable($path);
    }

    /** @return array<string, string> id (file name) => path */
    private function files(): array
    {
        $files = [];
        foreach (glob(($this->folder ?? resource_path('studio-templates')).'/*.json') ?: [] as $path) {
            $id = basename($path, '.json');
            if (preg_match('/^[a-z][a-z0-9-]{1,40}$/', $id) === 1) {
                $files[$id] = $path;
            }
        }

        return $files;
    }

    /** @return array<string, mixed>|null */
    private function usable(string $path): ?array
    {
        $content = (string) @file_get_contents($path);
        $blueprint = json_decode($content, true);
        if (! is_array($blueprint) || ! isset($blueprint['key'], $blueprint['name'], $blueprint['entities'])) {
            return null;
        }
        unset($blueprint['$schema']);
        $fine = Cache::remember('studio:template:'.sha1($content), 3600, fn () => $this->generator->problems($blueprint, false) === []);

        return $fine ? $blueprint : null;
    }
}
